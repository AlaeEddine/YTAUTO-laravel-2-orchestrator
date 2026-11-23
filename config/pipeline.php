<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pipeline behaviour
    |--------------------------------------------------------------------------
    |
    | Runtime-tunable values are stored in the processing_settings table
    | (editable from the dashboard) and seeded from these defaults.
    |
    | admin_ips: optional comma-separated allowlist restricting dashboard
    | access. Empty = unrestricted (suitable behind an internal network or
    | a reverse proxy performing authentication).
    |
    */

    'auto_enabled' => env('PIPELINE_AUTO_ENABLED', true),

    // Watchdog recovery budget per run. Failed, cancelled and awaiting-review
    // runs are resumed automatically; a permanently broken offer stops after
    // this many attempts instead of looping forever. Two was too few for
    // CPU-bound TTS incidents and left runs stuck for hours.
    'auto_retry_max' => env('PIPELINE_AUTO_RETRY_MAX', 5),

    'admin_ips' => env('PIPELINE_ADMIN_IPS', ''),

    'defaults' => [

        // Scan frequency (minutes) when auto processing is enabled.
        'frequency_minutes' => 5,

        // Maximum source records converted into pipeline runs per scan.
        'batch_size' => 20,

        // When true, every validated script waits in "awaiting review"
        // before narration. Off by default: the pipeline runs unattended.
        'review_required' => false,

        // Controlled retry limits per pipeline step. An Arabic script can
        // need several LLM repairs before every editorial rule passes.
        'script_max_attempts' => 5,
        'narration_submit_max_attempts' => 3,

        // Narration polling. TTS runs on CPU: a 4-minute narration takes
        // several hours. L3 allows 12 h, so L2 must not abandon at 60 min.
        'poll_interval_seconds' => 15,
        'max_poll_minutes' => 780,

        // A run whose in-flight step has not updated for this long is
        // considered stalled and requeued by the watchdog.
        'stall_minutes' => 30,

    ],

];
