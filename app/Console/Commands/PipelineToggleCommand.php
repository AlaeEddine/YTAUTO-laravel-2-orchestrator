<?php

namespace App\Console\Commands;

use App\Models\ProcessingSetting;
use Illuminate\Console\Command;

class PipelineToggleCommand extends Command
{
    protected $signature = 'pipeline:toggle {--resume : Resume automatic processing} {--pause : Pause automatic processing}';

    protected $description = 'Pause or resume the automated pipeline (same switch as the dashboard)';

    public function handle(): int
    {
        $settings = ProcessingSetting::current();

        if ($this->option('pause')) {
            $settings->forceFill(['auto_enabled' => false])->save();
            $this->info('Automatic processing PAUSED. Manual triggers still work (`pipeline:scan --force`).');

            return self::SUCCESS;
        }

        if ($this->option('resume')) {
            $settings->forceFill(['auto_enabled' => true])->save();
            $this->info('Automatic processing RESUMED (every '.$settings->frequency_minutes.' minutes).');

            return self::SUCCESS;
        }

        $this->line('Automatic processing is '.($settings->auto_enabled ? 'ENABLED' : 'PAUSED').'.');
        $this->line('Use --pause or --resume.');

        return self::SUCCESS;
    }
}
