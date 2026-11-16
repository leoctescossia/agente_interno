<?php

namespace App\Domain\Flow\Templates;

use App\Domain\Flow\Engine\PlanItem;
use App\Domain\Flow\Exceptions\FlowRuntimeError;

/**
 * Transforma o plano do motor em textos.
 *
 * Fase 3: só templates. Itens `adaptavel` saem como o texto do template (a reescrita pelo LLM entra
 * na Fase 4) e respostas de conhecimento usam o template `sem_base` (a base de conhecimento entra
 * na Fase 6) — o núcleo nunca inventa uma resposta.
 */
final class PlanRenderer
{
    public function __construct(private readonly TemplateRenderer $renderer) {}

    /**
     * @param  list<PlanItem>  $plan
     * @return array{texts: list<string>, pending_question: string|null, templates_used: list<string>}
     */
    public function render(array $plan, TemplateSet $templates, ?string $previousQuestion): array
    {
        $texts = [];
        $pending = null;
        $used = [];

        foreach ($plan as $item) {
            [$key, $variables] = $this->resolve($item, $templates, $pending ?? $previousQuestion);
            $template = $templates->get($key);

            if ($template === null) {
                if ($item->optional) {
                    continue;
                }
                throw new FlowRuntimeError("Template não encontrado: $key");
            }

            $text = $this->renderer->render($template->body, $variables);
            $texts[] = $text;
            $used[] = $key.'@v'.$template->version;

            // A "última pergunta" é a pergunta da etapa, nunca o texto de esclarecimento ou de retomada.
            if ($item->pendingQuestion && in_array($item->type, [PlanItem::TEMPLATE, PlanItem::REPEAT_QUESTION], true)) {
                $pending = $text;
            } elseif ($item->type === PlanItem::RESUME_STEP) {
                $pending = $this->questionText($item, $templates) ?? $pending;
            }
        }

        return ['texts' => $texts, 'pending_question' => $pending, 'templates_used' => $used];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function resolve(PlanItem $item, TemplateSet $templates, ?string $question): array
    {
        return match ($item->type) {
            PlanItem::TEMPLATE => [(string) $item->template, $item->variables],
            PlanItem::REPEAT_QUESTION => [$this->shortFirst((string) $item->template, $templates), $item->variables],
            PlanItem::RESUME_STEP => $templates->has('retomar_etapa')
                ? ['retomar_etapa', ['pergunta' => $this->questionText($item, $templates) ?? $question ?? '']]
                : [$this->shortFirst((string) $item->template, $templates), $item->variables],
            PlanItem::CLARIFICATION => ['esclarecimento', ['pergunta' => $question ?? '']],
            PlanItem::KNOWLEDGE_ANSWER => ['sem_base', []],
            default => throw new FlowRuntimeError("Item de plano desconhecido: {$item->type}"),
        };
    }

    private function shortFirst(string $key, TemplateSet $templates): string
    {
        return $templates->has($key.'.curto') ? $key.'.curto' : $key;
    }

    private function questionText(PlanItem $item, TemplateSet $templates): ?string
    {
        if ($item->template === null) {
            return null;
        }
        $template = $templates->get($this->shortFirst($item->template, $templates));

        return $template !== null ? $this->renderer->render($template->body, $item->variables) : null;
    }
}
