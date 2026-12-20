<?php

namespace App\Domain\Ai\Agents;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\PromptLocks;
use App\Domain\Llm\LlmException;
use Illuminate\Validation\ValidationException;

/**
 * Teste rápido do RASCUNHO de um agente num chat isolado (sem fluxo, sem ferramentas e sem
 * gravar nada na conversa de clientes). Custos entram em llm_calls como "teste_agente".
 */
final class AgentTester
{
    public function __construct(private readonly ChatGateway $gateway, private readonly TestAttachments $attachments) {}

    /**
     * @param  list<array{role: 'user'|'assistant', text: string, attachment?: array<string, mixed>}>  $history  a última é do usuário
     *
     * @throws LlmException|ValidationException
     */
    public function reply(Agent $agent, array $history): ChatResult
    {
        $model = $agent->provider_model_id !== null ? ProviderModel::query()->with('connection')->find($agent->provider_model_id) : null;
        if ($model === null) {
            throw ValidationException::withMessages(['provider_model_id' => 'Escolha o modelo do agente antes de testar.']);
        }
        $prompt = trim($agent->prompt) !== '' ? PromptLocks::strip($agent->prompt) : "Você é {$agent->name}. {$agent->role}\n\n{$agent->instructions}";

        $messages = $this->messages($history, $model->caps()->vision);
        // As orientações ativas da supervisão entram como no atendimento real.
        $guidance = AgentFeedback::query()->where('agent_id', $agent->id)->where('active', true)->whereIn('kind', AgentFeedback::GUIDING)
            ->with('fromAgent')->orderByDesc('created_at')->limit(AgentFeedback::IN_CONTEXT)->get()->reverse()
            ->map(fn (AgentFeedback $f) => "- {$f->fromAgent->name} ({$f->kind}): {$f->text}")->implode("\n");
        if ($guidance !== '') {
            $prompt .= "\n\n# Orientações da supervisão (siga nestes e nos próximos atendimentos)\n$guidance";
        }

        return $this->gateway->chat($model, new ChatRequest(
            system: $prompt."\n\n(Modo de teste no painel: responda como responderia ao cliente. Ferramentas e outros agentes ainda não estão disponíveis aqui.)",
            messages: $messages,
            effort: $model->caps()->effort && in_array($agent->effort, ChatRequest::EFFORTS, true) ? $agent->effort : null,
            showReasoning: $agent->show_reasoning,
            maxOutputTokens: $agent->max_output_tokens,
        ), new ChatCallContext('teste_agente', 'painel'));
    }

    /**
     * Anexos: os mais recentes vão como imagem (se o modelo lê imagens); todos levam a etiqueta e,
     * no PDF, o texto extraído, para o modelo saber o que recebeu.
     *
     * @param  list<array{role: 'user'|'assistant', text: string, attachment?: array<string, mixed>}>  $history
     * @return list<ChatMessage>
     */
    private function messages(array $history, bool $vision): array
    {
        $withFiles = array_keys(array_filter($history, fn (array $m) => isset($m['attachment'])));
        $recent = array_slice($withFiles, -TestAttachments::IMAGES_IN_HISTORY);

        $out = [];
        foreach ($history as $i => $m) {
            if ($m['role'] === 'assistant') {
                $out[] = ChatMessage::assistant($m['text']);

                continue;
            }
            $attachment = $m['attachment'] ?? null;
            if ($attachment === null) {
                $out[] = ChatMessage::user($m['text']);

                continue;
            }
            $sendImages = $vision && in_array($i, $recent, true);
            $isPdf = ($attachment['kind'] ?? '') === 'pdf';
            $label = $isPdf
                ? sprintf('[Anexo do cliente: %s, PDF com %d página(s)%s]', $attachment['name'] ?? 'arquivo', (int) ($attachment['totalPages'] ?? 1),
                    $sendImages ? sprintf(', as %d primeiras vão como imagem', (int) ($attachment['pages'] ?? 1)) : '')
                : sprintf('[Anexo do cliente: imagem %s]', $attachment['name'] ?? '');
            if (! $sendImages) {
                $label .= $vision ? ' (imagem de uma mensagem antiga: não reenviada)' : ' (o modelo deste agente não lê imagens)';
            }
            $parts = [$label];
            if ($isPdf && ($text = $this->attachments->text($attachment)) !== '') {
                $parts[] = "Texto extraído do PDF:\n$text";
            }
            if (trim($m['text']) !== '') {
                $parts[] = $m['text'];
            }
            $out[] = ChatMessage::user(implode("\n\n", $parts), $sendImages ? $this->attachments->images($attachment) : []);
        }

        return $out;
    }
}
