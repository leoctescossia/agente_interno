<?php

namespace App\Domain\Flow;

use App\Domain\Flow\Compiler\FlowCompiler;
use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Flow\Templates\ResolvedItem;
use App\Domain\Flow\Templates\TemplateRepository;
use App\Domain\Flow\Templates\TemplateSet;
use App\Domain\Llm\Models\OutputRule;
use App\Domain\Response\OutputValidator;
use App\Domain\Response\ValidationContext;
use Illuminate\Support\Facades\DB;

/**
 * Publica uma versão (conversas NOVAS passam a usá-la). Rollback = publicar uma versão anterior.
 * Conversas em andamento continuam na versão em que começaram (migração só explícita).
 */
final class FlowPublisher
{
    public function __construct(
        private readonly FlowCompiler $compiler,
        private readonly TemplateRepository $templates,
        private readonly OutputValidator $validator,
    ) {}

    /**
     * Templates são enviados sem passar por LLM: precisam respeitar as regras de saída do tenant
     * (termos proibidos, sistemas internos, identidade) já na publicação.
     *
     * @throws FlowCompilationFailed
     */
    private function assertTemplatesPassOutputRules(TemplateSet $templates): void
    {
        $context = new ValidationContext(
            new ParameterSnapshot([...config('ane.flow.core_parameters'), 'saida.max_caracteres' => PHP_INT_MAX]),
            ['*'],
            [],
            [],
            OutputRule::activeRules(),
        );

        $errors = [];
        foreach ($templates->all() as $key => $template) {
            // Variáveis viram marcadores neutros: só o texto fixo do template é avaliado.
            $text = (string) preg_replace('/\{\{[^}]*\}\}/', 'X', $template->body);
            $item = new ResolvedItem($key, 'template', $key, $template->version, $text, $template->mode, [], null, $text);
            foreach ($this->validator->check($item, $context) as $violation) {
                if (in_array($violation->rule, ['termo_proibido', 'sistemas_internos', 'identidade'], true)) {
                    $errors[] = "templates.$key: {$violation->rule} ({$violation->detail})";
                }
            }
        }

        if ($errors !== []) {
            throw new FlowCompilationFailed($errors);
        }
    }

    /**
     * Recompila a versão com os templates ATUAIS e confere os templates contra as regras de saída.
     * Um template apagado ou alterado depois da importação é detectado aqui.
     *
     * @throws FlowCompilationFailed
     */
    public function check(FlowVersion $version): void
    {
        $templates = $this->templates->forFlow($version->flow_definition_id);
        $this->compiler->compile($version->source_yaml, $templates->variablesByKey(), databaseTemplatesWin: true)->compiledOrFail();
        $this->assertTemplatesPassOutputRules($templates);
    }

    /** @throws FlowCompilationFailed */
    public function publish(FlowVersion $version, ?string $actor = null): FlowVersion
    {
        $this->check($version);

        return DB::transaction(function () use ($version, $actor): FlowVersion {
            $definition = FlowDefinition::query()->whereKey($version->flow_definition_id)->lockForUpdate()->firstOrFail();

            FlowVersion::query()->where('flow_definition_id', $definition->id)
                ->where('status', FlowVersion::STATUS_PUBLISHED)->whereKeyNot($version->id)
                ->update(['status' => FlowVersion::STATUS_ARCHIVED]);

            $version->update(['status' => FlowVersion::STATUS_PUBLISHED, 'published_at' => now(), 'published_by' => $actor]);
            $definition->update(['published_version_id' => $version->id]);

            return $version;
        });
    }
}
