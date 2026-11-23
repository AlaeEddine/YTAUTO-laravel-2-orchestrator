<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Livliv narration module integration (HTTP contract)
    |--------------------------------------------------------------------------
    |
    | Laravel 2 delegates ALL narration work (LLM text -> local TTS engines
    | (Realistic-Air FR / Habibi MAR AR, CLI) -> audio playback -> Livliv
    | lip synchronization) to the existing narration module. It never
    | re-implements TTS, avatars or lip-sync.
    |
    | The HTTP mapping below implements the contract documented in
    | docs/INTEGRATION_CONTRACT.md:
    |
    |   submit  : send the approved narration script
    |   status  : poll the narration job
    |   result  : fetch the audio + narration metadata
    |
    | IMPORTANT - the paths, payload field names, the external id field and
    | the status vocabulary below are PROPOSED defaults, NOT verified
    | endpoints. They could not be inspected from the development sandbox.
    | Before enabling the pipeline, run:
    |
    |     php artisan pipeline:inspect-narration
    |     php artisan pipeline:inspect-narration --submit-test
    |
    | against the real Livliv module and align the values with what it
    | actually exposes. When the base URL is empty, narration submissions
    | fail with an explicit "integration not configured" error - the
    | pipeline never fakes a successful narration.
    |
    */

    'driver' => env('NARRATION_DRIVER', 'http'),

    // REQUIRED before narration submissions can work.
    'base_url' => env('NARRATION_BASE_URL', ''),

    // Per-request HTTP timeout (seconds). Narration submissions are quick;
    // audio downloads may be larger, this value covers both.
    'timeout' => (int) env('NARRATION_TIMEOUT', 60),

    'auth' => [
        // none | bearer | basic | header
        'type' => env('NARRATION_AUTH_TYPE', 'none'),
        'token' => env('NARRATION_AUTH_TOKEN', ''),
        'username' => env('NARRATION_AUTH_USERNAME', ''),
        'password' => env('NARRATION_AUTH_PASSWORD', ''),
        // Used when type = "header".
        'header' => env('NARRATION_AUTH_HEADER', 'X-Auth-Token'),
    ],

    // ---- submit ----------------------------------------------------------
    'submit' => [
        'method' => 'POST',
        // Machine API exposed by the L3 narration manager (routes/web.php).
        'path' => env('NARRATION_SUBMIT_PATH', 'api/jobs'),
        // Dot-path inside the JSON response pointing at the narration job id.
        'id_field' => 'id',
        // JSON body template; {{placeholders}} are substituted per request.
        'body' => [
            'text' => '{{script}}',
            'language' => '{{language}}',
            'voice' => '{{voice}}',
            'title' => '{{title}}',
            'source_ref' => '{{source_ref}}',
            // L3 reads the character at top level, not inside meta.
            'avatar' => '{{avatar}}',
            // Structured facts used by the L3 video scene (company, city,
            // contract, salary, avatar...). JSON-encoded object.
            'meta' => '{{meta_json}}',
            // Payload v2: rendering and TTS intent. Empty values are ignored
            // by L3, which falls back to its own local configuration.
            'tts' => '{{tts}}',
            'engine' => '{{engine}}',
            'format' => '{{format}}',
            'profile' => '{{profile}}',
            'payload_version' => '{{payload_version}}',
        ],
        'headers' => [],
    ],

    // ---- status ----------------------------------------------------------
    'status' => [
        'method' => 'GET',
        'path' => env('NARRATION_STATUS_PATH', 'api/jobs/{id}'),
        'status_field' => 'status',
        // Vocabularies compared case-insensitively after trim.
        'completed_values' => ['completed', 'done', 'succeeded', 'finished'],
        'failed_values' => ['failed', 'error', 'errored'],
        'generating_values' => [
            'generating', 'processing', 'running', 'pending', 'queued',
            'synchronizing', 'rendering', 'in_progress',
        ],
    ],

    // ---- result ----------------------------------------------------------
    'result' => [
        'method' => 'GET',
        'metadata' => [
            // Endpoint returning narration metadata (duration, voice, lip
            // synchronization data, ...). Empty = reuse the status response.
            'path' => '',
        ],
        'audio' => [
            // Fixed route serving the audio binary.
            'path' => env('NARRATION_AUDIO_PATH', 'api/jobs/{id}/audio'),
            // OR dot-path to a downloadable audio URL inside the metadata
            // JSON (e.g. "audio_url"). Non-empty wins over the fixed route.
            'url_field' => '',
            // binary = the endpoint streams the audio file.
            'response' => 'binary',
        ],
        'video' => [
            // MP4 produced by the L3 renderer (empty = skip video assets).
            'path' => env('NARRATION_VIDEO_PATH', 'api/jobs/{id}/video'),
            'url_field' => '',
        ],
    ],

    // ---- narration parameters --------------------------------------------
    'language' => env('NARRATION_LANGUAGE', 'fr-FR'),
    'voice' => env('NARRATION_VOICE', ''),
    // Optional Livliv character id/package name; empty = first character.
    'avatar' => env('NARRATION_AVATAR', ''),

    // ---- payload v2 (rendering / TTS intent) -----------------------------
    // tts     : auto | realisticair | habibi
    //           auto (default) = L3 picks by language: fr -> realisticair
    //           (voice francais1), ar -> habibi (voice arab1_ref, MAR dialect).
    //           Seuls realisticair (FR) et habibi (AR) sont pris en charge par L3.
    // engine  : livliv | hyperframes
    // format  : 16:9 | 9:16 | 1:1
    'tts' => env('NARRATION_TTS', ''),
    'video_engine' => env('NARRATION_VIDEO_ENGINE', ''),
    'video_format' => env('NARRATION_VIDEO_FORMAT', ''),
    'creative_profile' => env('NARRATION_CREATIVE_PROFILE', ''),
    'payload_version' => env('NARRATION_PAYLOAD_VERSION', '2'),

    // ---- asset registration ----------------------------------------------
    'storage_disk' => env('NARRATION_STORAGE_DISK', 'local'),
    'storage_path_prefix' => env('NARRATION_STORAGE_PREFIX', 'narrations'),

    // ---- polling (seeds; runtime-tunable from the settings dashboard) -----
    'poll' => [
        'interval_seconds' => (int) env('NARRATION_POLL_INTERVAL', 15),
        'max_minutes' => (int) env('NARRATION_POLL_MAX_MINUTES', 780),
        // Consecutive connection errors tolerated while polling before the
        // run is failed (protects against transient network blips).
        'max_connection_errors' => (int) env('NARRATION_POLL_MAX_CONN_ERRORS', 10),
    ],

];
