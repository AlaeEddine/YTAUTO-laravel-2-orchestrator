<?php

namespace App\Support;

/**
 * Identité « métier » d'une offre, indépendante de son URL/id de repost.
 *
 * Rekrute republie régulièrement la MÊME offre sous un nouvel identifiant
 * (ex. Foundever Casablanca / centre d'appels : #407, #588, #835, #860).
 * Chaque repost avait son propre run et produisait donc une nouvelle vidéo
 * au contenu quasi identique (« il re-upload les mêmes vidéos »).
 *
 * Deux niveaux sont exposés :
 *
 *  - detailKey() : entreprise + ville + contrat + famille de métier. Deux
 *    offres qui la partagent sont *candidates* au doublon, mais la clé seule
 *    est trop large (CRIT publie plusieurs métiers distincts dans la même
 *    famille) : l'appelant doit confirmer avec la similarité des titres.
 *  - companyKey() : entreprise + ville, utilisée comme fenêtre de repos
 *    éditoriale pour ne jamais enchaîner deux vidéos de la même société.
 *
 * La clé est volontairement conservatrice : si l'un des champs essentiels
 * manque, aucune identité n'est calculée et l'offre n'est jamais bloquée.
 * Aucune écriture, aucun appel réseau : uniquement de la normalisation.
 */
final class OfferIdentity
{
    /** Champs canoniques lus dans SourceRecord::$fields. */
    public const FIELDS = ['company', 'location', 'contract_type', 'requirements'];

    /**
     * Mots trop génériques pour prouver qu'il s'agit du même poste.
     *
     * @var list<string>
     */
    private const STOP_WORDS = [
        'le', 'la', 'les', 'de', 'des', 'du', 'un', 'une', 'et', 'en', 'pour',
        'a', 'au', 'aux', 'h', 'f', 'hf', 'nous', 'recrutons', 'recrute',
        'vous', 'avez', 'experience', 'son', 'site', 'avec', 'sur', 'dans',
        'par', 'est', 'plus', 'ce', 'cette', 'nos', 'notre', 'poste', 'offre',
        'emploi', 'cdi', 'cdd', 'mission', 'missions', 'recherche', 'cherche',
    ];

    /**
     * @param  array<string,mixed>  $fields  champs canoniques (company, location, ...)
     */
    public static function detailKey(array $fields): ?string
    {
        $company = self::normalize($fields['company'] ?? null);
        $location = self::normalize($fields['location'] ?? null);
        $family = self::normalize($fields['requirements'] ?? null);

        if ($company === '' || $location === '' || $family === '') {
            return null;
        }

        return implode('|', [
            $company,
            $location,
            self::normalize($fields['contract_type'] ?? null),
            $family,
        ]);
    }

    /** @param  array<string,mixed>  $fields */
    public static function companyKey(array $fields): ?string
    {
        $company = self::normalize($fields['company'] ?? null);
        $location = self::normalize($fields['location'] ?? null);

        if ($company === '' || $location === '') {
            return null;
        }

        return $company.'|'.$location;
    }

    /**
     * Similarité de Jaccard sur les mots significatifs du titre. Sert à
     * confirmer qu'un même détail métier correspond bien au même poste :
     * « conseillers clients réception d'appel… » vs « conseillers clients
     * réception d'appel… » = 1.0, tandis que « Chef des ventes » vs
     * « Manager assurances » reste bas.
     *
     * @return float 0..1
     */
    public static function titleSimilarity(?string $a, ?string $b): float
    {
        $left = self::tokens($a);
        $right = self::tokens($b);

        if ($left === [] || $right === []) {
            return 0.0;
        }

        $intersection = array_intersect($left, $right);
        $union = array_unique(array_merge($left, $right));

        return $union === [] ? 0.0 : count($intersection) / count($union);
    }

    /** @return list<string> */
    private static function tokens(?string $value): array
    {
        $value = mb_strtolower((string) $value, 'UTF-8');
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? '';

        $tokens = [];

        foreach (preg_split('/\s+/u', trim($value)) ?: [] as $word) {
            if (mb_strlen($word, 'UTF-8') < 3 || in_array($word, self::STOP_WORDS, true)) {
                continue;
            }

            $tokens[$word] = true;
        }

        return array_keys($tokens);
    }

    public static function normalize(mixed $value): string
    {
        $value = (string) $value;

        if ($value === '') {
            return '';
        }

        $value = str_replace(
            ["\u{00A0}", "\u{202F}", '’', '‘', '“', '”', '–', '—', '/', '\\', '_', '-'],
            [' ', ' ', "'", "'", '"', '"', ' ', ' ', ' ', ' ', ' ', ' '],
            $value
        );
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value;
    }
}
