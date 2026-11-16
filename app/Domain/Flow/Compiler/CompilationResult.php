<?php

namespace App\Domain\Flow\Compiler;

use App\Domain\Flow\Exceptions\FlowCompilationFailed;

final class CompilationResult
{
    /**
     * @param  array<string, mixed>|null  $compiled
     * @param  array<string, array{mode: string, body: string, variables: list<string>, required_snippets: list<string>}>  $templates  templates declarados no YAML
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly ?array $compiled,
        public readonly array $templates,
        public readonly array $errors,
        public readonly array $warnings,
        public readonly string $checksum,
    ) {}

    public function ok(): bool
    {
        return $this->errors === [];
    }

    /** @return array<string, mixed> */
    public function compiledOrFail(): array
    {
        if (! $this->ok() || $this->compiled === null) {
            throw new FlowCompilationFailed($this->errors);
        }

        return $this->compiled;
    }
}
