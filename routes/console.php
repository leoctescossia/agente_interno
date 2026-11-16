<?php

use Illuminate\Support\Facades\Schedule;

// Redes de segurança da fila (ARCHITECTURE §6.3).
Schedule::command('ane:sweep-turns')->everyMinute()->withoutOverlapping();
Schedule::command('ane:sweep-deliveries')->everyMinute()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::command('ane:sweep-media')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ane:purge-media')->dailyAt('03:30')->withoutOverlapping();
