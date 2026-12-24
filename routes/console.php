<?php

use App\Console\SchedulerHeartbeat;
use Illuminate\Support\Facades\Schedule;

// Redes de segurança da fila (ARCHITECTURE §6.3).
Schedule::command('ane:sweep-turns')->everyMinute()->withoutOverlapping();
Schedule::command('ane:sweep-deliveries')->everyMinute()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::command('ane:sweep-media')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ane:gestao:relatorios')->hourly()->withoutOverlapping();
Schedule::command('ane:sweep-bitrix')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ane:follow-up')->everyTenMinutes()->withoutOverlapping();
Schedule::command('ane:equipe:reunioes')->everyMinute()->withoutOverlapping(10);
Schedule::command('ane:purge-media')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('ane:purge-webhook-receipts')->dailyAt('03:45')->withoutOverlapping();

// Batimento para o /api/health (scheduler parado = sweepers e expurgo parados).
Schedule::call(fn () => SchedulerHeartbeat::beat())->everyMinute()->name('ane:heartbeat');
