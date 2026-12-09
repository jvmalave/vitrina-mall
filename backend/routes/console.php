<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Planificador de Tareas (Laravel 11 Scheduler) - Ecosistema Vitrina Mall
|--------------------------------------------------------------------------
| Sincronización automática de la Tasa Oficial BCV (USD/Bs.) respetando
| la zona horaria bancaria de Venezuela (America/Caracas / GMT-4).
| Se programa en ventanas de cierre cambiario (16:15, 17:15, 18:15) y
| respaldo matutino (08:05) de lunes a viernes.
*/
Schedule::command('bcv:sync-rate')
    ->timezone('America/Caracas')
    ->weekdays()
    ->at('08:05')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/bcv-sync.log'));

Schedule::command('bcv:sync-rate')
    ->timezone('America/Caracas')
    ->weekdays()
    ->at('16:15')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/bcv-sync.log'));

Schedule::command('bcv:sync-rate')
    ->timezone('America/Caracas')
    ->weekdays()
    ->at('17:15')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/bcv-sync.log'));

Schedule::command('bcv:sync-rate')
    ->timezone('America/Caracas')
    ->weekdays()
    ->at('18:15')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/bcv-sync.log'));

Schedule::command('credits:send-reminders')
    ->timezone('America/Caracas')
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/credit-reminders.log'));
