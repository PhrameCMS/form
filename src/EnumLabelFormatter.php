<?php

declare(strict_types=1);

namespace PhrameCms\Form;

/**
 * Pure presentation helper for humanizing machine-token enum values into readable labels.
 */
final class EnumLabelFormatter
{
    private function __construct() {}

    /**
     * Humanizes a machine enum value (snake_case, kebab-case, camelCase, lowercase)
     * into a readable label while preserving already-formatted human labels and
     * all-uppercase acronym tokens (e.g. "LC", "USD", "price_USD", "apiURL").
     */
    public static function humanize(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        // Preserve already-humanized labels that contain spaces and uppercase letters (e.g. "Dog Breeds", "iOS App").
        if (str_contains($trimmed, ' ') && preg_match('/\p{Lu}/u', $trimmed) === 1) {
            return $trimmed;
        }

        $spaced = preg_replace('/[_-]+/', ' ', $trimmed) ?? $trimmed;

        // Split camelCase and acronym-to-word boundaries when the value contains lowercase letters.
        $hasLowercase = preg_match('/\p{Ll}/u', $spaced) === 1;
        if ($hasLowercase) {
            $spaced = preg_replace('/(?<=[\p{Ll}\d])(?=\p{Lu})|(?<=\p{Lu})(?=\p{Lu}\p{Ll})/u', ' ', $spaced) ?? $spaced;
        }

        $parts = preg_split('/\s+/u', trim($spaced), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts) || $parts === []) {
            return $trimmed;
        }

        // Preserve all-uppercase tokens for standalone acronyms (e.g. "LC", "USD") and
        // mixed-case identifiers (e.g. "price_USD", "en_US", "apiURL"), while keeping
        // multi-word SCREAMING_SNAKE_CASE constants title-cased (e.g. "HIGH_PRIORITY").
        $preserveUppercaseTokens = $hasLowercase || count($parts) === 1;

        $words = [];
        foreach ($parts as $part) {
            if ($preserveUppercaseTokens && preg_match('/\A[\p{Lu}\d]+\z/u', $part) === 1) {
                $words[] = $part;
                continue;
            }

            $lower = mb_strtolower($part, 'UTF-8');
            $first = mb_strtoupper(mb_substr($lower, 0, 1, 'UTF-8'), 'UTF-8');
            $rest = mb_substr($lower, 1, null, 'UTF-8');
            $words[] = $first . $rest;
        }

        return implode(' ', $words);
    }
}
