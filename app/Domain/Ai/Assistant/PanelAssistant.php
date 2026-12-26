<?php

namespace App\Domain\Ai\Assistant;

use App\Domain\Ai\Assistant\Models\AssistantMessage;
use App\Domain\Ai\Assistant\Models\AssistantThread;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ToolCall;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Llm\LlmException;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Roda uma vez do assistente do painel (D-125): conversa → modelo → ferramentas → resposta. */
final class PanelAssistant
{
    /** Rodadas de ferramenta por mensagem da pessoa. */
    public const MAX_ROUNDS = 20;

    /** Mensagens anteriores enviadas ao modelo. */
    private const HISTORY = 60;

    /** Mensagens mais recentes enviadas sem encurtar. */
    private const KEEP_FULL = 6;

    /** Resultados e argumentos antigos acima disso são encurtados. */
    private const OLD_TOOL_CHARS = 2500;

    private const STOPPED = 'Parei aqui, como você pediu. O que já foi salvo nos rascunhos continua salvo.';

    public function __construct(private readonly ChatGateway $gateway, private readonly AssistantTools $tools) {}

    /** Modelo padrão: o do plano do Claude (opus, depois sonnet), senão o primeiro habilitado. */
    public static function defaultModel(): ?ProviderModel
    {
        $models = ProviderModel::query()->with('connection')->where('enabled', true)->get();
        foreach (['opus', 'sonnet'] as $alias) {
            $found = $models->first(fn (ProviderModel $m) => $m->connection->type->value === 'claude_code' && $m->model === $alias);
            if ($found !== null) {
                return $found;
            }
        }

        return $models->sortBy('label')->first(fn (ProviderModel $m) => $m->caps()->tools);
    }

    /**
     * A pessoa parou (botão Parar): libera a conversa na hora. A execução em andamento percebe que não é
     * mais a atual, encerra a chamada ao modelo e não roda mais nenhuma ferramenta.
     */
    public static function stop(AssistantThread $thread): void
    {
        DB::transaction(function () use ($thread): void {
            $locked = AssistantThread::query()->lockForUpdate()->findOrFail($thread->id);
            if ($locked->status !== AssistantThread::WORKING) {
                return;
            }
            AssistantMessage::create(['thread_id' => $locked->id, 'role' => 'assistant', 'text' => self::STOPPED]);
            $locked->forceFill(['status' => AssistantThread::IDLE, 'error' => null])->save();
        });
    }

    /**
     * Esta execução ainda vale? Não, se a pessoa parou, apagou a conversa ou já mandou outra mensagem.
     *
     * @phpstan-impure a resposta muda durante a execução
     */
    public static function isCurrent(string $threadId, ?string $messageId): bool
    {
        return AssistantThread::query()->whereKey($threadId)->where('status', AssistantThread::WORKING)->exists()
            && ($messageId === null || AssistantMessage::query()->where('thread_id', $threadId)->where('role', 'user')
                ->orderByDesc('created_at')->orderByDesc('id')->value('id') === $messageId);
    }

    /** @param  string|null  $messageId  mensagem da pessoa que esta execução responde */
    public function run(AssistantThread $thread, User $user, ?string $messageId = null): void
    {
        /** @phpstan-impure */
        $stopped = fn (): bool => ! self::isCurrent($thread->id, $messageId);
        if ($stopped()) {
            return; // parada ainda na fila
        }
        $model = $thread->provider_model_id !== null ? ProviderModel::query()->with('connection')->where('enabled', true)->find($thread->provider_model_id) : null;
        if ($model === null || ! $model->caps()->tools) {
            $this->fail($thread, 'Escolha um modelo habilitado e com ferramentas para o assistente.');

            return;
        }
        $request = new ChatRequest(
            system: trim((string) file_get_contents(resource_path('prompts/assistente.sistema.md'))),
            messages: self::compact($this->history($thread)),
            tools: AssistantTools::definitions(),
            effort: $model->caps()->effort ? 'medium' : null,
            showReasoning: false,
            maxOutputTokens: 16000,
            cacheKey: 'assistente:'.$thread->id,
            timeoutS: (int) config('ane.claude_code.long_timeout_s'),
            shouldStop: $stopped,
        );
        // Provedores por API: interrompe a resposta enquanto ela chega (confere no máximo uma vez por segundo).
        $checked = microtime(true);
        $onEvent = function () use ($stopped, &$checked): void {
            if (microtime(true) - $checked >= 1) {
                $checked = microtime(true);
                if ($stopped()) {
                    throw new LlmException('Parada pedida no painel.', retryable: false);
                }
            }
        };
        $context = new ChatCallContext('assistente', 'painel');

        try {
            for ($round = 0; ; $round++) {
                $result = $this->gateway->chat($model, $request, $context, $onEvent);
                $thread->increment('cost_micros', (int) $result->costMicros);
                if ($stopped()) {
                    return;
                }
                $calls = $round < self::MAX_ROUNDS ? $result->toolCalls : [];
                AssistantMessage::create(['thread_id' => $thread->id, 'role' => 'assistant', 'text' => $result->text !== '' ? $result->text : null,
                    'tool_calls' => $calls !== [] ? array_map(fn (ToolCall $c) => ['id' => $c->id, 'name' => $c->name, 'arguments' => $c->arguments], $calls) : null,
                    'cost_micros' => (int) $result->costMicros, 'latency_ms' => $result->latencyMs]);
                if ($calls === []) {
                    if ($result->toolCalls !== []) {
                        AssistantMessage::create(['thread_id' => $thread->id, 'role' => 'assistant', 'text' => 'Parei aqui: usei o limite de passos para uma mensagem. Diga "continue" para eu seguir.']);
                    }
                    break;
                }
                $messages = [...$request->messages, $result->asMessage()];
                foreach ($calls as $call) {
                    if ($stopped()) {
                        return;
                    }
                    $out = $this->tools->run($call->name, $call->arguments, $thread, $user);
                    $json = (string) json_encode($out, JSON_UNESCAPED_UNICODE);
                    AssistantMessage::create(['thread_id' => $thread->id, 'role' => 'tool', 'tool_call_id' => $call->id, 'tool_name' => $call->name,
                        'text' => $json, 'is_error' => isset($out['erro'])]);
                    $messages[] = ChatMessage::toolResult($call->id, $json, isset($out['erro']));
                }
                $request = $request->withMessages(self::compact($messages));
            }
        } catch (LlmException $e) {
            if (! $stopped()) {
                $this->fail($thread, $e->getMessage());
            }

            return;
        }
        if (! $stopped()) {
            $thread->forceFill(['status' => AssistantThread::IDLE, 'error' => null])->save();
        }
    }

    /** @return list<ChatMessage> */
    private function history(AssistantThread $thread): array
    {
        /** @var Collection<int, AssistantMessage> $rows */
        $rows = AssistantMessage::query()->where('thread_id', $thread->id)->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse()->values();
        $out = [];
        $results = $rows->where('role', 'tool')->keyBy('tool_call_id');
        foreach ($rows as $m) {
            if ($m->role === 'user') {
                $out[] = ChatMessage::user((string) $m->text);
            } elseif ($m->role === 'evento') {
                $action = $m->action ?? [];
                $out[] = ChatMessage::user('(evento do sistema) '.($action['rotulo'] ?? $m->text).': '.($action['status'] ?? '').(isset($action['resultado']) ? ' — '.$action['resultado'] : ''));
            } elseif ($m->role === 'assistant') {
                $calls = array_map(fn (array $c) => new ToolCall($c['id'], $c['name'], $c['arguments']), $m->tool_calls ?? []);
                $out[] = ChatMessage::assistant((string) $m->text, $calls);
                // Toda chamada precisa de um resultado logo depois (os provedores recusam sem ele), mesmo se a execução parou no meio.
                foreach ($calls as $call) {
                    $result = $results->get($call->id);
                    $out[] = $result !== null
                        ? ChatMessage::toolResult($call->id, (string) $result->text, $result->is_error)
                        : ChatMessage::toolResult($call->id, '{"erro":"não executada: a execução parou antes"}', true);
                }
            }
        }
        // O corte do histórico pode começar no meio de uma rodada: começa sempre numa mensagem da pessoa.
        while ($out !== [] && $out[0]->role !== 'user') {
            array_shift($out);
        }

        return $out;
    }

    /**
     * Encurta resultados e argumentos grandes de ferramentas, menos nas últimas KEEP_FULL mensagens:
     * cada passo reenvia a conversa inteira, e uma ficha de agente de 40 mil caracteres repetida em
     * todo passo deixa o modelo lento (o Claude Code estoura o tempo). O modelo pode chamar de novo.
     *
     * @param  list<ChatMessage>  $messages
     * @return list<ChatMessage>
     */
    public static function compact(array $messages): array
    {
        $limit = count($messages) - self::KEEP_FULL;
        foreach ($messages as $i => $m) {
            if ($i >= $limit) {
                break;
            }
            if ($m->role === 'tool' && mb_strlen($m->text) > self::OLD_TOOL_CHARS) {
                $messages[$i] = ChatMessage::toolResult((string) $m->toolCallId, mb_substr($m->text, 0, self::OLD_TOOL_CHARS)
                    .'… [resultado antigo de '.mb_strlen($m->text).' caracteres, encurtado para poupar contexto: chame a ferramenta de novo se precisar dos detalhes]', $m->isError);
            } elseif ($m->role === 'assistant' && $m->toolCalls !== [] && mb_strlen((string) json_encode(array_map(fn (ToolCall $c) => $c->arguments, $m->toolCalls))) > self::OLD_TOOL_CHARS) {
                $calls = array_map(fn (ToolCall $c) => new ToolCall($c->id, $c->name, self::shorten($c->arguments)), $m->toolCalls);
                $messages[$i] = ChatMessage::assistant($m->text, $calls);
            }
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function shorten(array $arguments): array
    {
        foreach ($arguments as $key => $value) {
            if (is_string($value) && mb_strlen($value) > 600) {
                $arguments[$key] = mb_substr($value, 0, 600).'… [texto de '.mb_strlen($value).' caracteres, já aplicado]';
            }
        }

        return $arguments;
    }

    private function fail(AssistantThread $thread, string $error): void
    {
        $thread->forceFill(['status' => AssistantThread::FAILED, 'error' => mb_substr($error, 0, 2000)])->save();
    }
}
