<?php

namespace App\Support;

/**
 * Deterministic hygiene for Arabic narration scripts written by small local
 * LLMs. Two defects are frequent and invisible to a plain regex validator:
 *
 *  - Cyrillic look-alikes typed instead of Arabic letters (فيخنيfra) ;
 *  - place names transliterated into Arabic (كازبلكا) instead of their
 *    canonical Arabic form (الدار البيضاء).
 *
 * The generation prompt asks the model to look up the correspondence itself
 * (Casablanca => الدار البيضاء), and this class guarantees the result before
 * validation runs, so a single bad token cannot fail the whole run.
 */
final class ArabicTextNormalizer
{
    /** Cyrillic characters used by the model in place of Arabic letters. */
    private const CYRILLIC_TO_ARABIC = [
        'а' => 'ا', 'А' => 'ا',
        'р' => 'ر', 'Р' => 'ر',
        'ф' => 'ف', 'Ф' => 'ف',
        'о' => 'و', 'О' => 'و',
        'с' => 'س', 'С' => 'س',
        'х' => 'خ', 'Х' => 'خ',
        'і' => 'ي', 'І' => 'ي',
        'ї' => 'ي', 'Ї' => 'ي',
    ];

    /** Latin or hybrid spelling => canonical Arabic name. */
    private const PLACES = [
        'كاسablanca' => 'الدار البيضاء',
        'كازablanca' => 'الدار البيضاء',
        'كاسابلانكا' => 'الدار البيضاء',
        'كازابلانكا' => 'الدار البيضاء',
        'كازابلنكا' => 'الدار البيضاء',
        'كاسابلنكا' => 'الدار البيضاء',
        'كاسابلكا' => 'الدار البيضاء',
        'كازابلكا' => 'الدار البيضاء',
        'كاس بلكا' => 'الدار البيضاء',
        'كاز بلكا' => 'الدار البيضاء',
        'كاسبلانكا' => 'الدار البيضاء',
        'كازبلانكا' => 'الدار البيضاء',
        'كازبلكا' => 'الدار البيضاء',
        'كاسا بلانكا' => 'الدار البيضاء',
        'كازا بلانكا' => 'الدار البيضاء',
        'casablanca' => 'الدار البيضاء',
        'dar el beida' => 'الدار البيضاء',
        'rabat' => 'الرباط',
        'marrakech' => 'مراكش',
        'marrakesh' => 'مراكش',
        'fes' => 'فاس',
        'fès' => 'فاس',
        'fés' => 'فاس',
        'fez' => 'فاس',
        'tanger' => 'طنجة',
        'tangier' => 'طنجة',
        'agadir' => 'أكادير',
        'meknes' => 'مكناس',
        'oujda' => 'وجدة',
        'kenitra' => 'القنيطرة',
        'tetouan' => 'تطوان',
        'sale' => 'سلا',
        'khenifra' => 'خنيفرا',
        'dar bouazza' => 'دار بوعزة',
        'darbouazza' => 'دار بوعزة',
        'dar bouaza' => 'دار بوعزة',
        'dar bouazza,' => 'دار بوعزة،',
        'bouznika' => 'بوزنيقة',
        'bouskoura' => 'بوسكورة',
        'el jadida' => 'الجديدة',
        'temara' => 'تمارة',
        'témara' => 'تمارة',
        'berrechid' => 'برشيد',
        'settat' => 'سطات',
        'mohammedia' => 'المحمدية',
    ];

    /** Glued preposition + city once the Cyrillic letters are Arabic. */
    private const GLUED = [
        'فيخنيفرا' => 'في خنيفرا',
        'فيخنيfra' => 'في خنيفرا',
        'بدار البيضاء' => 'بالدار البيضاء',
        'ب دار البيضاء' => 'بالدار البيضاء',
    ];

    /**
     * An explicit "no salary stated" remark is not a salary claim. Reword it
     * to "amount" so the "forbidden unless in source" salary rule does not
     * reject a truthful sentence when the offer states no salary.
     */
    private const NO_SALARY_PHRASES = [
        'بدون ذكر أي راتب' => 'دون ذكر أي مبلغ',
        'دون ذكر أي راتب' => 'دون ذكر أي مبلغ',
        'بدون ذكر راتب' => 'دون ذكر مبلغ',
        'دون ذكر راتب' => 'دون ذكر مبلغ',
        'لا يوجد ذكر للراتب' => 'لا يوجد ذكر للمبلغ',
        'لم يذكر الراتب' => 'لم يذكر المبلغ',
        'الراتب غير محدد' => 'المبلغ غير محدد',
        'راتب غير محدد' => 'مبلغ غير محدد',
        'الراتب غير معلوم' => 'المبلغ غير معلوم',
        'راتب غير معلوم' => 'مبلغ غير معلوم',
        'بدون تحديد الراتب' => 'بدون تحديد المبلغ',
        'دون تحديد الراتب' => 'دون تحديد المبلغ',
        'لا يوجد راتب محدد' => 'لا يوجد مبلغ محدد',
        'بدون راتب محدد' => 'بدون مبلغ محدد',
    ];

    public static function normalize(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // Strip harakat/tashkeel before place matching: models often emit
        // vocalised city names like بِكَاسٍablanca, which would miss the
        // plain AR_PLACES keys. Tashkeel must not survive in scripts/titles.
        $text = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', $text) ?? $text;

        $text = strtr($text, self::CYRILLIC_TO_ARABIC);

        $keys = array_keys(self::PLACES);
        usort($keys, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($keys as $from) {
            $pattern = preg_match('/^[\x00-\x7F]+$/', (string) $from) === 1
                ? '/\b'.preg_quote((string) $from, '/').'\b/iu'
                : '/'.preg_quote((string) $from, '/').'/iu';

            $text = preg_replace($pattern, (string) self::PLACES[$from], $text) ?? $text;
        }

        foreach (self::GLUED as $from => $to) {
            $text = str_replace((string) $from, (string) $to, $text);
        }

        // The short form "دار البيضاء" must match the canonical name already
        // produced from Latin "Casablanca"; the lookbehind avoids "الالدار".
        $text = preg_replace('/(?<!ال)دار البيضاء/u', 'الدار البيضاء', $text) ?? $text;

        // Mixed Arabic-prefix + Latin tail like بكاسablanca: normalize to the
        // canonical Arabic city name. Run after latin pass to catch remnants.
        $text = preg_replace('/ب?ِ?كَ?ا?سٍ?\s*ablanca/iu', 'بالدار البيضاء', $text) ?? $text;

        $text = strtr($text, self::NO_SALARY_PHRASES);

        return $text;
    }
}
