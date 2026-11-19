<?php

namespace App\Filament\Widgets;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Panel\PanelFormat;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Visão rápida do tenant: atendimento e custos (§13, §15). */
class OperationStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $pollingInterval = '30s';

    protected function getStats(): array
    {
        $cost = fn (int $days) => (int) LlmCall::query()->where('created_at', '>=', now()->subDays($days))->sum('cost_micros');
        $active = Conversation::query()->whereIn('status', [ConversationStatus::EmAndamento, ConversationStatus::AguardandoCliente])
            ->where('last_inbound_at', '>=', now()->subDay())->count();

        return [
            Stat::make('Conversas ativas (24 h)', (string) $active),
            Stat::make('Com atendente humano', (string) Conversation::query()->where('status', ConversationStatus::Humano)->count())
                ->color('warning'),
            Stat::make('Entregas mortas', (string) Delivery::query()->where('status', DeliveryStatus::Dead)->count())
                ->color('danger')->description('reenvie em Operação → Entregas'),
            Stat::make('Custo 24 h', PanelFormat::cost($cost(1))),
            Stat::make('Custo 7 dias', PanelFormat::cost($cost(7))),
            Stat::make('Custo 30 dias', PanelFormat::cost($cost(30)))
                ->description('chamadas sem preço cadastrado não entram'),
        ];
    }
}
