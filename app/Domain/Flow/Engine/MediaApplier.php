<?php

namespace App\Domain\Flow\Engine;

use App\Domain\Flow\CompiledFlow;
use App\Domain\Flow\ParameterSnapshot;
use App\Domain\Media\MediaProblem;
use App\Domain\Media\NameMatcher;
use App\Domain\Memory\FieldValidator;
use App\Domain\Memory\FieldValue;
use App\Domain\Memory\Fonte;
use App\Domain\Memory\StateMutator;
use App\Domain\Memory\StateWorkspace;

/**
 * Aplica, no turno, os resultados da análise de mídia (RESPOSTAS_E_ANALISES §B.14):
 * problemas contextuais (tipo inesperado, lado faltando, duplicado), registro de documentos
 * da conversa (frente/verso, fatura), campos com fonte `documento` (pela matriz de sobrescrita)
 * e conferência de nomes. Só emite eventos e atualiza o estado de trabalho: quem decide é o fluxo.
 */
final class MediaApplier
{
    private const DOCUMENT_TYPES = ['fatura_energia', 'documento_identidade'];

    public const DEFAULT_REGISTRY = [
        'identidade' => ['frente_recebida' => false, 'verso_recebido' => false, 'completo' => false, 'cpf_valido' => false, 'vencido' => false, 'subtipo' => null],
        'fatura_energia' => ['recebida' => false, 'valida' => false, 'motivos' => []],
        'conferencia_nome' => ['resultado' => null, 'pontuacao' => null],
    ];

    public function __construct(
        private readonly StateMutator $mutator,
        private readonly FieldValidator $validator,
        private readonly NameMatcher $names,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $mediaEvents
     * @param  array<string, mixed>|null  $step  etapa atual (antes das transições)
     * @return array{events: list<string>, problems: list<string>, last: array<string, mixed>|null, documents: bool}
     */
    public function apply(StateWorkspace $ws, CompiledFlow $flow, array $mediaEvents, ?array $step, ParameterSnapshot $params): array
    {
        $events = [];
        $problems = [];
        $last = null;
        $documents = false;
        $config = (array) ($flow->data['documentos'] ?? []);
        $expected = (array) ($step['permite_solicitar_midia'] ?? []);
        $acceptsOutOfStep = (bool) ($step['aceita_midia_fora_de_etapa'] ?? true);
        $flowRequests = $this->typesRequestedAnywhere($flow);

        foreach ($mediaEvents as $media) {
            $signals = (array) ($media['sinais'] ?? []);
            $unitProblems = (array) ($media['problemas'] ?? []);
            $type = $media['tipo'] ?? null;

            if ($signals['falha_analise'] ?? false) {
                $events[] = 'falha_analise_midia';

                continue;
            }
            if ($signals['duplicado'] ?? false) {
                $events[] = MediaProblem::DUPLICADO;
            }
            if ($signals['parte_de'] ?? null) {
                $problems = [...$problems, ...array_intersect($unitProblems, MediaProblem::BLOCKING)];

                continue; // página complementar de uma fatura: os campos estão na página principal
            }

            // Inesperado: a etapa espera outra coisa e o fluxo não pede este tipo em lugar nenhum.
            // Fora de etapa: o fluxo pede este tipo em outra etapa (guardado conforme aceita_midia_fora_de_etapa).
            $isDocument = in_array($type, self::DOCUMENT_TYPES, true);
            $requestedHere = in_array($type, $expected, true);
            $outOfStep = $isDocument && ! $requestedHere && in_array($type, $flowRequests, true);
            $unexpected = $type !== null && $type !== 'ilegivel' && ! $requestedHere && ! $outOfStep
                && ($expected !== [] || $isDocument);
            if ($unexpected) {
                array_unshift($unitProblems, MediaProblem::TIPO_INESPERADO);
                $events[] = MediaProblem::TIPO_INESPERADO;
            }

            $last = ['tipo' => $type, 'lado' => $media['lado'] ?? null, 'problemas' => array_values(array_unique($unitProblems))];
            $blocking = array_values(array_intersect($unitProblems, MediaProblem::BLOCKING));
            if ($unexpected || $blocking !== [] || ($media['status'] ?? '') === 'rejected') {
                $events[] = 'midia_problema';
                // tipo inesperado vem primeiro: não adianta pedir foto melhor do documento errado
                $problems = [...$problems, ...($unexpected ? [MediaProblem::TIPO_INESPERADO] : []), ...($blocking !== [] ? $blocking : ($unexpected ? [] : $unitProblems))];

                continue;
            }
            if (! $isDocument) {
                continue;
            }
            if ($outOfStep) {
                $events[] = 'midia_fora_de_etapa';
                if (! $acceptsOutOfStep) {
                    $events[] = 'midia_ignorada';

                    continue;
                }
            }

            $documents = true;
            $events[] = 'documento_recebido';
            $type === 'documento_identidade'
                ? $this->applyIdentity($ws, $media, (array) ($config['identidade'] ?? []), $flow, $events)
                : $this->applyInvoice($ws, $media, (array) ($config['fatura_energia'] ?? []), $flow, $events);
        }

        $identity = (array) $ws->core('documentos.identidade', []);
        $anySide = (bool) ($identity['frente_recebida'] ?? false) || (bool) ($identity['verso_recebido'] ?? false);
        if ($documents && $anySide && ! (bool) ($identity['completo'] ?? false)) {
            $events[] = MediaProblem::LADO_FALTANDO;
        }

        $clientField = $config['conferencia_nome']['campo_cliente'] ?? null;
        $clientChanged = is_string($clientField) && collect($ws->mutations())->contains(fn ($m) => $m->path === 'dados.'.$clientField && $m->accepted);
        if ($documents || $clientChanged) {
            $this->compareNames($ws, is_string($clientField) ? $clientField : null, $params, $events);
        }

        return ['events' => array_values(array_unique($events)), 'problems' => array_values(array_unique($problems)), 'last' => $last, 'documents' => $documents];
    }

    /**
     * @param  array<string, mixed>  $media
     * @param  array<string, mixed>  $config
     * @param  list<string>  $events
     */
    private function applyIdentity(StateWorkspace $ws, array $media, array $config, CompiledFlow $flow, array &$events): void
    {
        $registry = [...self::DEFAULT_REGISTRY['identidade'], ...(array) $ws->core('documentos.identidade', [])];
        $fields = (array) ($media['campos'] ?? []);
        $known = (array) ($registry['campos'] ?? []);

        // Frente e verso só se juntam se forem do MESMO documento (identificadores visíveis não conflitam).
        foreach (['cpf', 'numero_documento'] as $id) {
            $new = self::digits($fields[$id]['valor'] ?? null);
            $old = self::digits($known[$id]['valor'] ?? null);
            if ($new !== null && $old !== null && $new !== $old) {
                $events[] = 'documentos_diferentes';

                return;
            }
        }
        if ($registry['subtipo'] !== null && ($media['subtipo'] ?? null) !== null && $registry['subtipo'] !== $media['subtipo']) {
            $events[] = 'documentos_diferentes';

            return;
        }

        $side = $media['lado'] ?? 'desconhecido';
        if ($side === 'desconhecido') {
            $events[] = 'lado_desconhecido';
            $side = $registry['frente_recebida'] ? 'verso' : 'frente';
        }
        if ($side === 'frente' || $side === 'ambos') {
            $registry['frente_recebida'] = true;
            $registry['analises']['frente'] = $media['analysis_id'];
        }
        if ($side === 'verso' || $side === 'ambos') {
            $registry['verso_recebido'] = true;
            $registry['analises']['verso'] = $media['analysis_id'];
        }

        foreach ($fields as $name => $field) {
            if (($field['valor'] ?? null) !== null && ($field['confianca'] ?? 0) >= ($known[$name]['confianca'] ?? -1)) {
                $known[$name] = $field;
            }
        }
        $required = (array) ($config['lados_obrigatorios'] ?? ['frente', 'verso']);
        $registry['campos'] = $known;
        $registry['subtipo'] = $media['subtipo'] ?? $registry['subtipo'];
        $registry['completo'] = (! in_array('frente', $required, true) || $registry['frente_recebida'])
            && (! in_array('verso', $required, true) || $registry['verso_recebido']);
        $validations = (array) ($media['validacoes'] ?? []);
        if (isset($validations['cpf'])) {
            $registry['cpf_valido'] = (bool) $validations['cpf']['ok'];
        }
        if (isset($validations['validade'])) {
            $registry['vencido'] = ! $validations['validade']['ok'];
            if ($registry['vencido']) {
                $events[] = 'documento_vencido';
            }
        }

        $ws->setCore('documentos.identidade', $registry, 'documento', 'analise:'.$media['analysis_id']);
        $this->mapFields($ws, $fields, (array) ($config['campos_dados'] ?? []), $flow, $media, $events);
    }

    /**
     * @param  array<string, mixed>  $media
     * @param  array<string, mixed>  $config
     * @param  list<string>  $events
     */
    private function applyInvoice(StateWorkspace $ws, array $media, array $config, CompiledFlow $flow, array &$events): void
    {
        $validity = (array) ($media['fatura'] ?? ['valida' => false, 'motivos' => ['sem_validacao']]);
        $registry = [
            'recebida' => true,
            'valida' => (bool) ($validity['valida'] ?? false),
            'motivos' => (array) ($validity['motivos'] ?? []),
            'analise' => $media['analysis_id'],
            'campos' => (array) ($media['campos'] ?? []),
        ];
        $ws->setCore('documentos.fatura_energia', $registry, 'documento', 'analise:'.$media['analysis_id']);
        $events[] = $registry['valida'] ? 'fatura_valida' : 'fatura_invalida';

        $this->mapFields($ws, (array) ($media['campos'] ?? []), (array) ($config['campos_dados'] ?? []), $flow, $media, $events);
    }

    /**
     * Campos do documento → campos de dados declarados no fluxo, com fonte `documento`.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, string>  $mapping  campo extraído => campo de dados
     * @param  array<string, mixed>  $media
     * @param  list<string>  $events
     */
    private function mapFields(StateWorkspace $ws, array $fields, array $mapping, CompiledFlow $flow, array $media, array &$events): void
    {
        foreach ($mapping as $source => $target) {
            $field = $fields[$source] ?? null;
            if (! is_array($field) || ($field['valor'] ?? null) === null || ! $flow->hasField($target)) {
                continue;
            }
            $validation = $this->validator->validate($flow->fields()[$target], $field['valor']);
            if (! $validation['ok']) {
                $events[] = 'dado_invalido';

                continue;
            }
            $event = $this->mutator->propose($ws, $target, new FieldValue($validation['value'], Fonte::Documento, (float) ($field['confianca'] ?? 0), null, null), false, 'documento');
            if ($event !== null) {
                $events[] = $event;
            }
        }
    }

    /** @param list<string> $events */
    private function compareNames(StateWorkspace $ws, ?string $clientField, ParameterSnapshot $params, array &$events): void
    {
        $names = array_filter([
            'cliente' => $clientField !== null ? $ws->field($clientField)?->valor : null,
            'documento' => $ws->core('documentos.identidade.campos.nome.valor'),
            'fatura' => $ws->core('documentos.fatura_energia.campos.titular_nome.valor'),
        ], fn ($v) => is_string($v) && trim($v) !== '');
        if (count($names) < 2) {
            return;
        }

        $order = ['igual' => 0, 'provavelmente_igual' => 1, 'diferente' => 2];
        $pairs = [];
        $worst = ['resultado' => 'igual', 'pontuacao' => 1.0];
        $entries = [];
        foreach ($names as $who => $name) {
            $entries[] = [$who, (string) $name];
        }
        foreach ($entries as $i => [$whoA, $nameA]) {
            foreach (array_slice($entries, $i + 1) as [$whoB, $nameB]) {
                $result = $this->names->compare($nameA, $nameB, $params);
                $pairs[] = ['entre' => $whoA.'×'.$whoB, ...$result];
                if ($order[$result['resultado']] > $order[$worst['resultado']] || $result['pontuacao'] < $worst['pontuacao'] && $order[$result['resultado']] === $order[$worst['resultado']]) {
                    $worst = $result;
                }
            }
        }

        $ws->setCore('documentos.conferencia_nome', [...$worst, 'pares' => $pairs], 'documento', 'conferencia_nome');
        $events[] = 'conferencia_nome';
        $events[] = 'nome_'.$worst['resultado'];
    }

    /** @return list<string> */
    private function typesRequestedAnywhere(CompiledFlow $flow): array
    {
        $types = [];
        foreach ($flow->data['etapas'] as $step) {
            $types = [...$types, ...(array) ($step['permite_solicitar_midia'] ?? [])];
        }

        return array_values(array_unique($types));
    }

    private static function digits(mixed $value): ?string
    {
        $digits = is_scalar($value) ? (string) preg_replace('/\D/', '', (string) $value) : '';

        return $digits !== '' ? $digits : null;
    }
}
