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

/** Roda uma vez do assistente do painel (D-125): conversa → modelo → ferramentas → resposta. */
final class PanelAssistant
{
    /** Rodadas de ferramenta por mensagem da pessoa. */
    public const MAX_ROUNDS = 20;

    /** Mensagens anteriores enviadas ao modelo. */
    private const HISTORY = 60;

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

    public function run(AssistantThread $thread, User $user): void
    {
        $model = $thread->provider_model_id !== null ? ProviderModel::query()->with('connection')->where('enabled', true)->find($thread->provider_model_id) : null;
        if ($model === null || ! $model->caps()->tools) {
            $this->fail($thread, 'Escolha um modelo habilitado e com ferramentas para o assistente.');

            return;
        }
        $request = new ChatRequest(
            system: trim((string) file_get_contents(resource_path('prompts/assistente.sistema.md'))),
            messages: $this->history($thread),
            tools: AssistantTools::definitions(),
            effort: $model->caps()->effort ? 'medium' : null,
            showReasoning: false,
            maxOutputTokens: 16000,
            cacheKey: 'assistente:'.$thread->id,
        );
        $context = new ChatCallContext('assistente', 'painel');

        try {
            for ($round = 0; ; $round++) {
                $result = $this->gateway->chat($model, $request, $context);
                $thread->increment('cost_micros', (int) $result->costMicros);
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
                    $out = $this->tools->run($call->name, $call->arguments, $thread, $user);
                    $json = (string) json_encode($out, JSON_UNESCAPED_UNICODE);
                    AssistantMessage::create(['thread_id' => $thread->id, 'role' => 'tool', 'tool_call_id' => $call->id, 'tool_name' => $call->name,
                        'text' => $json, 'is_error' => isset($out['erro'])]);
                    $messages[] = ChatMessage::toolResult($call->id, $json, isset($out['erro']));
                }
                $request = $request->withMessages($messages);
            }
        } catch (LlmException $e) {
            $this->fail($thread, $e->getMessage());

            return;
        }
        $thread->forceFill(['status' => AssistantThread::IDLE, 'error' => null])->save();
    }

    /** @return list<ChatMessage> */
    private function history(AssistantThread $thread): array
    {
        /** @var Collection<int, AssistantMessage> $rows */
        $rows = AssistantMessage::query()->where('thread_id', $thread->id)->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse()->values();
        $out = [];
        $open = [];
        foreach ($rows as $m) {
            if ($m->role === 'user') {
                $out[] = ChatMessage::user((string) $m->text);
            } elseif ($m->role === 'evento') {
                $action = $m->action ?? [];
                $out[] = ChatMessage::user('(evento do sistema) '.($action['rotulo'] ?? $m->text).': '.($action['status'] ?? '').(isset($action['resultado']) ? ' — '.$action['resultado'] : ''));
            } elseif ($m->role === 'assistant') {
                $calls = array_map(fn (array $c) => new ToolCall($c['id'], $c['name'], $c['arguments']), $m->tool_calls ?? []);
                $open = array_column($m->tool_calls ?? [], 'id');
                $out[] = ChatMessage::assistant((string) $m->text, $calls);
            } elseif ($m->role === 'tool' && in_array($m->tool_call_id, $open, true)) {
                $out[] = ChatMessage::toolResult((string) $m->tool_call_id, (string) $m->text, $m->is_error);
            }
        }
        // O corte do histórico pode começar no meio de uma rodada: começa sempre numa mensagem da pessoa.
        while ($out !== [] && $out[0]->role !== 'user') {
            array_shift($out);
        }

        return $out;
    }

    private function fail(AssistantThread $thread, string $error): void
    {
        $thread->forceFill(['status' => AssistantThread::FAILED, 'error' => mb_substr($error, 0, 2000)])->save();
    }
}
