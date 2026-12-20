<?php

namespace App\Domain\Ai\Agents;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentPromptGeneration;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Llm\LlmException;

/**
 * Gera o prompt de sistema de um agente a partir das instruções do usuário (docs/AGENTES.md §7).
 * O contexto (outros agentes, ferramentas e, na fase D, etapas e vizinhos do fluxo) entra no pedido;
 * o contrato de saída NÃO entra: o sistema o acrescenta na execução.
 */
final class PromptGenerator
{
    public function __construct(private readonly ChatGateway $gateway) {}

    /**
     * @param  array<string, mixed>  $extraContext  ex.: etapas e vizinhos no fluxo
     *
     * @throws LlmException
     */
    public function generate(Agent $agent, ProviderModel $generator, string $actor, array $extraContext = []): string
    {
        $context = $this->context($agent, $extraContext);
        $result = $this->gateway->chat($generator, new ChatRequest(
            system: (string) file_get_contents(resource_path(match (true) {
                $agent->isModelExpert() => 'prompts/agentes.gerador_prompt_especialista_modelos.md',
                $agent->isSupervisor() => 'prompts/agentes.gerador_prompt_supervisor.md',
                default => 'prompts/agentes.gerador_prompt.md',
            })),
            messages: [ChatMessage::user($this->brief($agent, $context))],
            effort: $generator->caps()->effort ? 'medium' : null,
            showReasoning: false,
            maxOutputTokens: 6000,
        ), new ChatCallContext('gerar_prompt_agente', 'painel'));

        $prompt = trim((string) preg_replace('/^```(?:markdown|md)?\s*|\s*```$/', '', trim($result->text)));
        if ($prompt === '') {
            throw new LlmException('O modelo gerador devolveu um prompt vazio.', retryable: true, invalidOutput: true);
        }

        AgentPromptGeneration::create([
            'agent_id' => $agent->id,
            'provider_model_id' => $generator->id,
            'instructions' => $agent->instructions,
            'context' => $context,
            'prompt' => $prompt,
            'created_by' => $actor,
        ]);

        return $prompt;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function context(Agent $agent, array $extra): array
    {
        $others = Agent::query()->active()->whereKeyNot($agent->id)->orderBy('name')->get(['name', 'role', 'key'])
            ->map(fn (Agent $a) => ['nome' => $a->name, 'papel' => $a->role])->values()->all();
        $tools = array_values(array_map(
            fn (string $key) => AgentTools::CATALOG[$key]['label'].': '.AgentTools::CATALOG[$key]['description'],
            array_filter($agent->tools, fn ($k) => isset(AgentTools::CATALOG[$k])),
        ));

        return ['outros_agentes' => $others, 'ferramentas' => $tools, ...$extra];
    }

    /** @param array<string, mixed> $context */
    private function brief(Agent $agent, array $context): string
    {
        $lines = ['# Agente', "Nome: {$agent->name}", 'Tipo: '.match (true) {
            $agent->isModelExpert() => 'especialista em modelos de IA (confere o modelo de todos os agentes)',
            $agent->isSupervisor() => 'supervisão (revisa o trabalho dos agentes de atendimento)',
            default => 'atendimento',
        }];
        if ($agent->role !== '') {
            $lines[] = "Papel: {$agent->role}";
        }
        $lines[] = '';
        $lines[] = '# Instruções do usuário';
        $lines[] = trim($agent->instructions) !== '' ? trim($agent->instructions) : '(nenhuma: deduza do nome e do papel)';
        $lines[] = '';
        $lines[] = '# Contexto da plataforma';
        $lines[] = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return implode("\n", $lines);
    }
}
