<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Llm\Models\LlmCall;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class PanelController
{
    /** /painel: abre o primeiro tenant acessível. */
    public function index(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenant = $user->accessibleTenants()->first();

        return $tenant !== null
            ? redirect()->route('panel.dashboard', ['tenant' => $tenant->slug])
            : Inertia::render('NoTenant');
    }

    public function dashboard(): Response
    {
        $cost = fn (int $days) => (int) LlmCall::query()->where('created_at', '>=', now()->subDays($days))->sum('cost_micros');
        $since = now()->subDay();

        return Inertia::render('Dashboard', [
            'stats' => [
                'activeConversations' => Conversation::query()->whereIn('status', [ConversationStatus::EmAndamento, ConversationStatus::AguardandoCliente])
                    ->where('last_inbound_at', '>=', $since)->count(),
                'executions24h' => Execution::query()->where('started_at', '>=', $since)->where('dry_run', false)->count(),
                'failed24h' => Execution::query()->where('started_at', '>=', $since)->where('dry_run', false)->where('status', Execution::FAILED)->count(),
                'deadDeliveries' => Delivery::query()->where('status', DeliveryStatus::Dead)->count(),
                'cost1d' => $cost(1),
                'cost7d' => $cost(7),
                'cost30d' => $cost(30),
            ],
            'setup' => [
                'providers' => ProviderConnection::query()->exists(),
                'agents' => Agent::query()->active()->whereNotNull('published_version_id')->exists(),
                'workflow' => Workflow::query()->where('active', true)->exists(),
            ],
            'agents' => Agent::query()->active()->orderByDesc('favorite')->orderBy('name')->limit(8)->get()->map(fn (Agent $a) => [
                'id' => $a->id, 'name' => $a->name, 'key' => $a->key, 'shape' => $a->avatar_shape, 'color' => $a->avatar_color, 'role' => $a->role,
            ])->values(),
        ]);
    }
}
