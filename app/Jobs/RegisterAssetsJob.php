<?php

namespace App\Jobs;

use App\Enums\PipelineStatus;
use App\Models\NarrationAsset;
use App\Models\NarrationSubmission;
use App\Models\PipelineEvent;
use App\Models\PipelineRun;
use App\Services\Pipeline\PipelineDispatcher;
use App\Services\Pipeline\PipelineOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * Final step: fetch the finished narration (audio bytes + narration
 * metadata) from the module, store the audio on the configured disk under
 * a run-scoped path, register the asset, and mark the pipeline complete.
 */
class RegisterAssetsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly int $runId,
        public readonly int $submissionId,
        public readonly ?string $token = null,
    ) {}

    public function handle(\App\Contracts\NarrationGateway $gateway): void
    {
        $run = PipelineRun::lockForUpdate()->find($this->runId);

        if ($run === null || $run->status === PipelineStatus::Completed) {
            return;
        }

        if (! PipelineDispatcher::owns($run, $this->token)) {
            return;
        }

        $submission = NarrationSubmission::where('run_id', $run->id)->find($this->submissionId);

        if ($submission === null || $submission->external_id === null) {
            PipelineOrchestrator::markFailed($run, 'register_assets', 'Submission not found (id '.$this->submissionId.').');

            return;
        }

        PipelineOrchestrator::markRegisteringAssets($run);

        // Idempotent registration: a retry must not duplicate the asset.
        $existingAudio = NarrationAsset::where('run_id', $run->id)->where('kind', 'audio')->first();

        try {
            $result = $gateway->fetch($submission->external_id);
        } catch (\App\Integration\Exceptions\NarrationIntegrationException $e) {
            PipelineOrchestrator::markFailed($run, 'register_assets', $e->getMessage(), ['external_id' => $submission->external_id]);
            PipelineDispatcher::release($run, $this->token);

            return;
        } catch (\Throwable $e) {
            PipelineOrchestrator::markFailed($run, 'register_assets', 'Unexpected fetch failure: '.$e->getMessage());
            PipelineDispatcher::release($run, $this->token);

            return;
        }

        if (! $result->hasAudio()) {
            PipelineOrchestrator::markFailed($run, 'register_assets', 'The narration module reported completion but returned no audio.', ['external_id' => $submission->external_id]);
            PipelineDispatcher::release($run, $this->token);

            return;
        }

        $disk = (string) config('narration.storage_disk', 'local');
        $prefix = trim((string) config('narration.storage_path_prefix', 'narrations'), '/');
        $extension = $this->audioExtension((string) $result->mimeType);
        $path = $prefix.'/run-'.$run->id.'/audio-'.$submission->id.$extension;

        if ($existingAudio === null || ! Storage::disk($disk)->exists($path)) {
            Storage::disk($disk)->put($path, $result->audio);
        }

        $metadata = array_merge((array) $submission->status_payload, (array) $result->metadata);

        NarrationAsset::updateOrCreate(
            [
                'run_id' => $run->id,
                'kind' => 'audio',
            ],
            [
                'submission_id' => $submission->id,
                'disk' => $disk,
                'path' => $path,
                'original_url' => $result->audioUrl,
                'mime_type' => $result->mimeType ?: 'audio/mpeg',
                'size_bytes' => strlen((string) $result->audio),
                'metadata' => $metadata,
                'registered_at' => now(),
            ]
        );

        PipelineEvent::log($run->id, 'register_assets', 'registered', 'Audio registered at '.$path.' ('.strlen((string) $result->audio).' bytes).');

        if ($result->hasVideo()) {
            $videoPath = $prefix.'/run-'.$run->id.'/video-'.$submission->id.'.mp4';

            if (! Storage::disk($disk)->exists($videoPath)) {
                Storage::disk($disk)->put($videoPath, $result->video);
            }

            NarrationAsset::updateOrCreate(
                [
                    'run_id' => $run->id,
                    'kind' => 'video',
                ],
                [
                    'submission_id' => $submission->id,
                    'disk' => $disk,
                    'path' => $videoPath,
                    'original_url' => null,
                    'mime_type' => $result->videoMimeType ?: 'video/mp4',
                    'size_bytes' => strlen((string) $result->video),
                    'metadata' => ['source' => 'l3-video-renderer'],
                    'registered_at' => now(),
                ]
            );

            PipelineEvent::log($run->id, 'register_assets', 'registered', 'MP4 registered at '.$videoPath.' ('.strlen((string) $result->video).' bytes).');
        }

        PipelineOrchestrator::markCompleted($run);
        PipelineDispatcher::release($run, $this->token);
    }

    private function audioExtension(string $mimeType): string
    {
        return match (true) {
            str_contains($mimeType, 'wav') => '.wav',
            str_contains($mimeType, 'ogg') => '.ogg',
            str_contains($mimeType, 'mp4') || str_contains($mimeType, 'aac') => '.m4a',
            default => '.mp3',
        };
    }

    public function failed(\Throwable $e): void
    {
        $run = PipelineRun::find($this->runId);

        if ($run !== null) {
            PipelineOrchestrator::markFailed($run, 'register_assets', 'Job crashed: '.$e->getMessage());
            PipelineDispatcher::release($run, $this->token);
        }
    }
}
