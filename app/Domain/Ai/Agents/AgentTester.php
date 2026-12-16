<?php

namespace App\Domain\Ai\Agents;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Llm\LlmException;
use Illuminate\Validation\ValidationException;

/**
 * Teste rápido do RASCUNHO de um agente num chat isolado (sem fluxo, sem ferramentas e sem
 * gravar nada na conversa de clientes). Custos entram em llm_calls como "teste_agente".
 */
final class AgentTester
{
    public function __construct(private readonly ChatGateway $gateway) {}

    /**
     * @param  list<array{role: 'user'|'assistant', text: string}>  $history  a última é do usuário
     *
     * @throws LlmException|ValidationException
     */
    public function reply(Agent $agent, array $history): ChatResult
    {
        $model = $agent->provider_model_id !== null ? ProviderModel::query()->with('connection')->find($agent->provider_model_id) : null;
        if ($model === null) {
            throw ValidationException::withMessages(['provider_model_id' => 'Escolha o modelo do agente antes de testar.']);
        }
        $prompt = trim($agent->prompt) !== '' ? $agent->prompt : "Você é {$agent->name}. {$agent->role}\n\n{$agent->instructions}";

        $messages = array_map(
            fn (array $m) => $m['role'] === 'user' ? ChatMessage::user($m['text']) : ChatMessage::assistant($m['text']),
            $history,
        );

        return $this->gateway->chat($model, new ChatRequest(
            system: $prompt."\n\n(Modo de teste no painel: responda como responderia ao cliente. Ferramentas e outros agentes ainda não estão disponíveis aqui.)",
            messages: $messages,
            effort: $model->caps()->effort && in_array($agent->effort, ChatRequest::EFFORTS, true) ? $agent->effort : null,
            showReasoning: $agent->show_reasoning,
            maxOutputTokens: $agent->max_output_tokens,
        ), new ChatCallContext('teste_agente', 'painel'));
    }
}
