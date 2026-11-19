<?php

namespace App\Domain\Panel;

use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\FlowPublisher;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\MessageTemplate;
use App\Domain\Flow\Templates\TemplateRenderer;
use App\Domain\Flow\Templates\TemplateRepository;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Nova versão de um template pelo painel. Templates ativos valem na hora para as versões publicadas,
 * então a mudança só é confirmada se toda versão publicada afetada continuar válida
 * (variáveis fornecidas, trechos obrigatórios, regras de saída do tenant), como na publicação.
 */
final class TemplateEditor
{
    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly FlowPublisher $publisher,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws FlowCompilationFailed */
    public function saveVersion(MessageTemplate $current, string $mode, string $body, string $reason, User $user): MessageTemplate
    {
        $analysis = TemplateRenderer::analyze($body);
        $errors = $analysis['errors'];
        foreach ($current->required_snippets as $snippet) {
            if (! str_contains($body, $snippet)) {
                $errors[] = "trecho obrigatório `$snippet` não aparece no texto";
            }
        }
        if (trim($body) === '') {
            $errors[] = 'texto vazio';
        }
        if ($errors !== []) {
            throw new FlowCompilationFailed($errors);
        }

        return DB::transaction(function () use ($current, $mode, $body, $analysis, $reason, $user): MessageTemplate {
            $new = $this->templates->upsert($current->flow_definition_id, $current->key, [
                'mode' => $mode,
                'body' => $body,
                'variables' => $analysis['variables'],
                'required_snippets' => $current->required_snippets,
            ], AuditLogger::actor($user));

            // Template do tenant (sem fluxo) vale para todos os fluxos do tenant.
            $definitions = FlowDefinition::query()->with('publishedVersion')
                ->when($current->flow_definition_id !== null, fn ($q) => $q->whereKey($current->flow_definition_id))
                ->get();
            foreach ($definitions as $definition) {
                if ($definition->publishedVersion !== null) {
                    $this->publisher->check($definition->publishedVersion); // lança e desfaz a transação
                }
            }

            if ($new->id !== $current->id) {
                $this->audit->log(AuditLogger::EDIT_TEMPLATE, $new,
                    ['version' => $current->version, 'mode' => $current->mode, 'body' => $current->body],
                    ['version' => $new->version, 'mode' => $new->mode, 'body' => $new->body], $reason, $user);
            }

            return $new;
        });
    }
}
