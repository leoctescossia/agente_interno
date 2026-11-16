<?php

namespace App\Domain\Response;

use App\Domain\Flow\Templates\ResolvedItem;
use App\Domain\Flow\Templates\TemplateRenderer;
use App\Domain\Flow\Templates\TemplateSet;
use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmGateway;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\Prompts\PromptRepository;
use Illuminate\Support\Facades\Log;

/**
 * Responder (RESPOSTAS_E_ANALISES §A.5–A.6):
 *  - itens `exato` saem como estão (sem LLM);
 *  - itens `adaptavel` são reescritos em UMA chamada, partindo do texto-base;
 *  - validação; falhou → regenera uma vez com os motivos → volta ao texto-base aprovado
 *    → ainda falhou → template `contingencia` + handoff (falha_validacao).
 */
final class Responder
{
    public function __construct(
        private readonly LlmGateway $llm,
        private readonly PromptRepository $prompts,
        private readonly OutputValidator $validator,
        private readonly TemplateRenderer $renderer,
    ) {}

    /**
     * @param  list<ResolvedItem>  $items
     * @param  array<string, mixed>  $context  dados para o LLM (estilo, etapa, histórico curto…)
     */
    public function compose(array $items, ValidationContext $validation, TemplateSet $templates, array $context, LlmCallContext $call): ComposedResponse
    {
        $log = [];
        $adaptive = array_values(array_filter($items, fn (ResolvedItem $i) => $i->adaptive()));

        if ($adaptive !== []) {
            $reasons = [];
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $rewritten = $this->rewrite($items, $context, $reasons, $call);
                if ($rewritten === null) {
                    $log[] = ['tentativa' => $attempt, 'resultado' => 'llm_indisponivel'];
                    break;
                }
                foreach ($adaptive as $item) {
                    $item->text = $rewritten[$item->id]['texto'] ?? $item->baseText;
                    $item->sources = $rewritten[$item->id]['fontes'] ?? [];
                    $item->origin = isset($rewritten[$item->id]) ? 'llm' : 'template';
                }

                $violations = $this->validator->validate($adaptive, $validation);
                $log[] = ['tentativa' => $attempt, 'violacoes' => array_map(fn (Violation $v) => $v->toArray(), $violations)];
                if ($violations === []) {
                    break;
                }
                $reasons = $violations;
                if ($attempt === 2) {
                    foreach ($adaptive as $item) {
                        $item->text = $item->baseText; // texto aprovado do template (sem_base para dúvidas)
                        $item->sources = [];
                        $item->origin = 'template_contingencia';
                    }
                }
            }
            if ($rewritten === null) {
                foreach ($adaptive as $item) {
                    $item->text = $item->baseText;
                    $item->origin = 'template';
                }
            }
        }

        // Conferência final de tudo o que sai (inclusive exatos, que já foram validados na publicação).
        $final = $this->validator->validate($items, $validation);
        if ($final === []) {
            return new ComposedResponse($items, $log);
        }

        $log[] = ['final' => array_map(fn (Violation $v) => $v->toArray(), $final)];
        Log::warning('resposta.bloqueada_pelo_validador', ['violacoes' => array_map(fn (Violation $v) => $v->rule, $final)]);

        $contingency = $templates->get('contingencia');
        $items = $contingency === null ? [] : [new ResolvedItem('c1', 'contingencia', 'contingencia', $contingency->version,
            $text = $this->renderer->render($contingency->body, []), 'exato', [], null, $text)];

        return new ComposedResponse($items, $log, 'falha_validacao');
    }

    /**
     * @param  list<ResolvedItem>  $items
     * @param  array<string, mixed>  $context
     * @param  list<Violation>  $reasons
     * @return array<string, array{texto: string, fontes: list<string>}>|null null se o LLM falhou
     */
    private function rewrite(array $items, array $context, array $reasons, LlmCallContext $call): ?array
    {
        $prompt = $this->prompts->get('responder');
        $plan = array_map(fn (ResolvedItem $i) => $i->knowledge !== [] ? [
            'item_id' => $i->id,
            'acao' => 'responder_com_base',
            'pergunta' => $i->knowledgeQuery,
            'trechos' => array_map(fn ($c) => ['id' => $c['id'], 'texto' => $c['texto']], $i->knowledge),
            'texto_se_nao_houver_resposta' => $i->baseText,
        ] : [
            'item_id' => $i->id,
            'acao' => $i->adaptive() ? 'reescrever' : 'fixo',
            'texto_base' => $i->baseText,
            'trechos_obrigatorios' => $i->requiredSnippets,
        ], $items);

        $json = fn (mixed $v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $messages = [
            ['role' => 'system', 'text' => $prompt->content],
            ['role' => 'user', 'text' => "<contexto>\n".$json($context)."\n</contexto>\n<plano>\n".$json($plan)."\n</plano>"],
        ];
        if ($reasons !== []) {
            $messages[] = ['role' => 'user', 'text' => 'A versão anterior foi recusada pelo validador: '
                .implode('; ', array_map(fn (Violation $v) => "{$v->itemId}: {$v->rule} ({$v->detail})", $reasons)).'. Corrija.'];
        }

        $ids = array_values(array_map(fn (ResolvedItem $i) => $i->id, array_filter($items, fn (ResolvedItem $i) => $i->adaptive())));
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['itens'], 'properties' => [
            'itens' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['item_id', 'texto', 'fontes'],
                'properties' => ['item_id' => ['type' => 'string', 'enum' => $ids], 'texto' => ['type' => 'string'], 'fontes' => ['type' => 'array', 'items' => ['type' => 'string']]]]],
        ]];

        try {
            $response = $this->llm->call(new LlmRequest('responder', 'resposta', $messages, $schema, 'resposta', [], 'resp:'.$prompt->id, null, [$prompt->id]), $call);
        } catch (LlmException $e) {
            Log::warning('resposta.llm_indisponivel', ['erro' => $e->getMessage()]);

            return null;
        }

        $out = [];
        foreach ((array) ($response->json['itens'] ?? []) as $row) {
            if (is_array($row) && isset($row['item_id'], $row['texto']) && in_array($row['item_id'], $ids, true)) {
                $out[(string) $row['item_id']] = [
                    'texto' => trim((string) $row['texto']),
                    'fontes' => array_values(array_filter((array) ($row['fontes'] ?? []), 'is_string')),
                ];
            }
        }

        return $out;
    }
}
