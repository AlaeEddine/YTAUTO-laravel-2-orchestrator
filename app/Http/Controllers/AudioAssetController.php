<?php

namespace App\Http\Controllers;

use App\Models\NarrationAsset;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * Streams registered narration audio from the private storage disk to
 * the dashboard's inline player. Assets are never publicly linked.
 */
class AudioAssetController extends Controller
{
    public function stream(NarrationAsset $asset): Response
    {
        abort_unless(Storage::disk($asset->disk)->exists($asset->path), 404, 'Audio file missing on disk.');

        $content = (string) Storage::disk($asset->disk)->get($asset->path);

        return response($content, 200, [
            'Content-Type' => $asset->mime_type ?: 'audio/mpeg',
            'Content-Length' => strlen($content),
            'Content-Disposition' => 'inline; filename="narration-run-'.$asset->run_id.'.'.$this->extension($asset->path).'"',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function extension(string $path): string
    {
        $ext = pathinfo($path, PATHINFO_EXTENSION);

        return $ext !== '' ? $ext : 'mp3';
    }
}
