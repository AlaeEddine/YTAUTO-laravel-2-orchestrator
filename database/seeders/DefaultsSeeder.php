<?php

namespace Database\Seeders;

use App\Models\EditorialConfig;
use App\Models\LlmProvider;
use App\Models\ProcessingSetting;
use Illuminate\Database\Seeder;

class DefaultsSeeder extends Seeder
{
    /**
     * Initial runtime configuration, per the project brief:
     * job-offer videos in French, llama.cpp as the default LLM,
     * automatic end-to-end processing.
     *
     * The editorial template itself ships as a FILE
     * (resources/editorial-templates/job_offer_fr_v1.txt) so it can be
     * versioned and edited without touching application code.
     */
    public function run(): void
    {
        // ---- processing settings -------------------------------------
        ProcessingSetting::firstOrCreate(
            ['id' => 1],
            [
                'auto_enabled' => (bool) config('pipeline.auto_enabled', true),
                'frequency_minutes' => 5,
                'batch_size' => 20,
                'review_required' => false,
                'script_max_attempts' => 3,
                'narration_submit_max_attempts' => 3,
                'poll_interval_seconds' => 15,
                // TTS CPU L3 : 4 h 24 mesurées en FR, >4 h en AR. Le
                // précédent réglage (60 min) déclarait le run échoué alors
                // que la synthèse tournait encore.
                'max_poll_minutes' => 780,
                'stall_minutes' => 30,
            ]
        );

        // ---- editorial configuration: French job offers --------------
        EditorialConfig::firstOrCreate(
            ['slug' => 'job-offer-fr'],
            [
                'name' => 'Job offers - French short video',
                'slug' => 'job-offer-fr',
                'category' => 'job_offer',
                'language' => 'fr',
                'audience' => 'job seekers, general audience',
                'tone' => 'professional, dynamic, encouraging',
                'video_format' => 'long_video',
                'duration_minutes' => 3.5,
                'template_file' => 'job_offer_fr_v4.txt',
                'template' => null,
                'validation_rules' => self::validationRules('fr'),
                'narration_language' => 'fr-FR',
                'narration_voice' => null,
                'is_default' => true,
                'is_active' => true,
            ]
        );

        // ---- editorial configuration: Arabic job offers --------------
        // Sans cette configuration, le mode sélection L4 journalise
        // « aucune configuration active pour la variante ar » et aucune
        // vidéo arabe n'est jamais envoyée à L3 sur une installation neuve.
        EditorialConfig::firstOrCreate(
            ['slug' => 'job-offer-ar'],
            [
                'name' => 'Offres d\'emploi - Vidéo arabe courte',
                'slug' => 'job-offer-ar',
                'category' => 'job_offer',
                'language' => 'ar',
                'audience' => 'demandeurs d\'emploi marocains, grand public',
                'tone' => 'professionnel, dynamique, encourageant',
                'video_format' => 'long_video',
                'duration_minutes' => 3.0,
                'template_file' => 'job_offer_ar_v3.txt',
                'template' => null,
                'validation_rules' => self::validationRules('ar'),
                'narration_language' => 'ar-MA',
                'narration_voice' => 'arab1_ref',
                'studio_options' => ['tts' => 'habibi', 'duration_seconds' => 190],
                'is_default' => true,
                'is_active' => true,
            ]
        );

        // ---- default LLM provider: local llama.cpp llama-server ------
        // base_url/model are EMPTY placeholders on purpose: no fake
        // credentials, no invented endpoints. Fill them from the
        // dashboard (or edit this seeder) before first use.
        LlmProvider::firstOrCreate(
            ['driver' => 'llamacpp', 'is_default' => true],
            [
                'name' => 'Local llama.cpp (configure base URL)',
                'driver' => 'llamacpp',
                'base_url' => '',
                'api_key' => null,
                'model' => '',
                'is_default' => true,
                'is_active' => true,
                'params' => [
                    'temperature' => 0.7,
                    'max_tokens' => 2048,
                    'timeout_seconds' => 120,
                    'supports_response_format' => true,
                ],
            ]
        );
    }

    /**
     * Règles de vérité éditoriale, identiques à celles déjà actives en
     * production. Sans elles sur une installation neuve, le LLM peut
     * inventer salaire, ville, horaires ou deadline sans être rejeté.
     *
     * @return array<string, mixed>
     */
    private static function validationRules(string $language): array
    {
        $json = match ($language) {
            'ar' => <<<'JSON'
                {"required_facts":[{"pattern":"\/(\u0631\u0627\u062a\u0628|\u0623\u062c\u0631|\u062f\u0631\u0647\u0645|MAD|DH)\/u","source":"\/((\u0631\u0627\u062a\u0628|\u0623\u062c\u0631)[^\\n]{0,80}\\d)|(\\d[\\d\\s.,]*\\s*(\u062f\u0631\u0647\u0645|MAD|DH))\/u","section":"introduction","first_sentence":true,"label":"salary in the first sentence of the introduction"},{"pattern":"\/(\u0631\u0627\u062a\u0628|\u0623\u062c\u0631|\u062f\u0631\u0647\u0645|MAD|DH)\/u","source":"\/((\u0631\u0627\u062a\u0628|\u0623\u062c\u0631)[^\\n]{0,80}\\d)|(\\d[\\d\\s.,]*\\s*(\u062f\u0631\u0647\u0645|MAD|DH))\/u","section":"title","label":"salary in the title"}],"min_words":370,"max_words":520,"forbidden_unless_in_source":{"\/(\u0631\u0627\u062a\u0628|\u0631\u0648\u0627\u062a\u0628|\u0645\u0631\u062a\u0628|\u0623\u062c\u0631|\u0623\u062c\u0648\u0631|\u0645\u062f\u0641\u0648\u0639|\u062f\u0631\u0647\u0645|MAD|DH)\/u":"salary or pay claim","\/(\u062f\u0648\u0627\u0645\\s+\u0643\u0627\u0645\u0644|\u062f\u0648\u0627\u0645\\s+\u062c\u0632\u0626\u064a|\u0628\u062f\u0648\u0627\u0645|\u0633\u0627\u0639\u0627\u062a\\s+\u0627\u0644\u0639\u0645\u0644|\u0639\u062f\u062f\\s+\u0633\u0627\u0639\u0627\u062a)\/u":"working time claim","\/(\u0622\u062e\u0631\\s+\u0645\u0648\u0639\u062f|\u0622\u062e\u0631\\s+\u0623\u062c\u0644|\u0627\u0644\u0645\u0648\u0639\u062f\\s+\u0627\u0644\u0646\u0647\u0627\u0626\u064a|\u062d\u062a\u0649\\s+\\d{1,2}|\u0642\u0628\u0644\\s+\\d{1,2})\/u":"deadline claim","\/(\u062a\u0646\u0627\u0633\u0628\\s+\u0627\u0644\u062c\u0645\u064a\u0639|\u0644\u062c\u0645\u064a\u0639\\s+\u0627\u0644\u0641\u0626\u0627\u062a|\u0645\u0641\u062a\u0648\u062d\\s+\u0644\u0644\u062c\u0645\u064a\u0639|\u0645\u0646\u0627\u0633\u0628\\s+\u0644\u0644\u062c\u0645\u064a\u0639)\/u":"suitability-for-everyone claim","\/(\u0628\u062f\u0627\u0631|\u0628\u062f\u0648\u0627\u0631|\u0628\u062d\u064a|\u0628\u0634\u0627\u0631\u0639)\\s*[A-Za-z]\/u":"Arabic word glued to a Latin place name","\/(\u0627\u0644\u0631\u0628\u0627\u0637|\u0627\u0644\u062f\u0627\u0631 \u0627\u0644\u0628\u064a\u0636\u0627\u0621|\u0645\u0631\u0627\u0643\u0634|\u0641\u0627\u0633|\u0637\u0646\u062c\u0629|\u0623\u0643\u0627\u062f\u064a\u0631|\u0633\u0644\u0627|\u0645\u0643\u0646\u0627\u0633|\u0648\u062c\u062f\u0629|\u0627\u0644\u0642\u0646\u064a\u0637\u0631\u0629|\u0627\u0644\u062c\u062f\u064a\u062f\u0629|\u062a\u0637\u0648\u0627\u0646)\/u":"city name transliterated into Arabic although the record spells it in Latin","\/(\u062f\u0627\u0631 \u0628\u0648\u0627\u0632\u0627|\u0627\u0644\u062f\u0627\u0631 \u0628\u0648\u0632\u0627|\u062f\u0627\u0631 \u0628\u0648\u0627\u0633\u0627|\u0627\u0644\u062f\u0627\u0631 \u0627\u0644\u0628\u064a\u0636\u0627\u0621|\u062f\u0627\u0631 \u0627\u0644\u0628\u064a\u0636\u0627\u0621|\u0625\u0646\u062a\u0631\u0633\u064a\u063a|\u0625\u0646\u062a\u0631\u0633\u064a\u062c)\/u":"transliterated Latin proper noun"},"forbidden_patterns":{"\/\\{\\{[a-z_]+\\}\\}\/i":"unresolved template placeholder","\/https?:\\\/\\\/\/i":"URL left in narration script","\/[\u0430-\u044f\u0410-\u042f\u0451\u0401]\/u":"Cyrillic letters in an Arabic script"},"transliteration_replacements":{"\u062f\u0627\u0631 \u0628\u0648\u0627\u0632\u0627":"Dar Bouazza","\u0627\u0644\u062f\u0627\u0631 \u0628\u0648\u0632\u0627":"Dar Bouazza","\u062f\u0627\u0631 \u0628\u0648\u0627\u0633\u0627":"Dar Bouazza","\u0627\u0644\u062f\u0627\u0631 \u0627\u0644\u0628\u064a\u0636\u0627\u0621":"Casablanca","\u0627\u0644\u0631\u0628\u0627\u0637":"Rabat","\u0625\u0646\u062a\u0631\u0633\u064a\u063a":"Intersig Maroc","\u0625\u0646\u062a\u0631\u0633\u064a\u062c":"Intersig Maroc","\u062f\u0627\u0631 \u0627\u0644\u0628\u064a\u0636\u0627\u0621":"Casablanca","\u062f\u0627\u0631 \u0628\u0648\u0632\u0627\u0632\u0627":"Dar Bouazza","\u0628\u0648\u0632\u0627\u0632\u0627":"Dar Bouazza","\u062f\u0627\u0631\u0628\u0648\u0632\u0627\u0632\u0627":"Dar Bouazza","\u062f\u0627\u0631 \u0628\u0648\u0632\u0627":"Dar Bouazza","\u0628\u0648\u0632\u0627":"Dar Bouazza","\u0643\u0627\u0632\u0627\u0628\u0644\u0646\u0643\u0627":"Casablanca","\u0643\u0627\u0632\u0627\u0628\u0644\u0627\u0646\u0643\u0627":"Casablanca"}}
                JSON,
            default => <<<'JSON'
                {"required_facts":[{"pattern":"\/(salaire|r[\u00e9e]mun[\u00e9e]ration|MAD|DH|dirhams?)\/iu","source":"\/((salaire|r[\u00e9e]mun[\u00e9e]ration)[^\\n]{0,80}\\d)|(\\d[\\d\\s.,]*\\s*(MAD|DH|dirhams?))\/iu","section":"introduction","first_sentence":true,"label":"salary in the first sentence of the introduction"},{"pattern":"\/(salaire|r[\u00e9e]mun[\u00e9e]ration|MAD|DH|dirhams?)\/iu","source":"\/((salaire|r[\u00e9e]mun[\u00e9e]ration)[^\\n]{0,80}\\d)|(\\d[\\d\\s.,]*\\s*(MAD|DH|dirhams?))\/iu","section":"title","label":"salary in the title"}],"min_words":450,"max_words":640,"forbidden_unless_in_source":{"\/(\\bsalaire\\b|\\br[\u00e9e]mun[\u00e9e]ration\\b|\\bpaie\\b|\\bpay[\u00e9e]e?s?\\b|\\bMAD\\b|\\bDH\\b|\\bdirhams?\\b|\\b\\d[\\d\\s.,]*\\s*(?:MAD|DH|dirhams?))\/iu":"salary or pay claim","\/(\\btemps\\s+plein\\b|\\btemps\\s+partiel\\b|\\bplein\\s+temps\\b|\\bmi-temps\\b|\\bhoraires?\\b|\\b\\d+\\s*heures?\\s+(?:par|de)\\s+(?:jour|semaine|mois)\\b)\/iu":"working time claim","\/(\\bdate\\s+limite\\b|\\bcl[\u00f4o]ture\\s+des?\\s+candidatures?\\b|\\bavant\\s+le\\s+\\d{1,2}\\b|\\bjusqu['\u2019]au\\s+\\d{1,2}\\b)\/iu":"deadline claim","\/(\\bconvient\\s+\u00e0\\s+tout\\s+le\\s+monde\\b|\\bouvert\\s+\u00e0\\s+tous\\b|\\bpour\\s+tous\\s+les\\s+profils\\b|\\baccessible\\s+\u00e0\\s+tous\\b)\/iu":"suitability-for-everyone claim"}}
                JSON,
        };

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
