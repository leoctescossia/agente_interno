<?php

namespace App\Http\Controllers\App;

use App\Domain\Bitrix\BitrixClient;
use App\Domain\Bitrix\BitrixException;
use App\Domain\Bitrix\BitrixExports;
use App\Domain\Bitrix\BitrixWebhook;
use App\Domain\Bitrix\Models\BitrixExport;
use App\Domain\Bitrix\Models\BitrixExportEvent;
use App\Domain\Bitrix\Models\BitrixSettings;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Panel\AuditLogger;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Integração com o Bitrix24, em Configurações (só admin). O webhook fica no .env e nunca vai para a tela. */
final class BitrixController
{
    use PanelContext;

    private const VISIBLE = ['enabled', 'category_id', 'stage_id', 'source_id', 'title_prefix', 'responsible_id', 'notify_user_ids'];

    public function index(Request $request): Response
    {
        $this->ensureAdmin($request);
        $settings = BitrixSettings::query()->first() ?? new BitrixSettings;

        return Inertia::render('Settings/Bitrix', [
            'settings' => $settings->only(self::VISIBLE),
            'webhook' => BitrixWebhook::url() !== null ? ['host' => BitrixWebhook::host(), 'userId' => BitrixWebhook::userId()] : null,
            'counts' => (object) BitrixExport::query()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
        ]);
    }

    /** Histórico dos envios: cada conversa enviada, o que foi para o Bitrix e o resultado de cada passo. */
    public function history(Request $request): Response
    {
        $this->ensureAdmin($request);
        $filters = $request->validate([
            'situacao' => ['nullable', 'in:'.implode(',', [BitrixExport::PENDING, BitrixExport::DONE, BitrixExport::FAILED])],
            'busca' => ['nullable', 'string', 'max:80'],
            'ver' => ['nullable', 'uuid'],
        ]);
        $query = BitrixExport::query()->orderByDesc('created_at');
        if (($filters['situacao'] ?? null) !== null) {
            $query->where('status', $filters['situacao']);
        }
        if (($filters['busca'] ?? null) !== null) {
            $digits = (string) preg_replace('/\D/', '', $filters['busca']);
            // Telefone do cliente ou número do deal/contato no Bitrix.
            $query->where(fn ($q) => $digits === '' ? $q->whereRaw('false') : $q
                ->whereIn('conversation_id', Conversation::query()->where('wa_contact', 'like', "%$digits%")->select('id'))
                ->when(strlen($digits) <= 12, fn ($q) => $q->orWhere('deal_id', (int) $digits)->orWhere('contact_id', (int) $digits)));
        }
        $page = $query->paginate(50)->withQueryString();
        $contacts = Conversation::query()->whereIn('id', collect($page->items())->pluck('conversation_id'))->pluck('wa_contact', 'id')->all();
        $selected = isset($filters['ver']) ? BitrixExport::query()->whereKey($filters['ver'])->first() : null;
        unset($filters['ver']);

        return Inertia::render('Settings/BitrixHistory', [
            'exports' => [
                'data' => collect($page->items())->map(fn (BitrixExport $e) => self::row($e, $contacts[$e->conversation_id] ?? null))->values(),
                'next' => $page->nextPageUrl(),
                'prev' => $page->previousPageUrl(),
                'total' => $page->total(),
            ],
            'selected' => $selected !== null ? [
                ...self::row($selected, Conversation::query()->whereKey($selected->conversation_id)->value('wa_contact')),
                'summary' => $selected->summary ?? (object) [],
                'events' => $selected->events()->orderBy('created_at')->orderBy('id')->get()->map(fn (BitrixExportEvent $v) => [
                    'id' => $v->id, 'attempt' => $v->attempt, 'step' => $v->step, 'ok' => $v->ok, 'detail' => $v->detail, 'at' => $v->created_at->toIso8601String(),
                ])->values(),
            ] : null,
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
        ]);
    }

    /** @return array<string, mixed> */
    private static function row(BitrixExport $e, ?string $phone): array
    {
        $host = BitrixWebhook::host();

        return [
            'id' => $e->id,
            'conversationId' => $e->conversation_id,
            'phone' => $phone,
            'name' => $e->summary['Contato'] ?? null,
            'status' => $e->status,
            'dealId' => $e->deal_id,
            'dealUrl' => $host !== null && $e->deal_id !== null ? "https://$host/crm/deal/details/{$e->deal_id}/" : null,
            'contactId' => $e->contact_id,
            'contactUrl' => $host !== null && $e->contact_id !== null ? "https://$host/crm/contact/details/{$e->contact_id}/" : null,
            'contactReused' => $e->contact_reused,
            'notified' => $e->notified,
            'attempts' => $e->attempts,
            'pending' => $e->pending,
            'error' => $e->error,
            'createdAt' => $e->created_at->toIso8601String(),
        ];
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'category_id' => ['required', 'integer', 'min:0'],
            'stage_id' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_:]+$/'],
            'source_id' => ['nullable', 'string', 'max:50'],
            'title_prefix' => ['nullable', 'string', 'max:100'],
            'responsible_id' => ['nullable', 'integer', 'min:1'],
            'notify_user_ids' => ['present', 'array', 'list', 'max:20'],
            'notify_user_ids.*' => ['integer', 'min:1'],
        ]);

        $settings = BitrixSettings::query()->first() ?? new BitrixSettings;
        $before = $settings->exists ? $settings->only(self::VISIBLE) : null;
        $settings->fill([
            ...$data,
            'source_id' => $data['source_id'] ?? '',
            'title_prefix' => $data['title_prefix'] ?? '',
            'notify_user_ids' => array_values(array_unique(array_map(intval(...), $data['notify_user_ids']))),
        ]);
        if ($settings->enabled && BitrixWebhook::url() === null) {
            throw ValidationException::withMessages(['enabled' => 'Preencha ANE_BITRIX_WEBHOOK_URL no .env antes de ligar.']);
        }
        $settings->save();
        $audit->log(AuditLogger::SETTINGS, $settings, $before, $settings->only(self::VISIBLE), user: $this->user($request));

        return back()->with('status', 'Integração com o Bitrix24 salva.');
    }

    /** Só consulta as permissões do webhook: não cria nada no Bitrix. */
    public function test(Request $request): RedirectResponse
    {
        $this->ensureAdmin($request);
        try {
            $scopes = (array) BitrixClient::make()->call('scope');
        } catch (BitrixException $e) {
            return back()->with('error', $e->getMessage());
        }
        $missing = array_diff(['crm', 'im'], $scopes);

        return $missing === []
            ? back()->with('status', 'Conexão com o Bitrix24 funcionando.')
            : back()->with('error', 'O webhook responde, mas falta a permissão: '.implode(', ', $missing).'.');
    }

    public function retry(Request $request, string $export, BitrixExports $exports, AuditLogger $audit): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = BitrixExport::query()->findOrFail($export);
        if ($model->status !== BitrixExport::FAILED) {
            return back()->with('error', 'Só dá para reenviar o que falhou.');
        }
        $exports->retry($model);
        $audit->log(AuditLogger::REDELIVER, $model, user: $this->user($request));

        return back()->with('status', 'Reenvio agendado: continua do passo que faltou.');
    }
}
