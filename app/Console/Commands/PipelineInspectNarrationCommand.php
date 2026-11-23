<?php

namespace App\Console\Commands;

use App\Contracts\NarrationGateway;
use App\Services\Llm\LlmManager;
use Illuminate\Console\Command;

/**
 * Pre-development inspection command (spec section 9): verify what the
 * Livliv narration module ACTUALLY exposes, using the values configured
 * in config/narration.php - and print a diff of the proposed contract
 * defaults so they can be aligned with reality before go-live.
 *
 *   php artisan pipeline:inspect-narration
 *   php artisan pipeline:inspect-narration --submit-test "Bonjour"
 */
class PipelineInspectNarrationCommand extends Command
{
    protected $signature = 'pipeline:inspect-narration {--submit-test= : Submit a real short test script to the module}';

    protected $description = 'Probe the Livliv narration module and verify the configured integration endpoints';

    public function handle(NarrationGateway $gateway): int
    {
        $this->line('Driver: '.config('narration.driver'));
        $this->line('Base URL: '.(config('narration.base_url') !== '' ? config('narration.base_url') : '(EMPTY - not configured)'));
        $this->line('Auth type: '.config('narration.auth.type'));
        $this->newLine();

        $probe = $gateway->probe();
        $this->line('Probe: '.($probe['reachable'] ? 'reachable' : 'unreachable').' ('.$probe['detail'].')');

        if (! $probe['reachable']) {
            $this->error('The narration module is not reachable. Set NARRATION_BASE_URL to the real module address.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('PROPOSED contract (verify each against the real module and adjust config/narration.php):');
        $this->table(['call', 'method', 'path', 'notes'], [
            ['submit', config('narration.submit.method'), (string) config('narration.submit.path'), 'body fields: '.implode(',', array_keys((array) config('narration.submit.body'))).' / id field: '.config('narration.submit.id_field')],
            ['status', 'GET', (string) config('narration.status.path'), 'status field: '.config('narration.status.status_field').' / completed: '.implode(',', config('narration.status.completed_values'))],
            ['audio', 'GET', (string) config('narration.result.audio.path'), 'or url field: '.(config('narration.result.audio.url_field') !== '' ? config('narration.result.audio.url_field') : '(not set)')],
        ]);

        $testScript = $this->option('submit-test');

        if (is_string($testScript) && $testScript !== '') {
            $this->newLine();
            $this->info('Submitting a real test narration...');

            try {
                $externalId = $gateway->submit($testScript, config('narration.language'), config('narration.voice') ?: null, ['title' => 'inspection test', 'source_ref' => 'pipeline:inspect-narration']);
                $this->info('Submit accepted, external id: '.$externalId);

                $this->line('Polling once after 5 seconds...');

                sleep(5);

                $status = $gateway->status($externalId);
                $this->line('Status: '.$status->rawStatus.' (mapped: '.$status->phase->value.')');

                if ($status->rawStatus !== '') {
                    $this->newLine();
                    $this->line('If this status value was mapped as "unknown", add it to');
                    $this->line('narration.status.completed_values / failed_values / generating_values.');
                }
            } catch (\Throwable $e) {
                $this->error('Submit/status failed: '.$e->getMessage());
                $this->newLine();
                $this->line('Adjust the submit path / body field names / id field in config/narration.php to the module\'s real interface and retry.');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
