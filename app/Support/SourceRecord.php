<?php

namespace App\Support;

/**
 * Canonical view of one validated source record.
 * Built by the SourceReader from the real table row; the editorial layer
 * only ever sees these normalized fields, never the raw schema.
 */
class SourceRecord
{
    public function __construct(
        public readonly string $sourceId,
        public readonly string $table,
        public readonly string $category,
        public readonly array $fields,   // canonical: title, company, ...
        public readonly array $raw,      // whole row, kept for traceability
    ) {}

    /** Canonical field value, '' when absent. */
    public function field(string $name): string
    {
        $value = $this->fields[$name] ?? '';

        // Filet de sécurité : si une snapshot L2 ancienne a encore le salaire
        // collé dans la ville et aucune colonne salaire, on le récupère avant
        // que cleanLocation() ne retire le libellé. On n'invente rien : seul
        // un libellé explicite « salaire / راتب » suivi d'un montant est accepté.
        if ($name === 'salary' && (! is_scalar($value) || trim((string) $value) === '')) {
            $location = $this->fields['location'] ?? '';
            $value = is_scalar($location) ? self::salaryFromLocation((string) $location) : '';
        }

        return is_scalar($value) ? $this->clean((string) $value, $name) : '';
    }

    /** Récupère « Salaire mensuel : 14 000 DHS » sans toucher à la ville. */
    private static function salaryFromLocation(string $location): string
    {
        if (! preg_match('/(?:salaire|r[ée]mun[ée]ration|راتب|أجر)/iu', $location)) {
            return '';
        }

        if (! preg_match('/(?:salaire|راتب)[^\d٠-٩]{0,24}([\d٠-٩][\d٠-٩\s.,٬٫]{0,12})\s*(DHS?|MAD|dirhams?|درهم|دراهم)/iu', $location, $m)) {
            return '';
        }

        return trim(preg_replace('/\s+/u', ' ', $m[1].' '.$m[2]) ?? '');
    }

    /**
     * Scraped descriptions can embed ad scripts and inline CSS (tens of
     * thousands of characters), which drowns the prompt and stalls small
     * CPU models during prefill. Keep only readable prose, capped per field.
     */
    private function clean(string $text, string $name): string
    {
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Une URL d'annonce est un identifiant, pas de la prose : les
        // heuristiques ci-dessous (ratio de lettres, découpe en phrases,
        // limite 400 caractères) la COUPAIENT et rendaient le lien YouTube
        // non cliquable. On la conserve donc intacte, jusqu'à 1000 chars.
        if ($name === 'url') {
            $url = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

            return mb_substr($url, 0, 1000);
        }

        // Le collecteur colle parfois le libellé « Salaire mensuel : » à la
        // ville ("KHENIFRA Salaire mensuel :"). Ce bruit finissait dans le
        // titre, la description ET les tags YouTube. On le retire ici, à la
        // source, pour tous les consommateurs (script, SEO, L3, L4).
        if ($name === 'location') {
            return self::cleanLocation($text);
        }

        // Short value fields (salaries, contract types) are digits and
        // symbols mostly: the prose heuristics below delete them because
        // their letter ratio is low. Keep them verbatim.
        if (in_array($name, ['salary', 'contract_type'], true)) {
            return mb_substr(trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 0, 200);
        }

        // The collector often keeps <script>/<style> CONTENT without the
        // tags, so tag stripping alone is not enough: drop CSS blocks, then
        // keep only sentence-sized chunks that read like prose.
        for ($i = 0; $i < 3; $i++) {
            $text = preg_replace('/\{[^{}]*\}/s', ' ', $text) ?? $text;
        }

        $chunks = preg_split('/(?<=[.!?;:])\s+/u', $text) ?: [];
        $kept = [];

        foreach ($chunks as $chunk) {
            $chunk = trim(preg_replace('/\s+/u', ' ', $chunk) ?? $chunk);

            if ($chunk === '' || ! preg_match('/\p{L}{2,}/u', $chunk)) {
                continue;
            }
            if (preg_match('/googletag|window\.|document\.|function\s*\(|=>|&&|\|\||!important|#div-gpt/i', $chunk)) {
                continue;
            }
            if (preg_match('/\b(var|let|const|function|return|new)\b|\w+\.\w+\s*\(|\)\s*;|^\W*[\w.$]+\s*=\s*/i', $chunk)) {
                continue;
            }

            $letters = preg_match_all('/\p{L}/u', $chunk);
            $visible = preg_match_all('/\S/u', $chunk);

            if ($visible > 0 && $letters / $visible < 0.65) {
                continue; // code/URL soup rather than prose
            }

            $kept[] = $chunk;
        }

        $text = preg_replace('/\s+/u', ' ', implode(' ', $kept)) ?? '';
        $limits = ['description' => 3200, 'requirements' => 1500, 'benefits' => 1000];

        return mb_substr(trim($text), 0, $limits[$name] ?? 400);
    }

    /**
     * Une localisation doit rester une ville (ou une zone), jamais un
     * libellé de champ du formulaire source.
     */
    private static function cleanLocation(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        $text = preg_replace('/\s*\b(?:salaire|salaire\s+mensuel|mensualité)\b.*$/iu', '', $text) ?? $text;
        // Même nettoyage pour « خنيفرا راتب ١٤٠٠٠ درهم » : la ville seule
        // doit partir dans le prompt et les meta L3, pas le libellé salarial.
        $text = preg_replace('/\s*(?:راتب|أجر)\b.*$/iu', '', $text) ?? $text;
        $text = preg_replace('/[\s:;\-–—,]+$/u', '', $text) ?? $text;

        return mb_substr(trim($text), 0, 120);
    }

    /** The raw validated-status value, for fingerprinting. */
    public function statusValue(): string
    {
        $value = $this->raw['status'] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /** Short identification used in logs and events. */
    public function ref(): string
    {
        return $this->table.'#'.$this->sourceId;
    }

    /** Rebuild the canonical record from a run's stored snapshot. */
    public static function fromRun(\App\Models\PipelineRun $run): self
    {
        $fields = [];

        foreach (['title', 'company', 'location', 'contract_type', 'salary', 'description', 'requirements', 'benefits', 'category', 'url'] as $name) {
            $fields[$name] = $run->source_snapshot[$name] ?? null;
        }

        // The snapshot holds the RAW row: remap through the field map so
        // canonical fields survive even when column names differ.
        $raw = (array) $run->source_snapshot;

        foreach ((array) config('sources.field_map', []) as $canonical => $column) {
            if ($column !== '' && $column !== null && array_key_exists($column, $raw)) {
                $fields[$canonical] = $raw[$column];
            }
        }

        return new self(
            sourceId: (string) $run->source_id,
            table: (string) $run->source_table,
            category: (string) ($run->category ?? ''),
            fields: self::derive($fields),
            raw: $raw,
        );
    }

    /**
     * Fill company/location/contract from the offer text when the collected
     * columns are empty. Only strict, obvious patterns are used: a wrong
     * card value is worse than an empty one.
     */
    private static function derive(array $fields): array
    {
        $probe = new self('', '', '', $fields, []);
        $title = $probe->field('title');
        $description = $probe->field('description');
        $text = $title."\n".$description;

        if ($probe->field('company') === '') {
            $candidate = '';
            $name = '([\p{Lu}][\p{L}\'’&.\-]*(?:\s+[\p{Lu}][\p{L}\'’&.\-]*){0,3})';

            // "chez X" names the employer directly; prefer it over the
            // "<Company> recrute" heuristic, which can otherwise grab a
            // sentence fragment when the ad uses several clauses.
            if (preg_match('/\bchez\s+'.$name.'/u', $title, $m)
                || preg_match('/\bchez\s+'.$name.'/u', $description, $m)) {
                $candidate = trim($m[1]);
            }

            if ($candidate === '') {
                $verb = '(?:recrute|lance|annonce|recherche|ouvre|propose|organise|met en place)';

                if (preg_match('/'.$name.'\s+'.$verb.'\b/u', $title, $m)
                    || preg_match('/'.$name.'\s+'.$verb.'\b/u', $description, $m)) {
                    $candidate = trim($m[1]);
                }
            }

            if ($candidate !== ''
                && ! preg_match('/^(offre|emploi|recrutement|poste|société|entreprise|stage|cdi|cdd)\b/iu', $candidate)
                && ! preg_match('/[.,;:!?]\s|[.,;:!?]$/u', $candidate)) {
                $fields['company'] = $candidate;
            }
        }

        if ($probe->field('location') === '') {
            $city = 'Casablanca|Rabat|Marrakech|Fès|Fez|Tanger|Agadir|Meknès|Oujda|Kénitra|Tétouan|Salé|Safi|El Jadida|Béni Mellal|Nador|Mohammedia|Khouribga|Settat|Témara|Essaouira|Khenifra|Khénifra';
            $location = '';

            if (preg_match('/zone industrielle de ([\p{Lu}][\p{L}\'’\-]+(?:\s+[\p{Lu}][\p{L}\'’\-]+){0,2})/u', $text, $zone)) {
                $location = trim($zone[1]);
            }

            if (preg_match('/\b('.$city.')\b/u', $text, $m)) {
                $location = ($location !== '' && stripos($location, $m[1]) === false)
                    ? $location.', '.$m[1]
                    : ($location !== '' ? $location : $m[1]);
            }

            if ($location !== '') {
                $fields['location'] = $location;
            }
        }

        if ($probe->field('contract_type') === '' && preg_match('/\b(CDI|CDD|intérim|stage|freelance)\b/iu', $text, $m)) {
            $fields['contract_type'] = mb_strtoupper($m[1]);
        }

        if ($probe->field('salary') === '') {
            $salary = self::extractSalary($text);

            if ($salary !== '') {
                $fields['salary'] = $salary;
            }
        }

        return $fields;
    }

    /**
     * Scrape the salary out of the description when the collected salary
     * column is empty. Only keyword-anchored amounts are accepted, and only
     * when every mention agrees: multi-position ads quote several different
     * salaries, and picking one would misstate the offer.
     */
    private static function extractSalary(string $text): string
    {
        $keyword = '(?:salaire|r[ée]mun[ée]ration|paie|راتب|أجر)';
        $currency = '(?:DH|MAD|dirhams?|درهم)';
        $amount = '(\d[\d\s.,]{1,10}?)';
        $context = '([^\n]{0,24})';

        $ranges = [];
        $spans = [];

        $rangePattern = '/'.$keyword.'[^\d\n]{0,90}?'.$amount.'(?:\s*'.$currency.')?'
            .'\s*(?:et|à|a|–|-|jusqu[\'’]à)\s*'.$amount.'\s*'.$currency.$context.'/iu';

        if (preg_match_all($rangePattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $m) {
                $ranges[self::salaryKey($m[1][0], $m[2][0])] = [$m[1][0], $m[2][0], $m[3][0]];
                $spans[] = [$m[0][1], $m[0][1] + strlen($m[0][0])];
            }
        }

        $singles = [];
        $singlePattern = '/'.$keyword.'[^\d\n]{0,90}?'.$amount.'\s*'.$currency.$context.'/iu';

        if (preg_match_all($singlePattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $m) {
                $offset = $m[0][1];

                foreach ($spans as [$start, $end]) {
                    if ($offset >= $start && $offset < $end) {
                        continue 2;
                    }
                }

                $singles[self::salaryKey($m[1][0])] = [$m[1][0], null, $m[2][0]];
            }
        }

        if (count($ranges) + count($singles) !== 1) {
            return '';
        }

        [$min, $max, $tail] = $ranges !== [] ? reset($ranges) : reset($singles);

        return $max === null
            ? trim($min).' DH'.self::salaryQualifier($tail)
            : trim($min).' DH à '.trim($max).' DH'.self::salaryQualifier($tail);
    }

    private static function salaryKey(string $min, ?string $max = null): string
    {
        $digits = static fn (string $value): string => preg_replace('/\D+/u', '', $value) ?? $value;

        return $digits($min).'-'.($max === null ? '' : $digits($max));
    }

    private static function salaryQualifier(string $tail): string
    {
        return preg_match('/\b(net|brut)\b/iu', $tail, $m) ? ' '.mb_strtolower($m[1]) : '';
    }
}
