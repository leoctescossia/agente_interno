<?php

namespace App\Console\Commands;

use App\Domain\Flow\Compiler\FlowCompiler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:flow:validate {file : caminho do YAML}')]
#[Description('Valida um arquivo de fluxo sem gravar nada (templates precisam estar no próprio arquivo)')]
final class FlowValidate extends Command
{
    public function handle(FlowCompiler $compiler): int
    {
        $file = (string) $this->argument('file');
        if (! is_file($file)) {
            $this->error("Arquivo não encontrado: $file");

            return self::FAILURE;
        }

        $result = $compiler->compile((string) file_get_contents($file));
        foreach ($result->warnings as $warning) {
            $this->warn('aviso: '.$warning);
        }
        if (! $result->ok()) {
            foreach ($result->errors as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $this->info('Fluxo válido: '.count($result->compiled['etapas'] ?? []).' etapas, '.count($result->templates).' templates.');

        return self::SUCCESS;
    }
}
