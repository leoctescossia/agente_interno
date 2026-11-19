<?php

namespace App\Domain\Flow;

use App\Domain\Flow\Compiler\CompilationResult;
use App\Domain\Flow\Compiler\FlowCompiler;
use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Flow\Templates\TemplateRepository;
use Illuminate\Support\Facades\DB;

/**
 * Importa um arquivo de fluxo como nova versão (rascunho). Os templates declarados no arquivo
 * viram novas versões em message_templates. Importar o mesmo arquivo duas vezes não cria versão nova.
 */
final class FlowImporter
{
    public function __construct(
        private readonly FlowCompiler $compiler,
        private readonly TemplateRepository $templates,
    ) {}

    /** Compila o arquivo como a importação faria (com os templates já cadastrados), sem gravar nada. */
    public function validate(string $yaml): CompilationResult
    {
        $name = $this->peekName($yaml);
        $definition = $name !== null ? FlowDefinition::query()->where('name', $name)->first() : null;

        return $this->compiler->compile($yaml, $this->templates->forFlow($definition?->id)->variablesByKey());
    }

    /** @throws FlowCompilationFailed */
    public function import(string $yaml, ?string $actor = null): FlowVersion
    {
        $result = $this->validate($yaml);
        $compiled = $result->compiledOrFail();

        return DB::transaction(function () use ($compiled, $result, $yaml, $actor): FlowVersion {
            $definition = FlowDefinition::query()->firstOrCreate(['name' => $compiled['fluxo']]);
            $definition = FlowDefinition::query()->whereKey($definition->id)->lockForUpdate()->firstOrFail();

            $latest = FlowVersion::query()->where('flow_definition_id', $definition->id)->orderByDesc('number')->first();
            if ($latest !== null && $latest->checksum === $result->checksum) {
                return $latest;
            }

            foreach ($result->templates as $key => $template) {
                $this->templates->upsert($definition->id, $key, $template, $actor);
            }

            return FlowVersion::create([
                'flow_definition_id' => $definition->id,
                'number' => ($latest->number ?? 0) + 1,
                'schema_version' => $compiled['schema_version'],
                'source_yaml' => $yaml,
                'compiled' => $compiled,
                'checksum' => $result->checksum,
                'status' => FlowVersion::STATUS_DRAFT,
            ]);
        });
    }

    private function peekName(string $yaml): ?string
    {
        return preg_match('/^fluxo:\s*([a-z][a-z0-9_]*)\s*$/m', $yaml, $m) === 1 ? $m[1] : null;
    }
}
