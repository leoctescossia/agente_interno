<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Ai\Providers\ModelCatalog;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmException;
use App\Domain\Panel\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tela "Provedores e modelos" (fase B): conexões por tenant, catálogo de modelos,
 * capacidades, preços e teste rápido. A chave de API nunca volta para o navegador.
 */
final class ProviderController
{
    public function __construct(
        private readonly ModelCatalog $catalog,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenants,
    ) {}

    public function index(): Response
    {
        $connections = ProviderConnection::query()->orderBy('name')->with(['models' => fn ($q) => $q->orderByDesc('enabled')->orderBy('model')])->get();

        return Inertia::render('Providers/Index', [
            'connections' => $connections->map(fn (ProviderConnection $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'type' => $c->type->value,
                'typeLabel' => $c->type->label(),
                'baseUrl' => $c->base_url,
                'effectiveBaseUrl' => $c->baseUrl(),
                'maskedKey' => $c->maskedKey(),
                'serverKey' => $c->usesServerKey(),
                'status' => $c->status,
                'lastCheckedAt' => $c->last_checked_at?->toIso8601String(),
                'lastError' => $c->last_error,
                'models' => $c->models->map(fn (ProviderModel $m) => self::model($m))->values(),
            ])->values(),
            'types' => array_map(fn (ProviderType $t) => [
                'value' => $t->value,
                'label' => $t->label(),
                'defaultBaseUrl' => $t->defaultBaseUrl(),
                'requiresBaseUrl' => $t->requiresBaseUrl(),
                'requiresApiKey' => $t->requiresApiKey(),
                'serverKeyEnv' => $t->serverKeyEnv(),
                'serverKeyConfigured' => $t->serverKey() !== null,
                'isLocalCli' => $t->isLocalCli(),
                'requiresPlanToken' => $t->requiresPlanToken(),
            ], array_values(array_filter(ProviderType::cases(), fn (ProviderType $t) => $t->isAvailable()))),
            'capabilityLabels' => Capabilities::LABELS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateConnection($request, null);
        unset($data['settings_server_key_changed']);
        $connection = ProviderConnection::create($data);
        $this->audit->log('create_provider', $connection, after: ['name' => $connection->name, 'type' => $connection->type->value, 'base_url' => $connection->base_url]);

        return $this->syncAndRedirect($connection, 'Conexão criada.');
    }

    public function update(Request $request, string $connection): RedirectResponse
    {
        $model = ProviderConnection::query()->findOrFail($connection);
        $data = $this->validateConnection($request, $model);
        if (($data['api_key'] ?? '') === '' && ! $data['settings_server_key_changed']) {
            unset($data['api_key']); // em branco = mantém a chave atual
        }
        unset($data['settings_server_key_changed']);
        $before = ['name' => $model->name, 'base_url' => $model->base_url];
        $model->fill($data)->save();
        $this->audit->log('update_provider', $model, $before, ['name' => $model->name, 'base_url' => $model->base_url,
            'api_key_changed' => array_key_exists('api_key', $data), 'server_key' => $model->usesServerKey()]);

        return $this->syncAndRedirect($model, 'Conexão atualizada.');
    }

    public function destroy(string $connection): RedirectResponse
    {
        $model = ProviderConnection::query()->findOrFail($connection);
        $modelIds = $model->models()->pluck('id');
        $users = Agent::query()->where(fn ($q) => $q->whereIn('provider_model_id', $modelIds)->orWhereIn('fallback_model_id', $modelIds))
            ->pluck('name')->merge(AgentVersion::query()->whereIn('provider_model_id', $modelIds)->with('agent')->get()->map(fn (AgentVersion $v) => $v->agent->name))
            ->unique()->values();
        if ($users->isNotEmpty()) {
            return back()->with('error', 'Esta conexão tem modelos usados por agentes ('.$users->take(5)->implode(', ').'). Troque o modelo desses agentes antes de removê-la; para só pausar, desabilite os modelos.');
        }
        $model->delete();
        $this->audit->log('delete_provider', $model, before: ['name' => $model->name, 'type' => $model->type->value]);

        return back()->with('status', 'Conexão removida.');
    }

    public function sync(string $connection): RedirectResponse
    {
        return $this->syncAndRedirect(ProviderConnection::query()->findOrFail($connection), null);
    }

    public function addModel(Request $request, string $connection): RedirectResponse
    {
        $conn = ProviderConnection::query()->findOrFail($connection);
        $data = $request->validate([
            'model' => ['required', 'string', 'max:200', Rule::unique('provider_models', 'model')->where('connection_id', $conn->id)],
            'label' => ['nullable', 'string', 'max:200'],
        ]);
        $model = ProviderModel::create([
            'connection_id' => $conn->id,
            'model' => $data['model'],
            'label' => $data['label'] ?? $data['model'],
            'enabled' => true,
            'source' => 'manual',
            'customized' => true,
            'capabilities' => (new Capabilities)->toArray(),
        ]);
        $this->audit->log('add_provider_model', $model, after: ['model' => $model->model]);

        return back()->with('status', 'Modelo adicionado. Confira as capacidades e o preço.');
    }

    public function updateModel(Request $request, string $model): RedirectResponse
    {
        $pm = ProviderModel::query()->findOrFail($model);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'label' => ['sometimes', 'string', 'max:200'],
            'capabilities' => ['sometimes', 'array'],
            'capabilities.*' => ['boolean'],
            'context_window' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'max_output_tokens' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'prices' => ['sometimes', 'array'],
            'prices.input' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'prices.cached_input' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'prices.cache_write' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'prices.output' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        $before = self::model($pm);
        $changes = [];
        if (array_key_exists('enabled', $data)) {
            $changes['enabled'] = (bool) $data['enabled'];
        }
        $customized = false;
        if (array_key_exists('label', $data)) {
            $changes['label'] = $data['label'];
            $customized = true;
        }
        if (array_key_exists('capabilities', $data)) {
            $changes['capabilities'] = Capabilities::fromArray([...$pm->capabilities, ...$data['capabilities']])->toArray();
            $customized = true;
        }
        foreach (['context_window', 'max_output_tokens'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $data[$field];
                $customized = true;
            }
        }
        if (array_key_exists('prices', $data)) {
            $map = ['input' => 'input_per_mtok_micros', 'cached_input' => 'cached_input_per_mtok_micros', 'cache_write' => 'cache_write_per_mtok_micros', 'output' => 'output_per_mtok_micros'];
            foreach ($map as $key => $column) {
                if (array_key_exists($key, $data['prices'])) {
                    $value = $data['prices'][$key];
                    $changes[$column] = $value === null || $value === '' ? null : (int) round((float) $value * 1_000_000); // USD/Mtok → micro-USD/Mtok
                }
            }
            $customized = true;
        }
        if ($customized) {
            $changes['customized'] = true;
        }

        $pm->fill($changes)->save();
        $this->audit->log('update_provider_model', $pm, $before, self::model($pm));

        return back();
    }

    /** Teste rápido: uma chamada curta ao modelo, com custo registrado. */
    public function testModel(string $model, ChatGateway $gateway): RedirectResponse
    {
        $pm = ProviderModel::query()->with('connection')->findOrFail($model);
        try {
            $result = $gateway->chat($pm, new ChatRequest(
                system: 'Você é um teste de conexão. Responda em português, em uma frase curta.',
                messages: [ChatMessage::user('Diga olá e informe qual modelo você é.')],
                effort: $pm->caps()->effort ? 'low' : null,
                maxOutputTokens: 400,
            ), new ChatCallContext('teste_modelo', 'painel'));
        } catch (LlmException $e) {
            return back()->with('error', "Falha ao testar {$pm->label}: ".$e->getMessage());
        }

        return back()->with('result', [
            'kind' => 'model_test',
            'modelId' => $pm->id,
            'text' => $result->text,
            'reasoning' => $result->reasoning,
            'latencyMs' => $result->latencyMs,
            'costMicros' => $result->costMicros,
            'inputTokens' => $result->usage->input,
            'outputTokens' => $result->usage->output,
        ]);
    }

    /** @return array<string, mixed> */
    private function validateConnection(Request $request, ?ProviderConnection $existing): array
    {
        $type = $existing !== null ? $existing->type : ProviderType::tryFrom((string) $request->input('type'));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('provider_connections', 'name')->where('tenant_id', $this->tenants->id())->ignore($existing?->id)],
            'type' => $existing === null ? ['required', Rule::enum(ProviderType::class)] : ['prohibited'],
            'base_url' => [$type !== null && $type->requiresBaseUrl() ? 'required' : 'nullable', 'string', 'max:300', 'url:http,https'],
            'server_key' => ['sometimes', 'boolean'],
            'api_key' => [
                $existing === null && $type !== null && ($type->requiresApiKey() || $type->requiresPlanToken()) && ! $request->boolean('server_key') ? 'required' : 'nullable',
                'string', 'max:500',
            ],
        ]);
        if ($type === null) {
            throw ValidationException::withMessages(['type' => 'Tipo inválido.']);
        }
        if ($existing === null && ! $type->isAvailable()) {
            throw ValidationException::withMessages(['type' => 'Claude Code (plano pessoal) está desligado neste servidor (ANE_CLAUDE_CODE_ENABLED; em produção, também ANE_CLAUDE_CODE_ALLOW_PRODUCTION).']);
        }
        if ($type->isLocalCli()) {
            $data['base_url'] = null;
            // aqui a "chave" é o token do plano; o terminal costuma quebrá-lo em linhas na cópia
            $data['api_key'] = preg_replace('/\s+/', '', (string) ($data['api_key'] ?? '')) ?: null;
        }
        $serverKey = $request->boolean('server_key', $existing?->usesServerKey() ?? false);
        if ($serverKey && $type->serverKeyEnv() === null) {
            throw ValidationException::withMessages(['server_key' => 'Este tipo de provedor não tem chave no .env do servidor.']);
        }
        if ($serverKey && $type->serverKey() === null) {
            throw ValidationException::withMessages(['server_key' => "Defina {$type->serverKeyEnv()} no .env do servidor antes."]);
        }
        unset($data['server_key']);
        $settings = $existing !== null ? $existing->settings : [];
        if ($serverKey) {
            $settings['key_source'] = ProviderConnection::KEY_FROM_SERVER;
            $data['api_key'] = null; // a chave do servidor não é copiada para o banco
        } else {
            unset($settings['key_source']);
        }
        $data['settings'] = $settings;
        $data['settings_server_key_changed'] = $serverKey !== ($existing?->usesServerKey() ?? false);
        if (! $serverKey && $existing?->usesServerKey() && ($data['api_key'] ?? '') === '' && $type->requiresApiKey()) {
            throw ValidationException::withMessages(['api_key' => 'Informe a chave para deixar de usar a do servidor.']);
        }
        if (isset($data['base_url'])) {
            $data['base_url'] = rtrim((string) $data['base_url'], '/');
        }

        return $data;
    }

    private function syncAndRedirect(ProviderConnection $connection, ?string $prefix): RedirectResponse
    {
        try {
            $r = $this->catalog->sync($connection);
        } catch (LlmException $e) {
            return back()->with('error', trim(($prefix ?? '').' Não foi possível listar os modelos: '.$e->getMessage()));
        }

        return back()->with('status', trim(($prefix ?? '')." Modelos: {$r['added']} novos, {$r['updated']} atualizados, {$r['unavailable']} indisponíveis. Habilite os que os agentes podem usar."));
    }

    /** @return array<string, mixed> */
    private static function model(ProviderModel $m): array
    {
        $usd = fn (?int $micros) => $micros === null ? null : round($micros / 1_000_000, 4);

        return [
            'id' => $m->id,
            'model' => $m->model,
            'label' => $m->label,
            'enabled' => $m->enabled,
            'available' => $m->available,
            'source' => $m->source,
            'customized' => $m->customized,
            'capabilities' => Capabilities::fromArray($m->capabilities)->toArray(),
            'contextWindow' => $m->context_window,
            'maxOutputTokens' => $m->max_output_tokens,
            'prices' => [
                'input' => $usd($m->input_per_mtok_micros),
                'cached_input' => $usd($m->cached_input_per_mtok_micros),
                'cache_write' => $usd($m->cache_write_per_mtok_micros),
                'output' => $usd($m->output_per_mtok_micros),
            ],
        ];
    }
}
