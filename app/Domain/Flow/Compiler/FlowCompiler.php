<?php

namespace App\Domain\Flow\Compiler;

use App\Domain\Flow\Calculators\CalculatorRegistry;
use App\Domain\Flow\Expressions\ExpressionEvaluator;
use App\Domain\Flow\Templates\TemplateRenderer;
use App\Domain\Media\MediaProblem;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Compila o YAML do fluxo: schema (estrutura) → checagens semânticas → forma normalizada.
 *
 * Um fluxo que não compila não pode ser publicado. A compilação garante, entre outras coisas:
 * referências entre etapas, templates e variáveis existentes; expressões só com nomes da lista
 * branca; parâmetros e calculadoras declarados; nenhum laço de etapas que não esperam resposta.
 */
final class FlowCompiler
{
    private const SCHEMA_ID = 'https://ane.local/schemas/flow.v1.json';

    private const ACTIONS_ON_STEP = ['set', 'status', 'handoff', 'calcular', 'emitir_evento'];

    private const ACTIONS_ON_TRIGGER = ['set', 'status', 'handoff', 'calcular', 'emitir_evento', 'ir_para', 'mensagem'];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, list<string>> template => variáveis usadas no texto */
    private array $templateVariables = [];

    /** @var array<string, mixed> */
    private array $flow = [];

    public function __construct(
        private readonly ExpressionEvaluator $expressions,
        private readonly CalculatorRegistry $calculators,
    ) {}

    /**
     * @param  array<string, list<string>>  $existingTemplates  templates já cadastrados no banco: chave => variáveis
     * @param  bool  $databaseTemplatesWin  true = conferir as variáveis dos templates do banco (o que o turno usa de fato)
     *                                      mesmo quando o YAML declara a mesma chave; usado na publicação e na edição pelo painel
     */
    public function compile(string $yaml, array $existingTemplates = [], bool $databaseTemplatesWin = false): CompilationResult
    {
        $this->errors = [];
        $this->warnings = [];
        $checksum = hash('sha256', $yaml);

        try {
            $parsed = Yaml::parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $e) {
            return new CompilationResult(null, [], ['YAML inválido: '.$e->getMessage()], [], $checksum);
        }

        if (! is_object($parsed)) {
            return new CompilationResult(null, [], ['O arquivo deve conter um objeto YAML.'], [], $checksum);
        }

        $this->validateSchema($parsed);
        if ($this->errors !== []) {
            return new CompilationResult(null, [], $this->errors, [], $checksum);
        }

        /** @var array<string, mixed> $flow */
        $flow = json_decode((string) json_encode($parsed), true);
        $this->flow = $flow;

        $templates = $this->collectTemplates($existingTemplates);
        if ($databaseTemplatesWin) {
            $this->templateVariables = [...$this->templateVariables, ...$existingTemplates];
        }
        $compiled = $this->normalize();
        $this->checkSteps($compiled);
        $this->checkTriggers($compiled);
        $this->checkRequiredTemplates();
        $this->checkChains($compiled);
        $this->checkMedia($compiled);

        return new CompilationResult($this->errors === [] ? $compiled : null, $templates, $this->errors, $this->warnings, $checksum);
    }

    private function validateSchema(object $parsed): void
    {
        $validator = new Validator;
        $validator->setMaxErrors(50);
        $validator->resolver()?->registerFile(self::SCHEMA_ID, resource_path('schemas/flow.v1.json'));

        $result = $validator->validate($parsed, self::SCHEMA_ID);
        if ($result->isValid()) {
            return;
        }

        $error = $result->error();
        if ($error === null) {
            return;
        }
        foreach ((new ErrorFormatter)->format($error, true) as $path => $messages) {
            foreach ((array) $messages as $message) {
                $this->errors[] = ($path === '/' ? '' : $path.': ').$message;
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $existing
     * @return array<string, array{mode: string, body: string, variables: list<string>, required_snippets: list<string>}>
     */
    private function collectTemplates(array $existing): array
    {
        $this->templateVariables = $existing;
        $templates = [];

        foreach ($this->flow['templates'] ?? [] as $key => $definition) {
            $definition = is_string($definition) ? ['texto' => $definition] : $definition;
            $analysis = TemplateRenderer::analyze($definition['texto']);
            foreach ($analysis['errors'] as $error) {
                $this->errors[] = "templates.$key: $error";
            }
            $required = $definition['obrigatorios'] ?? [];
            foreach ($required as $snippet) {
                if (! str_contains($definition['texto'], $snippet)) {
                    $this->errors[] = "templates.$key: trecho obrigatório `$snippet` não aparece no texto";
                }
            }

            $templates[$key] = [
                'mode' => $definition['modo'] ?? 'exato',
                'body' => $definition['texto'],
                'variables' => $analysis['variables'],
                'required_snippets' => $required,
            ];
            $this->templateVariables[$key] = $analysis['variables'];
        }

        return $templates;
    }

    /** @return array<string, mixed> */
    private function normalize(): array
    {
        $fields = [];
        foreach ($this->flow['dados_schema']['properties'] ?? [] as $name => $definition) {
            $fields[$name] = $definition;
        }

        $steps = [];
        $order = [];
        foreach ($this->flow['etapas'] as $i => $step) {
            $id = $step['id'];
            if (isset($steps[$id])) {
                $this->errors[] = "etapas[$i]: id duplicado `$id`";

                continue;
            }
            $order[] = $id;
            $steps[$id] = [
                'id' => $id,
                'titulo' => $step['titulo'] ?? $id,
                'condicao_entrada' => $step['condicao_entrada'] ?? null,
                'mensagem' => $step['mensagem'] ?? null,
                'espera_resposta' => $step['espera_resposta'] ?? true,
                'respostas_esperadas' => $step['respostas_esperadas'] ?? [],
                'campos_esperados' => $step['campos_esperados'] ?? [],
                'transicoes' => $step['transicoes'] ?? [],
                'bloqueios' => $step['bloqueios'] ?? [],
                'ao_entrar' => $step['ao_entrar'] ?? [],
                'ao_concluir' => $step['ao_concluir'] ?? [],
                'permite_solicitar_midia' => $step['permite_solicitar_midia'] ?? [],
                'aceita_midia_fora_de_etapa' => $step['aceita_midia_fora_de_etapa'] ?? true,
                'max_tentativas' => $step['max_tentativas'] ?? null,
                'ao_estourar_tentativas' => $step['ao_estourar_tentativas'] ?? null,
                'etapa_retorno' => $step['etapa_retorno'] ?? null,
                'pular_se_satisfeita' => $step['pular_se_satisfeita'] ?? true,
            ];
        }

        return [
            'schema_version' => 1,
            'fluxo' => $this->flow['fluxo'],
            'etapa_inicial' => $this->flow['etapa_inicial'],
            'campos' => $fields,
            'documentos' => $this->flow['documentos'] ?? [],
            'parametros' => $this->flow['parametros'] ?? [],
            'usar_gatilhos_padrao' => $this->flow['usar_gatilhos_padrao'] ?? true,
            'gatilhos_globais' => $this->flow['gatilhos_globais'] ?? [],
            'problemas_midia' => $this->flow['problemas_midia'] ?? [],
            'etapas' => $steps,
            'ordem_etapas' => $order,
        ];
    }

    /** @param array<string, mixed> $compiled */
    private function checkSteps(array $compiled): void
    {
        $steps = $compiled['etapas'];

        if (! isset($steps[$compiled['etapa_inicial']])) {
            $this->errors[] = "etapa_inicial `{$compiled['etapa_inicial']}` não existe";
        }

        foreach ($steps as $id => $step) {
            $at = "etapas.$id";
            $this->checkExpression($step['condicao_entrada'], "$at.condicao_entrada");
            $this->checkMessage($step['mensagem'], "$at.mensagem");

            if ($step['espera_resposta'] && $step['mensagem'] === null) {
                $this->warnings[] = "$at: espera resposta mas não tem mensagem";
            }
            if ($step['etapa_retorno'] !== null && ! isset($steps[$step['etapa_retorno']])) {
                $this->errors[] = "$at.etapa_retorno: etapa `{$step['etapa_retorno']}` não existe";
            }
            foreach ($step['campos_esperados'] as $campo) {
                if (! isset($compiled['campos'][$campo])) {
                    $this->errors[] = "$at.campos_esperados: campo `$campo` não declarado em dados_schema";
                }
            }
            foreach ($step['transicoes'] as $i => $transition) {
                if (! isset($steps[$transition['para']])) {
                    $this->errors[] = "$at.transicoes[$i].para: etapa `{$transition['para']}` não existe";
                }
                $this->checkExpression($transition['quando'] ?? null, "$at.transicoes[$i].quando");
                $this->checkMessage($transition['mensagem'] ?? null, "$at.transicoes[$i].mensagem");
            }
            foreach ($step['bloqueios'] as $i => $block) {
                $this->checkExpression($block['quando'], "$at.bloqueios[$i].quando");
                $this->checkMessage(['template' => $block['template'], 'variaveis' => $block['variaveis'] ?? []], "$at.bloqueios[$i]");
            }
            foreach (['ao_entrar', 'ao_concluir'] as $hook) {
                foreach ($step[$hook] as $i => $action) {
                    $this->checkAction($action, "$at.$hook[$i]", self::ACTIONS_ON_STEP, $compiled);
                }
            }
            if ($step['ao_estourar_tentativas'] !== null) {
                $this->checkAction($step['ao_estourar_tentativas'], "$at.ao_estourar_tentativas", self::ACTIONS_ON_TRIGGER, $compiled);
                if ($step['max_tentativas'] === null) {
                    $this->warnings[] = "$at: ao_estourar_tentativas sem max_tentativas nunca dispara";
                }
            }
        }

        $reachable = $this->reachable($compiled);
        foreach (array_diff(array_keys($steps), $reachable) as $orphan) {
            $this->warnings[] = "etapas.$orphan: inalcançável a partir da etapa inicial";
        }
    }

    /** @param array<string, mixed> $compiled */
    private function checkTriggers(array $compiled): void
    {
        foreach ($compiled['gatilhos_globais'] as $i => $trigger) {
            $this->checkExpression($trigger['quando'], "gatilhos_globais[$i].quando");
            $this->checkAction($trigger['acao'], "gatilhos_globais[$i].acao", self::ACTIONS_ON_TRIGGER, $compiled);
        }
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  list<string>  $allowed
     * @param  array<string, mixed>  $compiled
     */
    private function checkAction(array $action, string $at, array $allowed, array $compiled): void
    {
        $type = $action['tipo'];
        if (! in_array($type, $allowed, true)) {
            $this->errors[] = "$at: ação `$type` não é permitida aqui";

            return;
        }

        $need = fn (string $key) => isset($action[$key]) || ($this->errors[] = "$at: ação `$type` exige `$key`");

        switch ($type) {
            case 'set':
                $need('campo');
                if (isset($action['campo']) && ! isset($compiled['campos'][$action['campo']])) {
                    $this->errors[] = "$at.campo: campo `{$action['campo']}` não declarado em dados_schema";
                }
                if (array_key_exists('valor', $action) === isset($action['valor_expr'])) {
                    $this->errors[] = "$at: informe `valor` OU `valor_expr`";
                }
                $this->checkExpression($action['valor_expr'] ?? null, "$at.valor_expr");
                break;
            case 'status':
                if (! in_array($action['valor'] ?? null, config('ane.flow.settable_statuses'), true)) {
                    $this->errors[] = "$at.valor: status deve ser um de ".implode(', ', config('ane.flow.settable_statuses'));
                }
                break;
            case 'handoff':
                $need('motivo');
                if (isset($action['template'])) {
                    $this->checkMessage(['template' => $action['template'], 'variaveis' => $action['variaveis'] ?? []], $at);
                }
                break;
            case 'calcular':
                $need('calculadora');
                $need('campo');
                if (isset($action['calculadora']) && ! $this->calculators->has($action['calculadora'])) {
                    $this->errors[] = "$at.calculadora: `{$action['calculadora']}` não está registrada";
                }
                if (isset($action['campo']) && ! isset($compiled['campos'][$action['campo']])) {
                    $this->errors[] = "$at.campo: campo `{$action['campo']}` não declarado em dados_schema";
                }
                foreach ($action['argumentos'] ?? [] as $j => $argument) {
                    $this->checkExpression($argument, "$at.argumentos[$j]");
                }
                break;
            case 'emitir_evento':
                $need('nome');
                break;
            case 'ir_para':
                $need('etapa');
                if (isset($action['etapa']) && ! isset($compiled['etapas'][$action['etapa']])) {
                    $this->errors[] = "$at.etapa: etapa `{$action['etapa']}` não existe";
                }
                break;
            case 'mensagem':
                $need('template');
                if (isset($action['template'])) {
                    $this->checkMessage(['template' => $action['template'], 'variaveis' => $action['variaveis'] ?? []], $at);
                }
                break;
        }
    }

    /** @param array<string, mixed>|null $message */
    private function checkMessage(?array $message, string $at): void
    {
        if ($message === null) {
            return;
        }

        $key = $message['template'];
        $provided = array_keys($message['variaveis'] ?? []);
        foreach ($message['variaveis'] ?? [] as $name => $expression) {
            $this->checkExpression($expression, "$at.variaveis.$name");
        }

        if (! array_key_exists($key, $this->templateVariables)) {
            $this->errors[] = "$at.template: template `$key` não existe (declare em `templates` ou cadastre no painel)";

            return;
        }

        foreach (array_diff($this->templateVariables[$key], $provided) as $missing) {
            $this->errors[] = "$at.variaveis: o template `$key` usa `{{ $missing }}`, que não foi fornecida";
        }
    }

    /** @param array<string, mixed> $compiled */
    private function checkMedia(array $compiled): void
    {
        $documents = (array) $compiled['documentos'];
        foreach (array_keys($documents) as $key) {
            if (! in_array($key, ['identidade', 'fatura_energia', 'conferencia_nome'], true)) {
                $this->errors[] = "documentos.$key: desconhecido (use identidade, fatura_energia ou conferencia_nome)";
            }
        }
        foreach (['identidade', 'fatura_energia'] as $type) {
            foreach ((array) ($documents[$type]['campos_dados'] ?? []) as $source => $target) {
                if (! isset($compiled['campos'][$target])) {
                    $this->errors[] = "documentos.$type.campos_dados.$source: campo `$target` não declarado em dados_schema";
                }
            }
        }
        foreach ((array) ($documents['identidade']['lados_obrigatorios'] ?? []) as $side) {
            if (! in_array($side, ['frente', 'verso'], true)) {
                $this->errors[] = "documentos.identidade.lados_obrigatorios: `$side` inválido";
            }
        }
        $client = $documents['conferencia_nome']['campo_cliente'] ?? null;
        if ($client !== null && ! isset($compiled['campos'][$client])) {
            $this->errors[] = "documentos.conferencia_nome.campo_cliente: campo `$client` não declarado em dados_schema";
        }

        $known = array_merge(array_values((new \ReflectionClass(MediaProblem::class))->getConstants()), ['padrao']);
        foreach ((array) $compiled['problemas_midia'] as $problem => $rule) {
            $at = "problemas_midia.$problem";
            if (! in_array($problem, $known, true) || ! is_array($rule)) {
                $this->errors[] = "$at: problema desconhecido";

                continue;
            }
            if (! isset($rule['template'])) {
                $this->errors[] = "$at: exige `template`";

                continue;
            }
            $this->checkMessage(['template' => $rule['template'], 'variaveis' => ['problema' => "''"]], $at);
        }
    }

    private function checkRequiredTemplates(): void
    {
        /** @var array<string, list<string>> $core */
        $core = config('ane.flow.core_templates');

        foreach (config('ane.flow.required_templates') as $key) {
            if (! array_key_exists($key, $this->templateVariables)) {
                $this->errors[] = "templates: o núcleo exige o template `$key`";
            }
        }
        foreach ($core as $key => $provided) {
            if (array_key_exists($key, $this->templateVariables)) {
                foreach (array_diff($this->templateVariables[$key], $provided) as $missing) {
                    $this->errors[] = "templates.$key: o núcleo só fornece ".($provided === [] ? 'nenhuma variável' : implode(', ', $provided))."; `{{ $missing }}` não existe";
                }
            }
        }
    }

    private function checkExpression(?string $expression, string $at): void
    {
        if ($expression === null) {
            return;
        }

        $info = $this->expressions->analyze($expression);
        foreach ($info->errors as $error) {
            $this->errors[] = "$at: $error";
        }

        $declared = array_merge(array_keys(config('ane.flow.core_parameters')), array_keys($this->flow['parametros'] ?? []));
        foreach ($info->params as $param) {
            if (! in_array($param, $declared, true)) {
                $this->errors[] = "$at: parâmetro `$param` não declarado em `parametros`";
            }
        }
        foreach ($info->calculators as $calculator) {
            if (! $this->calculators->has($calculator)) {
                $this->errors[] = "$at: calculadora `$calculator` não está registrada";
            }
        }
        foreach ($info->dadosFields as $field) {
            if (! isset($this->flow['dados_schema']['properties'][$field])) {
                $this->errors[] = "$at: campo `dados.$field` não declarado em dados_schema";
            }
        }
        foreach ($info->estadoFields as $field) {
            if (! in_array($field, ExpressionEvaluator::ESTADO_FIELDS, true)) {
                $this->errors[] = "$at: `estado.$field` não existe (disponíveis: ".implode(', ', ExpressionEvaluator::ESTADO_FIELDS).')';
            }
        }
    }

    /**
     * Etapas que não esperam resposta encadeiam automaticamente: um ciclo entre elas travaria o turno.
     *
     * @param  array<string, mixed>  $compiled
     */
    private function checkChains(array $compiled): void
    {
        $graph = [];
        foreach ($compiled['etapas'] as $id => $step) {
            if (! $step['espera_resposta']) {
                $graph[$id] = array_values(array_filter(
                    array_column($step['transicoes'], 'para'),
                    fn ($to) => isset($compiled['etapas'][$to]) && ! $compiled['etapas'][$to]['espera_resposta'],
                ));
            }
        }

        $state = [];
        $visit = function (string $node, array $path) use (&$visit, &$state, $graph): void {
            $state[$node] = 1;
            foreach ($graph[$node] ?? [] as $next) {
                if (($state[$next] ?? 0) === 1) {
                    $this->errors[] = 'etapas: ciclo entre etapas que não esperam resposta: '.implode(' → ', [...$path, $node, $next]);
                } elseif (! isset($state[$next])) {
                    $visit($next, [...$path, $node]);
                }
            }
            $state[$node] = 2;
        };
        foreach (array_keys($graph) as $node) {
            if (! isset($state[$node])) {
                $visit($node, []);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $compiled
     * @return list<string>
     */
    private function reachable(array $compiled): array
    {
        $seen = [];
        $queue = [$compiled['etapa_inicial']];
        $jumps = array_merge(
            array_column(array_column($compiled['gatilhos_globais'], 'acao'), 'etapa'),
            array_filter(array_map(fn ($s) => $s['ao_estourar_tentativas']['etapa'] ?? null, $compiled['etapas'])),
        );
        array_push($queue, ...$jumps);

        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($seen[$id]) || ! isset($compiled['etapas'][$id])) {
                continue;
            }
            $seen[$id] = true;
            $step = $compiled['etapas'][$id];
            foreach ($step['transicoes'] as $transition) {
                $queue[] = $transition['para'];
            }
            if ($step['etapa_retorno'] !== null) {
                $queue[] = $step['etapa_retorno'];
            }
        }

        return array_keys($seen);
    }
}
