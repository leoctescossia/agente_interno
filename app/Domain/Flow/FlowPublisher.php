<?php

namespace App\Domain\Flow;

use App\Domain\Flow\Compiler\FlowCompiler;
use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Flow\Templates\TemplateRepository;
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
    ) {}

    /** @throws FlowCompilationFailed */
    public function publish(FlowVersion $version, ?string $actor = null): FlowVersion
    {
        // Recompila com os templates ATUAIS: um template apagado ou alterado depois da importação é detectado aqui.
        $result = $this->compiler->compile($version->source_yaml, $this->templates->forFlow($version->flow_definition_id)->variablesByKey());
        $result->compiledOrFail();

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
