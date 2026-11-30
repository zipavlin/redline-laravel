<?php

namespace Zipavlin\Redline\Support;

/**
 * The mention spans the editor writes into a sanitized body; `data-id` is the
 * user id, the only safe key because names are not unique.
 */
final class Mentions
{
    /**
     * @return list<string> the deduplicated ids, in order of appearance
     */
    public static function from(string $html): array
    {
        if (preg_match_all('/<span\b[^>]*>/i', $html, $tags) < 1) {
            return [];
        }

        $ids = [];

        foreach ($tags[0] as $tag) {
            $attributes = self::attributes($tag);

            if (strcasecmp($attributes['data-type'] ?? '', 'mention') !== 0) {
                continue;
            }

            $id = $attributes['data-id'] ?? '';

            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The tag's attributes by lowercased name. The map is what keeps a value
     * that itself looks like an attribute - an apostrophe and a fake data-id
     * inside a label - out of the lookup.
     *
     * @return array<string, string>
     */
    private static function attributes(string $tag): array
    {
        $inner = (string) preg_replace('/^\s*<span\b/i', '', $tag);

        if (preg_match_all(
            '/([^\s=\/>]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>`]+))/',
            $inner,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        ) < 1) {
            return [];
        }

        $attributes = [];

        foreach ($matches as $match) {
            $attributes[strtolower($match[1])] = $match[2] ?? $match[3] ?? $match[4] ?? '';
        }

        return $attributes;
    }
}
