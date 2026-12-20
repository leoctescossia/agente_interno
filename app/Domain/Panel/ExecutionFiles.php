<?php

namespace App\Domain\Panel;

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Media\Audio\VoiceMessage;
use App\Domain\Media\DocumentImpediments;
use App\Domain\Media\MediaProblem;
use App\Domain\Media\Models\MediaAnalysis;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Arquivos de uma execução com o que foi lido e conferido em cada um (D-155): dados extraídos, o que não
 * foi encontrado, validações, qualidade e impedimentos. Campo pessoal sai mascarado para quem não tem a
 * permissão de ver dados pessoais.
 */
final class ExecutionFiles
{
    private const TYPES = ['fatura_energia' => 'Fatura de energia', 'documento_identidade' => 'Documento de identidade'];

    /** Nomes dos campos que o fluxo não define. */
    private const FIELDS = [
        'titular_nome' => 'Titular', 'titular_documento' => 'CPF/CNPJ do titular', 'distribuidora' => 'Distribuidora', 'unidade_consumidora' => 'Unidade consumidora',
        'endereco' => 'Endereço', 'cep' => 'CEP', 'uf' => 'UF', 'classe' => 'Classe', 'grupo_subgrupo' => 'Grupo tarifário', 'mes_referencia' => 'Mês de referência',
        'vencimento' => 'Vencimento', 'valor_total' => 'Valor total', 'consumo_kwh' => 'Consumo (kWh)', 'historico_consumo' => 'Histórico de consumo',
        'itens_fatura' => 'Itens da fatura', 'energia_injetada_kwh' => 'Energia injetada (kWh)', 'creditos' => 'Créditos de energia', 'indicacao_debito' => 'Débitos anteriores',
        'baixa_renda' => 'Baixa renda / tarifa social', 'financiamento_parcela' => 'Parcelamento na fatura', 'nome' => 'Nome no documento', 'cpf' => 'CPF',
        'numero_documento' => 'Número do documento', 'validade' => 'Validade', 'tipo' => 'Tipo de documento', 'lado' => 'Lado do documento',
    ];

    private const QUALITY = ['cortado' => 'cortado', 'desfocado' => 'desfocado', 'reflexo' => 'com reflexo', 'escuro' => 'escuro', 'foto_de_tela' => 'foto de tela'];

    /** @return list<array<string, mixed>> */
    public static function of(Execution $execution, ?string $turnId, User $user): array
    {
        if ($turnId === null) {
            return [];
        }
        $analyses = MediaAnalysis::query()->where(fn ($q) => $q->where('applied_turn_id', $turnId)
            ->orWhereIn('attachment_id', MessageAttachment::query()->whereIn('message_id', Message::query()->where('turn_id', $turnId)->select('id'))->select('id')))
            ->orderBy('created_at')->orderBy('page')->get()->groupBy('attachment_id');
        $attachments = MessageAttachment::query()->where(fn ($q) => $q->whereIn('id', $analyses->keys())
            ->orWhereIn('message_id', Message::query()->where('turn_id', $turnId)->select('id')))->orderBy('created_at')->get();
        if ($attachments->isEmpty()) {
            return [];
        }

        $graph = $execution->workflowVersion?->toGraph();
        $definitions = collect($graph?->fields() ?? [])->keyBy('key')->all();
        $map = [];
        foreach ((array) ($execution->workflowVersion->graph['nodes'] ?? []) as $node) {
            if (($node['type'] ?? null) === 'midia' && is_array($node['data']['mapa'] ?? null)) {
                $map = $node['data']['mapa'];
                break;
            }
        }
        $step = ExecutionStep::query()->where('execution_id', $execution->id)->where('node_type', 'midia')->orderBy('seq')->first();
        $applied = $step !== null ? ($step->output['campos_aplicados'] ?? null) : null;
        $used = is_array($applied) ? array_values($applied) : null;

        $contents = Message::query()->whereIn('id', $attachments->where('kind', 'audio')->pluck('message_id'))->get()->keyBy('id');

        $out = [];
        foreach ($attachments as $attachment) {
            $heard = VoiceMessage::transcript($contents->get($attachment->message_id)?->content);
            $out[] = [
                'id' => $attachment->id,
                'name' => $attachment->filename ?? (match ($attachment->kind) {
                    'image' => 'Imagem', 'audio' => 'Áudio', default => 'Arquivo'
                }),
                'kind' => $attachment->kind,
                'transcript' => $heard !== null && ! $user->can_reveal_pii ? PiiMasker::text($heard) : $heard,
                'status' => $attachment->status,
                'problem' => $attachment->problem !== null ? self::problem($attachment->problem) : null,
                'url' => $attachment->storage_path !== null && $attachment->status !== 'purged' ? AttachmentPreviewController::signedUrl($attachment, $user) : null,
                // Uma página pode ter sido analisada de novo: vale a última análise dela.
                'pages' => ($analyses[$attachment->id] ?? collect())->keyBy('page')->sortKeys()
                    ->map(fn (MediaAnalysis $a) => self::page($a, $definitions, $map, $used, $user->can_reveal_pii))->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @param  array<string, mixed>  $map
     * @param  list<string>|null  $used
     * @return array<string, mixed>
     */
    private static function page(MediaAnalysis $a, array $definitions, array $map, ?array $used, bool $reveal): array
    {
        $fields = [];
        $missing = [];
        // Ordem de leitura: titular primeiro; campos de documentos personalizados vão no fim.
        $read = $a->fields ?? [];
        $read = [...array_intersect_key(array_replace(array_intersect_key(self::FIELDS, $read), $read), $read)];
        foreach ($read as $name => $field) {
            $target = is_string($map[$name] ?? null) ? $map[$name] : $name;
            $label = $definitions[$target]['label'] ?? self::label($name);
            $value = $field['valor'] ?? null;
            if ($value === null || $value === '') {
                $missing[] = $label;

                continue;
            }
            $pii = (bool) ($definitions[$target]['pii'] ?? true);
            $fields[] = [
                'key' => $name,
                'label' => $label,
                'value' => $pii && ! $reveal ? PiiMasker::value($value) : (is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE)),
                'masked' => $pii && ! $reveal,
                'confidence' => is_numeric($field['confianca'] ?? null) ? (float) $field['confianca'] : null,
                'used' => $used !== null && isset($definitions[$target]) ? in_array($target, $used, true) : null,
            ];
        }

        $seen = (array) ($a->quality['modelo'] ?? []);

        return [
            'page' => $a->page,
            'status' => $a->status,
            'type' => $a->classification !== null ? (self::TYPES[$a->classification] ?? Str::ucfirst(str_replace('_', ' ', $a->classification))) : null,
            'detail' => trim(implode(' · ', array_filter([$a->document_subtype !== null ? mb_strtoupper($a->document_subtype) : null, $a->side !== null ? "lado: {$a->side}" : null]))),
            'confidence' => $a->classification_confidence,
            'fields' => $fields,
            'missing' => $missing,
            'checks' => self::checks($a->validations, $reveal),
            'problems' => array_map(self::problem(...), $a->problems),
            'quality' => array_values(array_intersect_key(self::QUALITY, array_filter($seen, fn ($v) => $v === true))),
            'impediments' => array_values(array_map(fn (string $m) => $m === DocumentImpediments::BAIXA_RENDA ? 'Tarifa Social (baixa renda) ativa' : 'Energia injetada (geração própria)',
                array_filter((array) ($a->signals['impedimentos'] ?? []), 'is_string'))),
            'reused' => $a->reused_from_id !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $validations
     * @return list<array{ok: bool, text: string}>
     */
    private static function checks(array $validations, bool $reveal): array
    {
        $out = [];
        foreach ($validations as $name => $check) {
            if (! is_array($check)) {
                continue;
            }
            if (array_key_exists('valida', $check)) {
                $reasons = implode(', ', array_map(fn ($m) => str_replace('_', ' ', (string) $m), array_filter((array) ($check['motivos'] ?? []), 'is_scalar')));
                $ask = array_map(self::label(...), array_filter((array) ($check['a_confirmar'] ?? []), 'is_string'));
                if ($ask !== []) {
                    $out[] = ['ok' => false, 'text' => 'Não lido com certeza, a confirmar com o cliente: '.implode(', ', $ask)];
                }
                $out[] = ['ok' => (bool) $check['valida'], 'text' => $check['valida'] ? 'Fatura aceita para a análise' : 'Fatura não aceita'.($reasons !== '' ? ": $reasons" : '')];

                continue;
            }
            if (! array_key_exists('ok', $check)) {
                continue;
            }
            $ok = (bool) $check['ok'];
            $detail = is_scalar($check['detalhe'] ?? null) && $reveal ? (string) $check['detalhe'] : '';
            $label = self::label((string) $name);
            $out[] = ['ok' => $ok, 'text' => match ($check['regra'] ?? null) {
                'cpf_digitos' => $label.': '.($ok ? 'CPF com dígitos corretos' : 'os dígitos do CPF não conferem'),
                'cnpj_digitos' => $label.': '.($ok ? 'CNPJ com dígitos corretos' : 'os dígitos do CNPJ não conferem'),
                'nao_vencido' => $ok ? 'Documento dentro da validade' : 'Documento vencido',
                'idade_maxima' => ($ok ? 'Fatura recente' : 'Fatura antiga demais').($detail !== '' ? " ($detail)" : ''),
                'vencimento_apos_referencia' => $ok ? 'Vencimento coerente com o mês de referência' : 'O vencimento é anterior ao mês de referência',
                'data_valida', 'data_invalida' => $label.': '.($ok ? 'data válida' : 'data inválida'),
                'mes_valido', 'mes_invalido' => $label.': '.($ok ? 'mês válido' : 'mês inválido'),
                'numero_nao_negativo', 'numero_valido' => $label.': '.($ok ? 'número válido' : 'número inválido'),
                default => $label.': '.($ok ? 'confere' : 'não confere'),
            }];
        }
        usort($out, fn (array $a, array $b) => $a['ok'] <=> $b['ok']);

        return $out;
    }

    private static function label(string $name): string
    {
        return self::FIELDS[$name] ?? Str::ucfirst(str_replace('_', ' ', $name));
    }

    private static function problem(string $problem): string
    {
        return MediaProblem::LABELS[$problem] ?? str_replace('_', ' ', $problem);
    }
}
