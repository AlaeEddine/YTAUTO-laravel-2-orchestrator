<?php

return [

    /*
    |--------------------------------------------------------------------------
    | LLM layer
    |--------------------------------------------------------------------------
    |
    | Providers are configured in the llm_providers table (dashboard ->
    | LLM providers) so credentials, models and generation parameters can be
    | managed without touching code. The seeded default targets a local
    | llama.cpp server (llama-server); OpenAI-compatible cloud providers and
    | local Ollama daemons work out of the box through their drivers.
    |
    */

    // Fallback driver-level defaults (a provider row may override each).
    'defaults' => [
        'timeout_seconds' => 120,
        'max_attempts' => 3,
        // response_format {type: json_object} is sent when a structured
        // output is requested. Servers that reject the field can have it
        // disabled per provider via params.supports_response_format=false.
        'supports_response_format' => true,
    ],

    // Bounded attempts to repair an invalid structured JSON answer.
    'json_repair_max_attempts' => (int) env('LLM_JSON_REPAIR_MAX_ATTEMPTS', 1),

    // Backoff between LLM retries: attempt^2 * base seconds, capped.
    'backoff_base_seconds' => 5,
    'backoff_max_seconds' => 60,

    // Maximum seconds a single LLM HTTP request may run.
    'request_timeout_max' => 600,

];
