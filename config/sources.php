<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Source records (READ-ONLY integration)
    |--------------------------------------------------------------------------
    |
    | Laravel 2 monitors an existing table in the shared database. It never
    | writes to it, never crawls, and never manages source records - it
    | only reads rows whose validation status marks them as validated.
    |
    | EVERY value below is a mapping onto the real schema. Defaults are
    | common guesses; verify them with:
    |
    |     php artisan pipeline:inspect-db
    |
    */

    // Database connection (see config/database.php, "source").
    'connection' => env('PIPELINE_SOURCE_CONNECTION', 'source'),

    // REQUIRED: the actual table holding the source records.
    'table' => env('PIPELINE_SOURCE_TABLE', ''),

    // Primary key column of the source table (string values are supported).
    'id_column' => env('PIPELINE_SOURCE_ID_COLUMN', 'id'),

    // Validation status column and the value(s) that mean "validated".
    'status_column' => env('PIPELINE_SOURCE_STATUS_COLUMN', 'status'),
    'validated_status_values' => array_values(array_filter(array_map(
        'trim',
        explode(',', env('PIPELINE_SOURCE_VALIDATED_STATUSES', 'validated'))
    ))),

    // Optional column carrying a category / content type (e.g. "job_offer").
    // Used to select the applicable editorial configuration; empty = always
    // use the default editorial configuration.
    'category_column' => env('PIPELINE_SOURCE_CATEGORY_COLUMN', ''),

    // Maps canonical editorial placeholders ({{title}}, {{company}}, ...)
    // onto real source columns. Only mapped, non-null columns are exposed to
    // the editorial engine - the whole row is always kept in the run's
    // source_snapshot for traceability.
    'field_map' => [
        'title' => env('PIPELINE_FIELD_TITLE', 'title'),
        'company' => env('PIPELINE_FIELD_COMPANY', 'company'),
        'location' => env('PIPELINE_FIELD_LOCATION', 'location'),
        'contract_type' => env('PIPELINE_FIELD_CONTRACT_TYPE', 'contract_type'),
        'salary' => env('PIPELINE_FIELD_SALARY', 'salary'),
        'description' => env('PIPELINE_FIELD_DESCRIPTION', 'description'),
        'requirements' => env('PIPELINE_FIELD_REQUIREMENTS', 'requirements'),
        'benefits' => env('PIPELINE_FIELD_BENEFITS', 'benefits'),
        'category' => env('PIPELINE_FIELD_CATEGORY', 'category'),
        'url' => env('PIPELINE_FIELD_URL', 'url'),
    ],

    // New-to-old ordering of candidates; the reader samples the most recent
    // validated rows and keeps the ones never processed before.
    'oldest_first' => false,

    /*
    |--------------------------------------------------------------------------
    | Sélection quotidienne (écrite par L4, LECTURE SEULE ici)
    |--------------------------------------------------------------------------
    |
    | En mode sélection, L2 ne traite plus toutes les offres validées : il
    | ne crée que les runs du jour choisis par L4 (une offre par chaîne),
    | ce qui garantit une vidéo par chaîne et par jour.
    |
    */
    'selection' => [
        'enabled' => env('PIPELINE_SELECTION_ENABLED', true),
        'table' => env('PIPELINE_SELECTION_TABLE', 'l4_daily_selections'),
        'timezone' => env('PIPELINE_SELECTION_TIMEZONE', 'Africa/Casablanca'),

        /*
         * L4 garde son rôle : il choisit et upload 2 vidéos par jour (1 fr,
         * 1 ar). Le générateur, lui, ne doit jamais s'arrêter faute de
         * sélection du jour : dès qu'aucun run n'a de job en vol, le scan
         * prend UNE offre validée jamais traitée (ses 2 variantes), jamais
         * un lot de batch_size. Le worker L3 unique sérialise ensuite la
         * synthèse, une vidéo après l'autre.
         */
        'continuous_intake' => env('PIPELINE_CONTINUOUS_INTAKE', true),

        /*
         * Anti-doublon « repost » : Rekrute republie la même annonce sous un
         * nouvel id (Foundever Casablanca #407, #588, #835, #860…). Sans ce
         * filtre, chaque republication produisait une vidéo quasi identique.
         *
         * Deux règles complémentaires, par variante (chaîne fr/ar) :
         *  1. repost : même entreprise + ville + contrat + famille de métier
         *     ET titres quasi identiques (le titre seul ne suffit pas, le
         *     détail seul est trop large : CRIT publie plusieurs métiers
         *     distincts dans la même famille) ;
         *  2. repos éditorial : une même entreprise/ville n'est plus publiée
         *     pendant `company_cooldown_days`, ce qui évite les séries
         *     « Foundever, Foundever, Foundever ».
         *
         * Inactif si l'entreprise ou la ville manque : aucune offre légitime
         * n'est jamais bloquée faute de donnée.
         */
        'duplicate_guard' => env('PIPELINE_DUPLICATE_GUARD', true),
        'duplicate_window_days' => env('PIPELINE_DUPLICATE_WINDOW_DAYS', 21),
        'duplicate_title_overlap' => env('PIPELINE_DUPLICATE_TITLE_OVERLAP', 0.45),
        'company_cooldown_days' => env('PIPELINE_COMPANY_COOLDOWN_DAYS', 3),
        // Candidats examinés pour trouver une offre réellement nouvelle.
        'duplicate_probe' => env('PIPELINE_DUPLICATE_PROBE', 15),
    ],

];
