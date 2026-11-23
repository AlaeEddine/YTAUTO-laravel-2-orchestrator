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

Schedule::command('pipeline:scan')->everyMinute()->withoutOverlapping();
Schedule::command('pipeline:watchdog')->everyFiveMinutes()->withoutOverlapping();
