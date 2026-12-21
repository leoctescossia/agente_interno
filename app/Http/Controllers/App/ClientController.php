<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Memory\Models\StateEvent;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\StateEditor;
use App\Domain\Webhooks\Models\ConversationAssignment;
use App\Http\Controllers\App\Concerns\PanelContext;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Clientes: tudo que cada cliente mandou e o que o agente identificou e guardou, num lugar só (dados, imagens e
 * documentos, mensagens e histórico de mudanças). Decisão do dono: os dados pessoais aparecem sem máscara para
 * todos os usuários do painel; o download de arquivos fica registrado na auditoria.
 */
final class ClientController
{
    use PanelContext;

    /** Campos que costumam trazer o nome do cliente, na ordem em que valem. */
    private const NAME_FIELDS = ['nome_cliente', 'nome', 'nome_completo', 'titular', 'razao_social'];

    /** Quantos clientes recentes a busca por dados confere (os dados são criptografados: a busca é feita em memória). */
    private const SEARCH_SCAN = 3000;

    private const EXPORT_MAX = 5000;

    public function __construct(private readonly StateRepository $states, private readonly StateEditor $editor) {}

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);
        $page = $this->query($filters)->paginate(40)->withQueryString();

        return Inertia::render('Clients/Index', [
            'clients' => [
                'data' => $this->rows(collect($page->items()))->values(),
                'next' => $page->nextPageUrl(),
                'prev' => $page->previousPageUrl(),
                'total' => $page->total(),
            ],
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
            'stages' => ConversationStateRecord::query()->whereNotNull('etapa')->distinct()->orderBy('etapa')->pluck('etapa'),
            'agents' => Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->orderBy('name')->get(['id', 'name'])->map(fn (Agent $a) => ['id' => $a->id, 'name' => $a->name])->values(),
            'statuses' => array_values(array_map(fn (ConversationStatus $s) => $s->value, array_filter(ConversationStatus::cases(), fn ($s) => $s !== ConversationStatus::Humano))),
            'exportMax' => self::EXPORT_MAX,
        ]);
    }

    public function show(Request $request, string $conversation): Response
    {
        $model = Conversation::query()->with('apiClient')->where('shadow', false)->findOrFail($conversation);
        $user = $this->user($request);
        $state = $this->states->load($model);
        $graph = $this->editor->graphFor($model);
        $defined = [];
        foreach ($graph?->fields() ?? [] as $field) {
            $defined[$field['key']] = $field;
        }

        // Todos os campos do fluxo (os que ainda não foram informados aparecem vazios), depois os que o agente guardou fora dele.
        $fields = [];
        foreach ($defined as $key => $field) {
            $fields[] = $this->fieldRow($key, $field['label'], $field['type'], $state->dados[$key] ?? null);
        }
        foreach ($state->dados as $key => $envelope) {
            if (! isset($defined[$key])) {
                $fields[] = $this->fieldRow((string) $key, (string) $key, 'texto', $envelope);
            }
        }

        $attachments = MessageAttachment::query()->where('conversation_id', $model->id)->orderBy('created_at')->get();
        $sentAt = Message::query()->whereIn('id', $attachments->pluck('message_id')->all())->pluck('sent_at', 'id');
        $analyses = MediaAnalysis::query()->where('conversation_id', $model->id)->orderBy('page')->get()->groupBy('attachment_id');
        $contact = $this->contacts([$model->id])[$model->id] ?? [];
        $agents = Agent::query()->pluck('name', 'key');
        $assigned = ConversationAssignment::query()->where('conversation_id', $model->id)->value('agent_id');
        $core = $state->core;
        $notes = $core['notas'] ?? [];
        unset($core['notas']);

        return Inertia::render('Clients/Show', [
            'client' => [
                'id' => $model->id,
                'key' => $model->conversation_key,
                'phone' => $this->phone($model->conversation_key),
                'name' => $this->name($state->dados) ?? ($contact['nome_contato'] ?? null),
                'contact' => $contact,
                'status' => $model->status->value,
                'etapa' => $state->etapa(),
                'stage' => collect($graph?->stages() ?? [])->firstWhere('key', $state->etapa())['label'] ?? null,
                'agent' => isset($state->core['agente_responsavel']) ? ($agents[$state->core['agente_responsavel']] ?? $state->core['agente_responsavel']) : null,
                'assignedAgent' => $assigned !== null ? Agent::query()->whereKey($assigned)->value('name') : null,
                'channel' => $model->apiClient?->name,
                'createdAt' => $model->created_at->toIso8601String(),
                'lastInboundAt' => $model->last_inbound_at?->toIso8601String(),
                'lastOutboundAt' => $model->last_outbound_at?->toIso8601String(),
            ],
            'fields' => $fields,
            'notes' => $notes,
            'core' => (object) $core,
            'files' => $attachments->map(fn (MessageAttachment $a) => [
                'id' => $a->id,
                'kind' => $a->kind,
                'mime' => $a->detected_mime ?? $a->declared_mime,
                'filename' => $a->filename,
                'size' => $a->size ?? $a->declared_size,
                'status' => $a->status,
                'problem' => $a->problem,
                'at' => ($sentAt[$a->message_id] ?? $a->created_at)->toIso8601String(),
                'available' => $a->storage_path !== null && $a->status !== 'purged',
                'previewUrl' => $a->storage_path !== null && $a->status !== 'purged' ? AttachmentPreviewController::signedUrl($a, $user) : null,
                'downloadUrl' => $a->storage_path !== null && $a->status !== 'purged' ? AttachmentPreviewController::signedUrl($a, $user, download: true) : null,
                'analyses' => ($analyses[$a->id] ?? collect())->map(fn (MediaAnalysis $m) => [
                    'id' => $m->id,
                    'page' => $m->page,
                    'status' => $m->status,
                    'classification' => $m->classification,
                    'subtype' => trim(($m->document_subtype ?? '').' '.($m->side ?? '')),
                    'confidence' => $m->classification_confidence,
                    'fields' => $m->fields ?? [],
                    'problems' => $m->problems,
                    'validations' => $m->validations,
                    'appliedAt' => $m->applied_at?->toIso8601String(),
                ])->values(),
            ])->values(),
            'messages' => Message::query()->where('conversation_id', $model->id)->orderBy('created_at')->orderBy('seq')->orderBy('part')->limit(800)->get()->map(fn (Message $m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'role' => $m->role,
                'text' => FlowImages::fromToken((string) $m->content) !== null ? '' : (string) $m->content,
                'image' => ($image = FlowImages::fromToken((string) $m->content)) !== null ? app(FlowImages::class)->url($image) : null,
                'at' => $m->created_at->toIso8601String(),
            ])->values(),
            'history' => StateEvent::query()->where('conversation_id', $model->id)->orderByDesc('created_at')->limit(300)->get()->map(fn (StateEvent $e) => [
                'id' => $e->id,
                'path' => $e->path,
                'label' => $this->pathLabel($e->path, $defined),
                'before' => $this->shown($e->before),
                'after' => $this->shown($e->after),
                'accepted' => $e->accepted,
                'origin' => $e->origin,
                'reason' => $e->reason,
                'actor' => $e->actor,
                'at' => $e->created_at->toIso8601String(),
            ])->values(),
        ]);
    }

    /** CSV dos clientes filtrados: dados de contato, atendimento e uma coluna por campo que o agente coleta. */
    public function export(Request $request): StreamedResponse
    {
        $ids = $this->query($this->filters($request))->limit(self::EXPORT_MAX)->pluck('id')->all();
        $graph = app(WorkflowRepository::class)->activeVersion()?->toGraph();
        $columns = [];
        foreach ($graph?->fields() ?? [] as $field) {
            $columns[$field['key']] = $field['label'];
        }

        // Uma passada para ler tudo (os dados são criptografados) e achar os campos que não estão no fluxo.
        $rows = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $conversations = Conversation::query()->whereIn('id', $chunk)->get()->keyBy('id');
            $records = ConversationStateRecord::query()->whereIn('conversation_id', $chunk)->get()->keyBy('conversation_id');
            $base = $this->rows($conversations->values());
            foreach ($chunk as $id) {
                $record = $records->get($id);
                $dados = $record !== null ? $record->dados : [];
                foreach ($dados as $key => $envelope) {
                    $columns[$key] ??= (string) $key;
                }
                $rows[] = [$base->firstWhere('id', $id), $dados];
            }
        }

        $name = 'clientes-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows, $columns): void {
            $out = fopen('php://output', 'w') ?: throw new \RuntimeException('Sem saída para o CSV.');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: o Excel abre em UTF-8
            fputcsv($out, ['Telefone', 'Nome', 'Nome no chat', 'Status', 'Etapa', 'Atendente', 'Arquivos', 'Primeiro contato', 'Última mensagem', ...array_values($columns)], ';');
            foreach ($rows as [$row, $dados]) {
                if ($row === null) {
                    continue;
                }
                fputcsv($out, array_map(self::cell(...), [
                    $row['phone'], $row['name'], $row['contactName'], $row['status'], $row['etapa'], $row['agent'], $row['files'], $row['createdAt'], $row['lastInboundAt'],
                    ...array_map(fn (string $key) => isset($dados[$key]) ? $this->plain($dados[$key]['valor'] ?? null) : '', array_keys($columns)),
                ]), ';');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array{q: ?string, status: ?string, etapa: ?string, atendente: ?string, arquivos: ?bool} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:'.implode(',', array_map(fn (ConversationStatus $s) => $s->value, ConversationStatus::cases()))],
            'etapa' => ['nullable', 'string', 'max:60'],
            'atendente' => ['nullable', 'uuid'],
            'arquivos' => ['nullable', 'boolean'],
        ]);

        return [
            'q' => isset($data['q']) && trim($data['q']) !== '' ? trim($data['q']) : null,
            'status' => $data['status'] ?? null,
            'etapa' => $data['etapa'] ?? null,
            'atendente' => $data['atendente'] ?? null,
            'arquivos' => isset($data['arquivos']) ? (bool) $data['arquivos'] : null,
        ];
    }

    /**
     * @param  array{q: ?string, status: ?string, etapa: ?string, atendente: ?string, arquivos: ?bool}  $filters
     * @return Builder<Conversation>
     */
    private function query(array $filters): Builder
    {
        // Clientes reais: fora o simulador e as conversas em modo sombra.
        $query = Conversation::query()->where('shadow', false)->where('conversation_key', 'not like', 'simulador:%')
            ->orderByRaw('last_inbound_at desc nulls last')->orderByDesc('created_at');

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }
        if ($filters['etapa'] !== null) {
            $query->whereHas('stateRecord', fn (Builder $q) => $q->where('etapa', $filters['etapa']));
        }
        if ($filters['atendente'] !== null) {
            $query->whereIn('id', ConversationAssignment::query()->where('agent_id', $filters['atendente'])->select('conversation_id'));
        }
        if ($filters['arquivos'] === true) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('message_attachments')->whereColumn('message_attachments.conversation_id', 'conversations.id'));
        }
        if ($filters['q'] !== null) {
            $q = $filters['q'];
            $digits = preg_replace('/\D+/', '', $q) ?? '';
            $ids = $this->idsMatching($q, $digits);
            $query->where(function (Builder $w) use ($q, $digits, $ids): void {
                $w->where('conversation_key', 'ilike', '%'.addcslashes($q, '%_\\').'%');
                if (strlen($digits) >= 4) {
                    $w->orWhere('conversation_key', 'like', '%'.$digits.'%');
                }
                if ($ids !== []) {
                    $w->orWhereIn('id', $ids);
                }
            });
        }

        return $query;
    }

    /**
     * Clientes cujos dados guardados (ou nome no chat) contêm o texto buscado. Esses dados são criptografados no
     * banco, então a conferência é feita em memória, nos clientes mais recentes. Sem acento e sem diferença de caixa;
     * com 4 dígitos ou mais também acha CPF/telefone com ou sem pontuação.
     *
     * @return list<string>
     */
    private function idsMatching(string $q, string $digits): array
    {
        $needle = Str::of($q)->ascii()->lower()->toString();
        $useDigits = strlen($digits) >= 4;
        $found = [];

        $check = function (string $conversationId, array $values) use ($needle, $digits, $useDigits, &$found): void {
            $text = Str::of(implode(' ', $values))->ascii()->lower()->toString();
            if (str_contains($text, $needle) || ($useDigits && str_contains(preg_replace('/\D+/', '', $text) ?? '', $digits))) {
                $found[$conversationId] = true;
            }
        };

        foreach (ConversationStateRecord::query()->orderByDesc('updated_at')->limit(self::SEARCH_SCAN)->get(['conversation_id', 'dados']) as $record) {
            $check($record->conversation_id, array_map(fn ($e) => $this->plain($e['valor'] ?? null), array_values($record->dados)));
        }
        foreach ($this->contactsScan() as $conversationId => $context) {
            $check($conversationId, array_values(array_filter($context, 'is_string')));
        }

        return array_keys($found);
    }

    /**
     * Linhas da lista: tudo em consultas por lote, sem uma consulta por cliente.
     *
     * @param  Collection<int, Conversation>  $conversations
     * @return Collection<int, array{id: string, phone: ?string, name: ?string, contactName: mixed, status: string, etapa: ?string, agent: mixed, files: int, fields: int, createdAt: string, lastInboundAt: ?string}>
     */
    private function rows(Collection $conversations): Collection
    {
        $ids = $conversations->pluck('id')->all();
        $records = ConversationStateRecord::query()->whereIn('conversation_id', $ids)->get()->keyBy('conversation_id');
        $files = MessageAttachment::query()->whereIn('conversation_id', $ids)->groupBy('conversation_id')->selectRaw('conversation_id, count(*) as total')->pluck('total', 'conversation_id');
        $assigned = ConversationAssignment::query()->whereIn('conversation_id', $ids)->pluck('agent_id', 'conversation_id');
        $names = Agent::query()->pluck('name', 'id');
        $byKey = Agent::query()->pluck('name', 'key');
        $contacts = $this->contacts(array_values(array_map(strval(...), $ids)));

        return $conversations->map(function (Conversation $c) use ($records, $files, $assigned, $names, $byKey, $contacts): array {
            $record = $records->get($c->id);
            $responsible = $record?->core['agente_responsavel'] ?? null;

            return [
                'id' => $c->id,
                'phone' => $this->phone($c->conversation_key),
                'name' => $record !== null ? $this->name($record->dados) : null,
                'contactName' => $contacts[$c->id]['nome_contato'] ?? null,
                'status' => $c->status->value,
                'etapa' => $record?->etapa,
                'agent' => isset($assigned[$c->id]) ? ($names[$assigned[$c->id]] ?? null) : (is_string($responsible) ? ($byKey[$responsible] ?? $responsible) : null),
                'files' => (int) ($files[$c->id] ?? 0),
                'fields' => $record !== null ? count($record->dados) : 0,
                'createdAt' => $c->created_at->toIso8601String(),
                'lastInboundAt' => $c->last_inbound_at?->toIso8601String(),
            ];
        });
    }

    /**
     * O que o chat mandou sobre o contato (nome no WhatsApp etc.), da primeira mensagem que trouxe.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     */
    private function contacts(array $ids): array
    {
        $out = [];
        foreach (Message::query()->whereIn('conversation_id', $ids)->where('direction', Message::DIRECTION_IN)->whereNotNull('caller_context')->orderBy('seq')->get(['conversation_id', 'caller_context']) as $m) {
            $out[$m->conversation_id] ??= (array) $m->caller_context;
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> contexto do contato dos clientes mais recentes (para a busca) */
    private function contactsScan(): array
    {
        $out = [];
        foreach (Message::query()->where('direction', Message::DIRECTION_IN)->whereNotNull('caller_context')->orderByDesc('created_at')->limit(self::SEARCH_SCAN)->get(['conversation_id', 'caller_context']) as $m) {
            $out[$m->conversation_id] ??= (array) $m->caller_context;
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $dados */
    private function name(array $dados): ?string
    {
        foreach (self::NAME_FIELDS as $key) {
            $value = $dados[$key]['valor'] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    private function phone(string $key): ?string
    {
        return preg_match('/(\d{8,15})$/', $key, $m) === 1 ? $m[1] : null;
    }

    /**
     * @param  array<string, mixed>|null  $envelope
     * @return array<string, mixed>
     */
    private function fieldRow(string $key, string $label, string $type, ?array $envelope): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'filled' => $envelope !== null && ($envelope['valor'] ?? null) !== null,
            'value' => $envelope !== null ? $this->plain($envelope['valor'] ?? null) : null,
            'source' => $envelope['fonte'] ?? null,
            'confidence' => $envelope['confianca'] ?? null,
            'confirmedAt' => $envelope['confirmado_em'] ?? null,
            'updatedAt' => $envelope['atualizado_em'] ?? null,
        ];
    }

    private function plain(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'Sim' : 'Não',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }

    /** Valor de um evento de estado: o envelope do campo traz `valor`; o resto vai como está. */
    private function shown(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $inner = is_array($value) && array_key_exists('valor', $value) ? $value['valor'] : $value;

        return mb_strimwidth($this->plain($inner), 0, 400, '…');
    }

    /** @param array<string, array<string, mixed>> $defined */
    private function pathLabel(string $path, array $defined): string
    {
        if (str_starts_with($path, 'dados.')) {
            $key = substr($path, 6);

            return $defined[$key]['label'] ?? $key;
        }

        return match ($path) {
            'etapa' => 'Etapa',
            default => $path,
        };
    }

    /** Célula de CSV: texto que começaria uma fórmula no Excel ganha um apóstrofo (evita injeção de fórmula). */
    private static function cell(mixed $value): string
    {
        $text = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $text) === 1 && ! is_numeric($text) ? "'".$text : $text;
    }
}
