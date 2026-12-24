<?php

namespace App\Domain\FollowUp;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Llm\LlmException;
use App\Domain\Memory\MemoryWindow;
use App\Domain\Tenancy\TenantContext;

/** Pede ao agente de follow-up a próxima mensagem para o lead. */
final class FollowUpWriter
{
    public const PLAYBOOK = <<<'TXT'
## Como fazer follow-up
Você está retomando um cliente que demonstrou interesse e não fechou. São no máximo 5 contatos em 15 dias.
- Vá direto ao ponto e conduza para o fechamento: termine com um próximo passo simples.
- Cada contato traz algo útil e novo; nunca repita o anterior nem pergunte só "e aí, conseguiu ver?".
- Ajude a decidir: responda a dúvida ou a objeção que ficou na conversa.
- Só avise que uma condição está acabando se ela estiver em "Condição atual". Não invente desconto, prazo, preço nem escassez.
- No último contato, encerre com educação e deixe a porta aberta.
- Se o cliente pediu para não ser procurado, recusou de forma clara ou já fechou, não mande nada ("enviar": false).
- Escreva como no WhatsApp: curto, sem títulos e sem listas.
TXT;

    public function __construct(private readonly ChatGateway $gateway) {}

    /**
     * @return array{send: bool, text: string, reason: string}
     *
     * @throws LlmException
     */
    public function write(Agent $agent, Conversation $conversation, FollowUp $followUp, FollowUpSettings $settings): array
    {
        $version = AgentVersion::query()->findOrFail($agent->published_version_id);
        $model = ProviderModel::query()->with('connection')->where('enabled', true)->find($version->provider_model_id)
            ?? throw new LlmException('O agente de follow-up está sem modelo habilitado.', retryable: false);

        $lines = Message::query()->where('conversation_id', $conversation->id)->where('shadow', false)
            ->when(MemoryWindow::since(app(TenantContext::class)->tenant()), fn ($q, $since) => $q->where('received_at', '>=', $since))->orderByDesc('received_at')->limit(40)->get()->reverse()
            ->map(fn (Message $m) => ($m->direction === Message::DIRECTION_IN ? 'Cliente' : 'Nós').' ('.$m->received_at->format('d/m H:i').'): '.($m->content ?? '[arquivo]'));
        $number = $followUp->step + 1;
        $input = "Conversa até aqui:\n".$lines->implode("\n")
            ."\n\nEtapa do cliente: ".($conversation->stateRecord->etapa ?? 'não classificada')
            ."\nEste é o contato {$number} de ".count($settings->days).'.';

        $result = $this->gateway->chat($model, new ChatRequest(
            system: $version->prompt."\n\n".self::PLAYBOOK."\n\n## Condição atual\n".($settings->offer !== '' ? $settings->offer : 'Nenhuma condição especial.'),
            messages: [ChatMessage::user($input)],
            outputSchema: ['type' => 'object', 'additionalProperties' => false, 'required' => ['enviar', 'mensagem', 'motivo'], 'properties' => [
                'enviar' => ['type' => 'boolean'], 'mensagem' => ['type' => 'string'], 'motivo' => ['type' => 'string'],
            ]],
            schemaName: 'follow_up',
            maxOutputTokens: $version->max_output_tokens,
            cacheKey: 'follow_up:'.$version->id,
        ), new ChatCallContext('follow_up:'.$agent->key, 'agente', $conversation->id));

        $json = $result->json() ?? throw new LlmException('O agente de follow-up não devolveu o JSON pedido.', retryable: true, invalidOutput: true);
        $text = trim((string) ($json['mensagem'] ?? ''));

        return ['send' => ($json['enviar'] ?? false) === true && $text !== '', 'text' => $text, 'reason' => trim((string) ($json['motivo'] ?? ''))];
    }
}
