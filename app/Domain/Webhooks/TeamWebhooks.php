<?php

namespace App\Domain\Webhooks;

use App\Domain\Ai\Team\Team;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Tenancy\ApiKeys;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\Models\TeamWebhook;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Configuração dos webhooks das equipes (D-157): criar, ligar, escolher o fluxo e trocar o endereço. */
final class TeamWebhooks
{
    public function __construct(private readonly ApiKeys $keys, private readonly TenantContext $tenants) {}

    /**
     * Fluxos publicados em que trabalha algum atendente da equipe.
     *
     * @return Collection<int, Workflow>
     */
    public function workflowsFor(Team $team): Collection
    {
        $agents = array_map(strval(...), $team->agents->keys()->all());

        return Workflow::query()->whereNull('archived_at')->whereNotNull('published_version_id')->with('publishedVersion')
            ->orderByDesc('active')->orderBy('name')->get()
            ->filter(fn (Workflow $w) => array_intersect($w->publishedVersion?->toGraph()->agentIds() ?? [], $agents) !== [])->values();
    }

    /**
     * @param  array{enabled?: bool, workflow_id?: string, wait_s?: int, meta_token?: string|null, send_images?: bool, outbound_log_url?: string|null, outbound_sent_by?: string, distribution_enabled?: bool, distribution_paused?: list<string>, distribution_window_h?: int}  $data
     *
     * @throws InvalidArgumentException com a explicação para quem está no painel
     */
    public function save(Team $team, array $data): TeamWebhook
    {
        $options = $this->workflowsFor($team);
        if (isset($data['workflow_id']) && ! $options->contains('id', $data['workflow_id'])) {
            throw new InvalidArgumentException('Escolha um fluxo publicado que tenha um atendente desta equipe.');
        }

        return DB::transaction(function () use ($team, $data, $options): TeamWebhook {
            $webhook = TeamWebhook::query()->where('supervisor_id', $team->id())->lockForUpdate()->first() ?? $this->create($team);
            $webhook->fill($data);
            if ($webhook->enabled && ! $options->contains('id', $webhook->workflow_id)) {
                if ($options->count() !== 1) {
                    throw new InvalidArgumentException($options->isEmpty()
                        ? 'Nenhum fluxo publicado tem um atendente desta equipe. Publique um fluxo antes de ligar o webhook.'
                        : 'Escolha o fluxo que atende esta equipe antes de ligar o webhook.');
                }
                $webhook->workflow_id = $options->firstOrFail()->id;
            }
            $webhook->save();

            return $webhook;
        });
    }

    /** Endereço novo: o anterior para de funcionar na hora. */
    public function rotate(TeamWebhook $webhook): void
    {
        $webhook->forceFill(self::token())->save();
    }

    /** Busca pelo segredo do endereço, em qualquer tenant (a requisição ainda não tem um). */
    public function findByToken(string $token): ?TeamWebhook
    {
        return $this->tenants->runAsSystem(fn () => TeamWebhook::query()->with(['tenant', 'apiClient', 'workflow'])
            ->where('token_hash', hash('sha256', $token))->first());
    }

    private function create(Team $team): TeamWebhook
    {
        // Cliente de API interno: liga as conversas a este webhook. A chave dele não é guardada nem usada.
        $client = $this->keys->issue($this->tenants->tenant(), 'Webhook '.$team->name(), rateLimitPerMinute: (int) config('ane.webhook.rate_per_minute'))['client'];

        return TeamWebhook::create(['supervisor_id' => $team->id(), 'api_client_id' => $client->id, 'wait_s' => (int) config('ane.webhook.wait_s'), ...self::token()]);
    }

    /** @return array{token: string, token_hash: string} */
    private static function token(): array
    {
        $token = Str::random(48);

        return ['token' => $token, 'token_hash' => hash('sha256', $token)];
    }
}
