<?php

namespace App\Domain\Flow\Templates;

use App\Domain\Flow\Engine\PlanItem;
use App\Domain\Flow\Exceptions\FlowRuntimeError;

/**
 * Resolve o plano do motor em itens com texto-base (templates renderizados).
 *
 * - Respostas de conhecimento usam o template `sem_base` até existir a base de conhecimento
 *   (Fase 6): o núcleo nunca inventa resposta.
 * - O modo vem do item do plano (etapa) ou do próprio template.
 */
final class PlanRenderer
{
    public function __construct(private readonly TemplateRenderer $renderer) {}

    /**
     * @param  list<PlanItem>  $plan
     * @return list<ResolvedItem>
     */
    public function resolve(array $plan, TemplateSet $templates, ?string $previousQuestion): array
    {
        $items = [];
        $question = $previousQuestion;

        foreach ($plan as $item) {
            [$key, $variables, $questionText] = $this->target($item, $templates, $question);
            $template = $templates->get($key);

            if ($template === null) {
                if ($item->optional) {
                    continue;
                }
                throw new FlowRuntimeError("Template não encontrado: $key");
            }

            $text = $this->renderer->render($template->body, $variables);
            if ($item->pendingQuestion && in_array($item->type, [PlanItem::TEMPLATE, PlanItem::REPEAT_QUESTION], true)) {
                $questionText = $text;
            }
            if ($questionText !== null) {
                $question = $questionText;
            }

            $mode = $item->mode === 'adaptavel' || $template->mode === 'adaptavel' ? 'adaptavel' : 'exato';
            $items[] = $resolved = new ResolvedItem(
                'p'.(count($items) + 1),
                $item->type,
                $key,
                $template->version,
                $text,
                $mode,
                array_map(fn (string $s) => $this->renderer->render($s, $variables + ['pergunta' => $question ?? '']), $template->required_snippets),
                $questionText,
                $text,
            );
            if ($item->type === PlanItem::KNOWLEDGE_ANSWER) {
                $resolved->knowledgeQuery = $item->query;
            }
        }

        return $items;
    }

    /**
     * Compatível com a Fase 3: textos-base, pergunta pendente e templates usados.
     *
     * @param  list<PlanItem>  $plan
     * @return array{texts: list<string>, pending_question: string|null, templates_used: list<string>}
     */
    public function render(array $plan, TemplateSet $templates, ?string $previousQuestion): array
    {
        $items = $this->resolve($plan, $templates, $previousQuestion);

        return [
            'texts' => array_map(fn (ResolvedItem $i) => $i->text, $items),
            'pending_question' => self::pendingQuestion($items),
            'templates_used' => array_map(fn (ResolvedItem $i) => $i->templateKey.'@v'.$i->templateVersion, $items),
        ];
    }

    /** @param list<ResolvedItem> $items */
    public static function pendingQuestion(array $items): ?string
    {
        $pending = null;
        foreach ($items as $item) {
            if ($item->questionText !== null) {
                $pending = $item->questionText;
            }
        }

        return $pending;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: string|null} chave, variáveis, texto da pergunta (se o item a carrega)
     */
    private function target(PlanItem $item, TemplateSet $templates, ?string $question): array
    {
        return match ($item->type) {
            PlanItem::TEMPLATE => [(string) $item->template, $item->variables, null],
            PlanItem::REPEAT_QUESTION => [$this->shortFirst((string) $item->template, $templates), $item->variables, null],
            PlanItem::RESUME_STEP => $this->resume($item, $templates, $question),
            PlanItem::CLARIFICATION => ['esclarecimento', ['pergunta' => $question ?? ''], null],
            PlanItem::KNOWLEDGE_ANSWER => ['sem_base', [], null],
            default => throw new FlowRuntimeError("Item de plano desconhecido: {$item->type}"),
        };
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: string|null} */
    private function resume(PlanItem $item, TemplateSet $templates, ?string $question): array
    {
        $stepQuestion = null;
        if ($item->template !== null && ($template = $templates->get($this->shortFirst($item->template, $templates))) !== null) {
            $stepQuestion = $this->renderer->render($template->body, $item->variables);
        }

        if ($templates->has('retomar_etapa')) {
            return ['retomar_etapa', ['pergunta' => $stepQuestion ?? $question ?? ''], $stepQuestion];
        }

        return [$this->shortFirst((string) $item->template, $templates), $item->variables, $stepQuestion];
    }

    private function shortFirst(string $key, TemplateSet $templates): string
    {
        return $templates->has($key.'.curto') ? $key.'.curto' : $key;
    }
}
