<?php
declare(strict_types=1);

namespace App\Services\Search;

/**
 * Splits search text into the words every result must contain.
 *
 * Words are separated by spaces and by commas, semicolons, slashes, and bars. Punctuation at
 * the start or end of a word is dropped ("(Chivalric)," becomes "Chivalric"), but punctuation
 * inside a word is kept, so "Queen's", "Armored-and-Rapier", and an email address stay whole.
 * Common English words that would match nearly everything ("the", "of", "and") are dropped
 * unless nothing else is left. Search operators such as `+`, `-`, or quoted phrases have no
 * special meaning: `-rapier` searches for "rapier".
 */
final class SearchWords
{
    /** Words of the search text that must each match; later words are ignored. */
    public const MAX_WORDS = 6;

    /**
     * Words too common to narrow a search. Name particles such as "de" and "von" are kept, because
     * they help find SCA names.
     */
    private const STOP_WORDS = [
        'a', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'for', 'from', 'in', 'into', 'is', 'it',
        'its', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'with',
    ];

    /**
     * The distinct words to match, in the order typed, at most {@see self::MAX_WORDS}.
     *
     * Falls back to the stop words when the text is only stop words, and to the whole text when
     * it is only punctuation, so a search never silently matches everything.
     *
     * @param string $term Search text.
     * @return non-empty-list<string>
     */
    public static function of(string $term): array
    {
        $words = [];
        $stopWords = [];
        foreach (preg_split('/[\s,;\/|]+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $raw) {
            $word = (string)preg_replace('/^[\p{P}\p{S}]+|[\p{P}\p{S}]+$/u', '', $raw);
            if ($word === '') {
                continue;
            }
            $folded = mb_strtolower($word);
            if (in_array($folded, self::STOP_WORDS, true)) {
                $stopWords[$folded] ??= $word;
            } else {
                $words[$folded] ??= $word;
            }
        }
        $words = $words === [] ? $stopWords : $words;

        return $words === [] ? [$term] : array_slice(array_values($words), 0, self::MAX_WORDS);
    }
}
