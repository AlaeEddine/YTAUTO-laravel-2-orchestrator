<?php

namespace App\Services\Editorial;

use App\Models\EditorialConfig;
use RuntimeException;

/**
 * Resolves the effective prompt template for an editorial configuration:
 * the inline `template` column first (dashboard-editable), then the file
 * named by `template_file`, then the default file. Templates live OUTSIDE
 * the application code so editorial content can evolve without deployments.
 */
class TemplateLoader
{
    public function load(EditorialConfig $config): string
    {
        $inline = trim((string) ($config->template ?? ''));

        if ($inline !== '') {
            return $inline;
        }

        $file = trim((string) ($config->template_file ?? ''));

        if ($file === '') {
            $file = (string) config('editorial.default_template_file', 'job_offer_fr_v1.txt');
        }

        $path = rtrim((string) config('editorial.templates_path'), '/').'/'.$file;

        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Editorial template file not found or not readable: '.$path);
        }

        $content = (string) file_get_contents($path);

        // Editors saving in ANSI/Windows-1252 would break é, è, à in the prompt.
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        if (trim($content) === '') {
            throw new RuntimeException('Editorial template file is empty: '.$path);
        }

        return $content;
    }

    /** List the template files shipped in resources/editorial-templates. */
    public function listFiles(): array
    {
        $dir = (string) config('editorial.templates_path');

        if (! is_dir($dir)) {
            return [];
        }

        $files = array_values(array_filter(
            scandir($dir) ?: [],
            static fn ($name) => str_ends_with($name, '.txt')
        ));

        sort($files);

        return $files;
    }
}
