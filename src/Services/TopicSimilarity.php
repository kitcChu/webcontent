<?php

namespace Kit\WebContent\Services;

/**
 * Fuzzy "same topic" detection for proposal slugs/titles.
 *
 * The research agent re-runs on a schedule and tends to re-propose the same
 * topic under re-worded slugs ("hk-relocation-regulations-guide",
 * "hong-kong-relocation-compliance-checklist", "hk-relocation-checklist"…).
 * Exact slug matching never catches those, so we compare the set of
 * *meaningful* tokens instead and treat a Jaccard similarity >= threshold as
 * a duplicate topic — with one exception: an audience qualifier (child, pet,
 * office…) makes a page a different topic even if the rest overlaps.
 */
final class TopicSimilarity
{
    /** 0.6 keeps "uk storage pricing" apart from "uk storage market" while still merging all "hk relocation compliance" wordings. */
    public const DEFAULT_THRESHOLD = 0.6;

    /** Tokens that carry no topic signal. */
    private const STOPWORDS = [
        'a', 'an', 'the', 'and', 'or', 'for', 'of', 'to', 'in', 'on', 'with', 'your', 'our',
        'guide', 'guides', 'guideline', 'guidelines', 'checklist', 'checklists', 'tips', 'advice',
        'update', 'updates', 'updated', 'insights', 'insight', 'overview', 'explained', 'complete',
        'ultimate', 'essential', 'everything', 'need', 'know', 'new', 'latest', 'current',
        'expat', 'expats', 'self', 'best', 'top',
        // brand / suffix noise picked up from titles — add your own brand words
        'yourbrand', 'mover', 'movers', 'moving', 'company', 'limited', 'ltd', 'international', 'hong',
    ];

    /** Canonical forms so re-wordings collapse onto one token. */
    private const SYNONYMS = [
        'kong' => 'hk',
        'pricing' => 'price', 'prices' => 'price', 'cost' => 'price', 'costs' => 'price',
        // one "relocation compliance" family — same visitor intent
        'regulations' => 'compliance', 'regulation' => 'compliance', 'regulatory' => 'compliance',
        'rules' => 'compliance', 'requirements' => 'compliance', 'required' => 'compliance',
        'legal' => 'compliance', 'law' => 'compliance', 'laws' => 'compliance', 'customs' => 'compliance',
        'visa' => 'compliance', 'visas' => 'compliance',
        'children' => 'child',
        'storing' => 'storage',
        'relocating' => 'relocation', 'relocations' => 'relocation', 'move' => 'relocation',
    ];

    /** Qualifiers that define a different audience → always a distinct topic. */
    private const AUDIENCE_QUALIFIERS = [
        'child', 'children', 'kid', 'kids', 'pet', 'pets', 'dog', 'dogs', 'cat', 'cats',
        'family', 'families', 'senior', 'seniors', 'student', 'students', 'elderly',
        'office', 'business', 'corporate', 'commercial',
    ];

    /**
     * Meaningful topic tokens. Slugs are the primary signal; title words are
     * only consulted when the slug is too terse to tell.
     *
     * @return array<int, string>
     */
    public static function tokens(?string $slug, ?string $title = null): array
    {
        $tokens = self::tokenize((string) $slug);

        if (count($tokens) < 2) {
            $tokens = array_values(array_unique(array_merge($tokens, self::tokenize((string) $title))));
        }

        return $tokens;
    }

    /**
     * Jaccard similarity of the token sets (1.0 = identical topic).
     */
    public static function score(string $slugA, ?string $titleA, string $slugB, ?string $titleB): float
    {
        $a = self::tokens($slugA, $titleA);
        $b = self::tokens($slugB, $titleB);

        if ($a === [] || $b === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($a, $b));
        $union = count(array_unique(array_merge($a, $b)));

        return $union > 0 ? $intersection / $union : 0.0;
    }

    public static function isSameTopic(
        string $slugA, ?string $titleA,
        string $slugB, ?string $titleB,
        float $threshold = self::DEFAULT_THRESHOLD,
    ): bool {
        if ($slugA === $slugB) {
            return true;
        }

        $a = self::tokens($slugA, $titleA);
        $b = self::tokens($slugB, $titleB);

        // "hk-relocation-child-compliance" is NOT the same topic as
        // "hk-relocation-compliance": the only difference is an audience.
        $onlyA = array_values(array_diff($a, $b));
        $onlyB = array_values(array_diff($b, $a));

        if (($onlyA === [] || $onlyB === []) && (self::hasAudience($onlyA) || self::hasAudience($onlyB))) {
            return false;
        }

        return self::score($slugA, $titleA, $slugB, $titleB) >= $threshold;
    }

    /** @param array<int, string> $tokens */
    private static function hasAudience(array $tokens): bool
    {
        return (bool) array_intersect($tokens, self::AUDIENCE_QUALIFIERS);
    }

    /** @return array<int, string> */
    private static function tokenize(string $text): array
    {
        preg_match_all('/[a-z0-9]+/i', $text, $matches);

        $tokens = [];
        foreach ($matches[0] as $word) {
            $word = strtolower($word);

            if (ctype_digit($word) || in_array($word, self::STOPWORDS, true)) {
                continue; // years and filler words
            }

            $word = self::SYNONYMS[$word] ?? $word;
            $word = preg_replace('/(ss|x|ch|sh)es$/', '$1', $word);      // boxes → box
            $word = preg_replace('/([^s])s$/', '$1', $word);             // markets → market

            $tokens[$word] = true;
        }

        return array_keys($tokens);
    }
}
