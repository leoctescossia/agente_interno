<?php

namespace App\Domain\Memory;

/**
 * Cópia de trabalho do estado durante um turno. Registra cada alteração (e cada recusa)
 * para a auditoria; nada é persistido até o commit do turno.
 */
final class StateWorkspace
{
    /** @var array<string, mixed> */
    private array $core;

    /** @var array<string, array<string, mixed>> */
    private array $dados;

    /** @var list<StateMutation> */
    private array $mutations = [];

    public function __construct(private readonly ConversationState $original)
    {
        $this->core = $original->core;
        $this->dados = $original->dados;
    }

    public function original(): ConversationState
    {
        return $this->original;
    }

    public function core(string $key, mixed $default = null): mixed
    {
        return data_get($this->core, $key, $default);
    }

    public function setCore(string $key, mixed $value, string $origin, string $reason): void
    {
        $before = data_get($this->core, $key);
        if ($before === $value) {
            return;
        }
        data_set($this->core, $key, $value);
        $this->mutations[] = new StateMutation('core.'.$key, $before, $value, true, $origin, $reason);
    }

    public function field(string $campo): ?FieldValue
    {
        return isset($this->dados[$campo]) ? FieldValue::fromArray($this->dados[$campo]) : null;
    }

    public function setField(string $campo, FieldValue $value, string $origin, string $reason): void
    {
        $before = $this->dados[$campo] ?? null;
        $after = $value->toArray();
        if ($before === $after) {
            return;
        }
        $this->dados[$campo] = $after;
        $this->mutations[] = new StateMutation('dados.'.$campo, $before, $after, true, $origin, $reason);
    }

    public function removeField(string $campo, string $origin, string $reason): void
    {
        if (! array_key_exists($campo, $this->dados)) {
            return;
        }
        $before = $this->dados[$campo];
        unset($this->dados[$campo]);
        $this->mutations[] = new StateMutation('dados.'.$campo, $before, null, true, $origin, $reason);
    }

    public function reject(string $campo, FieldValue $attempted, string $origin, string $reason): void
    {
        $this->mutations[] = new StateMutation('dados.'.$campo, $this->dados[$campo] ?? null, $attempted->toArray(), false, $origin, $reason);
    }

    public function state(): ConversationState
    {
        return new ConversationState($this->core, $this->dados, $this->original->version, $this->original->flowVersionId);
    }

    /** @return list<StateMutation> */
    public function mutations(): array
    {
        return $this->mutations;
    }
}
