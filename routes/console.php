<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console routes
|--------------------------------------------------------------------------
|
| The pipeline is driven by two scheduled entry points:
|
|  1. pipeline:scan  - dispatched every minute; the job itself throttles
|                      to the configured frequency and respects the
|                      auto-processing toggle stored in the settings table.
|  2. pipeline:watchdog - requeues runs whose in-flight step stalled
|                      (e.g. a worker died mid-step).
|
| Both can also be triggered manually: `php artisan pipeline:scan --force`.
|
*/

// Une seule vague par jour, apres la selection L4 de 04:00 (Casa) :
// 4 videos (2 offres x FR/AR) generatees a 05:00, pas de boucle continue.
Schedule::command('pipeline:scan')
    ->dailyAt('05:00')
    ->timezone('Africa/Casablanca')
    ->withoutOverlapping();
Schedule::command('pipeline:watchdog')->everyFiveMinutes()->withoutOverlapping();

// Consommateur L6 : lecture seule, desactive par defaut. Aucune decision
// automatique n'est prise ici : le pull ne fait qu'enregistrer et decider
// explicitement via `l6:recommendations --accept/--reject`.
Schedule::command('l6:recommendations --pull')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => (bool) config('l6_integration.enabled'));
