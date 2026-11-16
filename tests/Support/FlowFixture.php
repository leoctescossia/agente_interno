<?php

namespace Tests\Support;

use App\Domain\Flow\CompiledFlow;
use App\Domain\Flow\Compiler\FlowCompiler;
use App\Domain\Flow\Engine\FlowEngine;
use App\Domain\Flow\Engine\TurnDecision;
use App\Domain\Flow\Engine\TurnInput;
use App\Domain\Flow\Interpretation\Interpretation;
use App\Domain\Flow\ParameterSnapshot;
use App\Domain\Memory\ConversationState;
use App\Domain\Memory\FieldValue;
use App\Domain\Memory\Fonte;
use Illuminate\Support\Carbon;

/** Utilidades de teste do motor com o fluxo fixture neutro. SÓ PARA TESTES. */
final class FlowFixture
{
    public static function yaml(string $name = 'fixture_neutro'): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/flows/$name.yaml"));
    }

    public static function flow(?string $yaml = null): CompiledFlow
    {
        $result = app(FlowCompiler::class)->compile($yaml ?? self::yaml());

        return new CompiledFlow($result->compiledOrFail());
    }

    /** @param array<string, mixed> $overrides */
    public static function params(CompiledFlow $flow, array $overrides = []): ParameterSnapshot
    {
        $values = config('ane.flow.core_parameters');
        foreach ($flow->parameters() as $key => $definition) {
            $values[$key] = $definition['padrao'];
        }

        return new ParameterSnapshot([...$values, ...$overrides]);
    }

    /** @param array<string, mixed> $extra */
    public static function interp(string $classe, float $confianca = 0.95, array $extra = []): Interpretation
    {
        return Interpretation::fromArray(['classe_resposta' => $classe, 'confianca' => $confianca, ...$extra]);
    }

    /** @return array{campo: string, valor: mixed, confirmado: bool} */
    public static function field(string $campo, mixed $valor, bool $confirmado = true): array
    {
        return ['campo' => $campo, 'valor' => $valor, 'confirmado' => $confirmado];
    }

    /**
     * @param  array<string, mixed>  $dados  campo => valor (fonte confirmado) ou FieldValue
     * @param  array<string, mixed>  $core
     */
    public static function state(?string $etapa, array $dados = [], array $core = []): ConversationState
    {
        $fields = [];
        foreach ($dados as $campo => $value) {
            $fields[$campo] = ($value instanceof FieldValue ? $value : new FieldValue($value, Fonte::Confirmado, 0.95))->toArray();
        }

        return new ConversationState([...($etapa !== null ? ['etapa' => $etapa, 'aguardando_resposta' => true] : []), ...$core], $fields, 3);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<array<string, mixed>>  $media
     */
    public static function decide(ConversationState $state, Interpretation $interpretation, array $params = [], ?int $idle = null, ?CompiledFlow $flow = null): TurnDecision
    {
        $flow ??= self::flow();

        return app(FlowEngine::class)->decide(
            $flow,
            $state,
            new TurnInput($interpretation, Carbon::parse('2026-11-16 13:00:00'), [7 => 'msg-7'], [], $idle),
            self::params($flow, $params),
        );
    }

    /** @return list<string> tipo:template de cada item do plano */
    public static function plan(TurnDecision $decision): array
    {
        return array_map(fn ($i) => $i->type.($i->template !== null ? ':'.$i->template : ''), $decision->plan);
    }

    /** @return list<string> */
    public static function traced(TurnDecision $decision): array
    {
        return array_column($decision->trace, 'o_que');
    }
}
