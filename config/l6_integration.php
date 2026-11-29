<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Consommateur L6 (ADDITIF, desactive par defaut)
    |--------------------------------------------------------------------------
    | L2 peut lire le contrat L6 sans modifier le moteur editorial historique.
    | Aucune recommandation n'est appliquee du seul fait d'une reponse HTTP :
    | une decision explicite (accept) est requise avant injection.
    */
    'enabled' => (bool) env('L2_L6_INTEGRATION_ENABLED', false),

    // Meme avec le consommateur actif, aucune directive n'entre dans le
    // prompt tant que ce second drapeau n'est pas explicitement active.
    'editorial_injection_enabled' => (bool) env('L2_L6_EDITORIAL_INJECTION_ENABLED', false),

    'base_url' => rtrim((string) env('L6_BASE_URL', ''), '/'),
    'export_path' => '/api/v1/strategies',
    'feedback_path' => '/api/v1/strategies/feedback',

    'timeout_seconds' => max(1, min(120, (int) env('L2_L6_TIMEOUT_SECONDS', 5))),
    'retry' => max(0, min(3, (int) env('L2_L6_HTTP_RETRY', 1))),

    // Verification HMAC additive : memo algorithme que L6.
    'export_secret' => (string) env('L6_EXPORT_SECRET', ''),
    'feedback_secret' => (string) env('L6_FEEDBACK_SECRET', ''),
    'signature_ttl_seconds' => max(30, min(3600, (int) env('L2_L6_SIGNATURE_TTL_SECONDS', 300))),

    // Politique CONSOMMATEUR : la validite n'est pas un champ du contrat L6.
    'validity_minutes' => max(1, min(10080, (int) env('L2_L6_RECOMMENDATION_TTL_MINUTES', 1440))),
    'max_items' => max(1, min(500, (int) env('L2_L6_MAX_ITEMS', 200))),
    'max_body_kb' => 1024,

    'allowed_contracts' => ['ytautomation.l6.strategies/v1'],
    'allowed_statuses' => ['approved', 'applied'],
    'allowed_languages' => ['fr', 'ar'],

    // Seules ces familles peuvent influencer le moteur editorial L2.
    'allowed_strategies' => array_values(array_filter(array_map('trim', explode(
        ',',
        (string) env('L2_L6_ALLOWED_STRATEGIES', 'hook_max_duration,script_target_length,salary_position')
    )))),

    'actor' => (string) env('L2_L6_ACTOR', 'l2-consumer'),
];
