<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Editorial layer
    |--------------------------------------------------------------------------
    |
    | Editorial templates live outside the application code:
    |
    |  - Default prompt templates are plain text files in
    |    resources/editorial-templates/ (version them like code).
    |  - Each editorial configuration row can carry an inline `template`
    |    override edited directly from the dashboard, without deployments.
    |
    | The engine is category-agnostic: a template simply receives the
    | canonical source fields ({{title}}, {{company}}, ...) of whatever
    | record category it is processing. The initial seed config targets
    | French job-offer videos; any other category is a new template +
    | a new editorial configuration row.
    |
    */

    'templates_path' => resource_path('editorial-templates'),

    // Used when an editorial configuration has no template_file set.
    'default_template_file' => 'job_offer_fr_v1.txt',

    // Soft quality audit: one targeted repair round, never a failed run.
    'audit' => [
        'enabled' => (bool) env('EDITORIAL_AUDIT', true),
    ],

];
