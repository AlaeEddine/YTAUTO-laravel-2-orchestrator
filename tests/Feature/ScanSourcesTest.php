<?php

namespace Tests\Feature;

use App\Contracts\SourceReader;
use App\Jobs\GenerateScriptJob;
use App\Jobs\ScanSourcesJob;
use App\Models\PipelineRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Scan behaviour against a real (test) source table: detection of new
 * validated records, duplicate prevention, and pausing.
 */
class ScanSourcesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Point the reader at a simulated "existing" source table.
        config([
            'sources.connection' => 'sqlite',
            'sources.table' => 'source_records',
            'sources.id_column' => 'id',
            'sources.status_column' => 'status',
            'sources.validated_status_values' => ['validated'],
            'sources.field_map' => [
                'title' => 'title',
                'company' => 'company',
                'description' => 'description',
            ],
        ]);

        if (! Schema::hasTable('source_records')) {
            Schema::create('source_records', function ($table) {
                $table->id();
                $table->string('title');
                $table->string('company');
                $table->text('description')->nullable();
                $table->string('status');
                $table->timestamps();
            });
        }

        // Au moins une config éditoriale active : sans elle, le scan ne
        // crée aucun run (une offre n'est traitée que si une variante
        // éditoriale existe pour la traiter).
        $this->seed(\Database\Seeders\DefaultsSeeder::class);

        // Queue SYNC en test : sans fake, GenerateScriptJob partirait en
        // inline et échouerait (aucun LLM configuré ici). Ce test vérifie
        // le SCAN, pas la génération.
        Bus::fake(GenerateScriptJob::class);
    }

    private function insertSource(array $overrides = []): int
    {
        return \DB::table('source_records')->insertGetId(array_merge([
            'title' => 'Developpeur Laravel a Paris',
            'company' => 'ACME',
            'description' => 'Description du poste.',
            'status' => 'validated',
        ], $overrides));
    }

    public function test_scan_creates_a_run_for_each_new_validated_record(): void
    {
        $this->insertSource();
        $this->insertSource(['title' => 'Poste 2']);

        (new ScanSourcesJob(force: true, legacy: true))->handle();

        // Deux configs éditoriales actives (FR + AR) => deux vidéos par offre.
        $this->assertSame(4, PipelineRun::count());
        $this->assertSame(2, PipelineRun::where('variant', 'fr')->count());
        $this->assertSame(2, PipelineRun::where('variant', 'ar')->count());
        $this->assertSame(4, PipelineRun::where('status', 'new')->count());
    }

    public function test_the_same_record_is_never_processed_twice(): void
    {
        $id = $this->insertSource();

        (new ScanSourcesJob(force: true, legacy: true))->handle();
        (new ScanSourcesJob(force: true, legacy: true))->handle();

        $this->assertSame(2, PipelineRun::count());
        $this->assertSame(2, PipelineRun::where('source_id', (string) $id)->count());
    }

    public function test_records_without_validated_status_are_ignored(): void
    {
        $this->insertSource(['status' => 'pending']);
        $this->insertSource(['status' => 'rejected']);

        (new ScanSourcesJob(force: true, legacy: true))->handle();

        $this->assertSame(0, PipelineRun::count());
    }

    public function test_paused_automatic_processing_scans_nothing_unless_forced(): void
    {
        $this->insertSource();

        \App\Models\ProcessingSetting::current()->forceFill(['auto_enabled' => false])->save();

        (new ScanSourcesJob(force: false, legacy: true))->handle();

        $this->assertSame(0, PipelineRun::count());

        (new ScanSourcesJob(force: true, legacy: true))->handle();

        $this->assertSame(2, PipelineRun::count());
    }

    public function test_selection_mode_starts_one_offer_when_nothing_is_in_flight(): void
    {
        $this->insertSource();
        $this->insertSource(['title' => 'Poste 2']);

        // No L4 selection for today, no legacy flag: the generator must not
        // stop. It takes exactly ONE offer (both language variants).
        (new ScanSourcesJob(force: true))->handle();

        $this->assertSame(2, PipelineRun::count());
        $this->assertSame(1, PipelineRun::distinct('source_id')->count('source_id'));
        Bus::assertDispatched(GenerateScriptJob::class, 2);
    }

    public function test_no_second_offer_while_one_is_in_flight(): void
    {
        $this->insertSource();
        (new ScanSourcesJob(force: true))->handle();

        $this->insertSource(['title' => 'Poste 2']);
        (new ScanSourcesJob(force: true))->handle();

        $this->assertSame(2, PipelineRun::count());
        Bus::assertDispatched(GenerateScriptJob::class, 2);
    }

    public function test_a_new_run_without_token_still_blocks_a_second_offer(): void
    {
        // A `new` run owns queued generation jobs even before it receives a
        // token. Counting only token holders caused two offers to be started
        // back-to-back when the watchdog had not dispatched the first one yet.
        PipelineRun::create([
            'source_id' => '111111',
            'source_table' => 'source_records',
            'source_fingerprint' => 'old',
            'source_snapshot' => [],
            'status' => 'new',
            'variant' => 'fr',
        ]);

        $this->insertSource();
        (new ScanSourcesJob(force: true))->handle();

        $this->assertSame(0, PipelineRun::where('intake_mode', 'continuous')->count());
        $this->assertSame(1, PipelineRun::count());
        Bus::assertNotDispatched(GenerateScriptJob::class);
    }

    public function test_next_offer_starts_after_the_previous_one_completes(): void
    {
        $this->insertSource();
        (new ScanSourcesJob(force: true))->handle();

        // The two runs of the first offer are finished and released.
        \DB::table('pipeline_runs')->update([
            'status' => 'completed',
            'active_token' => null,
            'active_step' => null,
        ]);

        $this->insertSource(['title' => 'Poste 2']);
        (new ScanSourcesJob(force: true))->handle();

        $this->assertSame(4, PipelineRun::count());
        $this->assertSame(2, PipelineRun::distinct('source_id')->count('source_id'));
        Bus::assertDispatched(GenerateScriptJob::class, 4);
    }

    public function test_continuous_runs_are_flagged_and_survive_the_l4_guard(): void
    {
        $this->insertSource();
        (new ScanSourcesJob(force: true))->handle();

        $run = PipelineRun::firstOrFail();
        $this->assertSame('continuous', $run->intake_mode);

        // Even with a different offer selected today for this channel, a
        // continuous run must not be cancelled: L4 owns uploads, the
        // generator owns the backlog.
        if (! \Illuminate\Support\Facades\Schema::hasTable('l4_daily_selections')) {
            \Illuminate\Support\Facades\Schema::create('l4_daily_selections', function ($table) {
                $table->id();
                $table->date('selection_date');
                $table->string('channel_code');
                $table->bigInteger('offer_id');
                $table->string('status')->default('selected');
                $table->timestamps();
            });
        }
        \DB::table('l4_daily_selections')->insert([
            'selection_date' => now()->toDateString(),
            'channel_code' => 'fr',
            'offer_id' => 999999,
            'status' => 'selected',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $job = new \App\Jobs\GenerateScriptJob($run->id, null, null, (string) $run->active_token);
        $method = new \ReflectionMethod($job, 'supersededBySelection');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke($job, $run));
    }

    public function test_stale_token_on_a_cancelled_run_does_not_block_intake(): void
    {
        $this->insertSource(['status' => 'validated']);

        // Previous bug: a cancelled run kept its token, so no later offer
        // could ever be started.
        PipelineRun::create([
            'source_id' => '777777',
            'source_table' => 'source_records',
            'source_fingerprint' => 'old',
            'source_snapshot' => [],
            'status' => 'cancelled',
            'variant' => 'fr',
            'active_token' => 'stale-token',
            'active_step' => 'generate_script',
        ]);

        (new ScanSourcesJob(force: true))->handle();

        $this->assertSame(2, PipelineRun::where('status', 'new')->count());
    }

    public function test_continuous_intake_can_be_disabled(): void
    {
        config(['sources.selection.continuous_intake' => false]);
        $this->insertSource();

        (new ScanSourcesJob(force: true))->handle();

        $this->assertSame(0, PipelineRun::count());
    }

    public function test_seeder_provides_both_language_variants_and_a_realistic_poll_window(): void
    {
        $this->assertSame(
            ['ar', 'fr'],
            \App\Models\EditorialConfig::where('is_active', true)->orderBy('language')->pluck('language')->all()
        );
        $this->assertSame('arab1_ref', \App\Models\EditorialConfig::where('language', 'ar')->firstOrFail()->narration_voice);
        $this->assertSame(780, (int) \App\Models\ProcessingSetting::current()->max_poll_minutes);
    }

    public function test_seeder_enables_factual_validation_rules_for_both_languages(): void
    {
        foreach (['fr', 'ar'] as $language) {
            $rules = \App\Models\EditorialConfig::where('language', $language)->firstOrFail()->effectiveValidationRules();

            $this->assertNotEmpty($rules['required_facts'], $language.' doit exiger le salaire dans le script.');
            $this->assertNotEmpty($rules['forbidden_unless_in_source'], $language.' doit interdire les faits non présents dans la source.');
            $this->assertGreaterThan(300, $rules['min_words'], $language.' doit garder sa cible de mots longue.');
        }
    }

    public function test_unconfigured_source_records_an_honest_skip(): void
    {
        config(['sources.table' => '']);

        (new ScanSourcesJob(force: true, legacy: true))->handle();

        $this->assertSame(0, PipelineRun::count());
        $this->assertFalse((bool) \App\Models\ProcessingSetting::current()->last_scan_result['ok']);
        $this->assertSame('source not configured', \App\Models\ProcessingSetting::current()->last_scan_result['error']);
    }
}
