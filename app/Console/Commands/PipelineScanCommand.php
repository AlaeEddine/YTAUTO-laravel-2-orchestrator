<?php

namespace App\Console\Commands;

use App\Jobs\ScanSourcesJob;
use App\Models\ProcessingSetting;
use Illuminate\Console\Command;

class PipelineScanCommand extends Command
{
    protected $signature = 'pipeline:scan
        {--force : Scan now, ignoring the auto-enabled switch and the frequency throttle}
        {--legacy : Traiter TOUTES les offres validées (au lieu de la sélection L4 du jour) — déconseillé}';

    protected $description = 'Process L4 daily selection (or all validated records with --legacy) and create pipeline runs';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $legacy = (bool) $this->option('legacy');

        if (! $force) {
            $settings = ProcessingSetting::current();

            if (! $settings->auto_enabled) {
                $this->info('Automatic processing is paused (dashboard -> Settings). Use --force to scan anyway.');

                return self::SUCCESS;
            }
        }

        $this->info('Dispatching source scan'.($force ? ' (forced)' : '').($legacy ? ' (legacy: all validated)' : ' (L4 daily selection)').'...');

        dispatch(new ScanSourcesJob($force, $legacy));

        // In sync mode (e.g. local smoke tests) the job already ran inline.
        if (config('queue.default') === 'sync') {
            $result = ProcessingSetting::current()->last_scan_result;
            $this->line('Scan result: '.json_encode($result));
        }

        return self::SUCCESS;
    }
}
