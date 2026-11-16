<?php

namespace App\Domain\Flow\Expressions;

use App\Domain\Flow\Calculators\CalculatorRegistry;
use App\Domain\Flow\ParameterSnapshot;
use Illuminate\Support\Carbon;
use stdClass;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\Node\ConstantNode;
use Symfony\Component\ExpressionLanguage\Node\FunctionNode;
use Symfony\Component\ExpressionLanguage\Node\GetAttrNode;
use Symfony\Component\ExpressionLanguage\Node\NameNode;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Throwable;

/**
 * Condições do fluxo em Symfony ExpressionLanguage RESTRITA (D-09):
 * - só as variáveis de VARIABLES e as funções de FUNCTIONS;
 * - os valores são objetos simples (stdClass) e listas: não há método para chamar;
 * - chamada de método é recusada na compilação;
 * - erro de avaliação nunca vira "verdadeiro": quem chama trata como falso e registra.
 */
final class ExpressionEvaluator
{
    public const VARIABLES = ['interpretacao', 'dados', 'estado', 'midia', 'eventos'];

    public const FUNCTIONS = ['param', 'calc', 'len', 'contains', 'days_between', 'now'];

    public const ESTADO_FIELDS = ['etapa', 'tentativas', 'tempo_inativo', 'status', 'primeiro_turno', 'aguardando_resposta'];

    private FlowExpressionLanguage $language;

    public function __construct(private readonly CalculatorRegistry $calculators)
    {
        $this->language = new FlowExpressionLanguage;
        $this->registerFunctions();
    }

    /**
     * @param  array<string, mixed>  $variables  arrays associativos (convertidos em objetos aqui)
     *
     * @throws ExpressionError
     */
    public function evaluate(string $expression, array $variables, ParameterSnapshot $params, ?Carbon $now = null): mixed
    {
        $values = [];
        foreach (self::VARIABLES as $name) {
            $values[$name] = $name === 'eventos'
                ? array_values((array) ($variables[$name] ?? []))
                : self::toObject((array) ($variables[$name] ?? []));
        }
        $values['__params'] = $params;
        $values['__now'] = $now ?? now();

        try {
            return $this->language->evaluate($expression, $values);
        } catch (Throwable $e) {
            throw new ExpressionError("Falha ao avaliar `$expression`: ".$e->getMessage(), previous: $e);
        }
    }

    /**
     * Análise estática para a compilação do fluxo.
     */
    public function analyze(string $expression): ExpressionInfo
    {
        $info = new ExpressionInfo;

        try {
            $ast = $this->language->parse($expression, self::VARIABLES)->getNodes();
        } catch (SyntaxError $e) {
            $info->errors[] = $e->getMessage();

            return $info;
        }

        $this->walk($ast, $info);

        return $info;
    }

    private function walk(Node $node, ExpressionInfo $info): void
    {
        if ($node instanceof GetAttrNode) {
            if ($node->attributes['type'] === GetAttrNode::METHOD_CALL) {
                $info->errors[] = 'Chamada de método não é permitida.';
            }
            $target = $node->nodes['node'];
            $attribute = $node->nodes['attribute'];
            if ($target instanceof NameNode && $attribute instanceof ConstantNode && is_string($attribute->attributes['value'])) {
                match ($target->attributes['name']) {
                    'dados' => $info->dadosFields[] = $attribute->attributes['value'],
                    'estado' => $info->estadoFields[] = $attribute->attributes['value'],
                    default => null,
                };
            }
        }

        if ($node instanceof FunctionNode && in_array($node->attributes['name'], ['param', 'calc'], true)) {
            $first = $node->nodes['arguments']->nodes[0] ?? null;
            if (! $first instanceof ConstantNode || ! is_string($first->attributes['value'])) {
                $info->errors[] = $node->attributes['name'].'() exige o nome como texto literal.';
            } elseif ($node->attributes['name'] === 'param') {
                $info->params[] = $first->attributes['value'];
            } else {
                $info->calculators[] = $first->attributes['value'];
            }
        }

        foreach ($node->nodes as $child) {
            if ($child instanceof Node) {
                $this->walk($child, $info);
            }
        }
    }

    private function registerFunctions(): void
    {
        $noCompile = static fn (): string => throw new ExpressionError('Expressões do fluxo não são compiladas para PHP.');

        $this->language->addFunction(new ExpressionFunction('param', $noCompile,
            static fn (array $v, string $key): mixed => $v['__params']->get($key)));

        $this->language->addFunction(new ExpressionFunction('calc', $noCompile,
            fn (array $v, string $name, mixed ...$args): mixed => $this->calculators->calculate($name, array_values($args))));

        $this->language->addFunction(new ExpressionFunction('len', $noCompile,
            static fn (array $v, mixed $value): int => match (true) {
                is_string($value) => mb_strlen($value),
                is_array($value) => count($value),
                $value instanceof stdClass => count(get_object_vars($value)),
                default => 0,
            }));

        $this->language->addFunction(new ExpressionFunction('contains', $noCompile,
            static fn (array $v, mixed $haystack, mixed $needle): bool => match (true) {
                is_string($haystack) && is_string($needle) => str_contains(mb_strtolower($haystack), mb_strtolower($needle)),
                is_array($haystack) => in_array($needle, $haystack, true),
                default => false,
            }));

        $this->language->addFunction(new ExpressionFunction('days_between', $noCompile,
            static fn (array $v, mixed $from, mixed $to): int => (int) Carbon::parse((string) $from)->startOfDay()
                ->diffInDays(Carbon::parse((string) $to)->startOfDay(), false)));

        $this->language->addFunction(new ExpressionFunction('now', $noCompile,
            static fn (array $v): string => $v['__now']->toIso8601String()));
    }

    /** @param array<array-key, mixed> $data */
    private static function toObject(array $data): stdClass
    {
        $object = new stdClass;
        foreach ($data as $key => $value) {
            $object->{$key} = self::convert($value);
        }

        return $object;
    }

    private static function convert(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if ($value === [] || array_is_list($value)) {
            return array_map(self::convert(...), $value);
        }

        return self::toObject($value);
    }
}
