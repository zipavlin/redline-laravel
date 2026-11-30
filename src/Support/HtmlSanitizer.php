<?php

namespace Zipavlin\Redline\Support;

use HTMLPurifier_Config;

/**
 * The single HTML allowlist for report/comment bodies, shared by HTTP and MCP
 * writes through the Actions layer. Sanitised on write, so stored content is
 * safe however it is later rendered (the dashboard and widget use v-html); the
 * allowlist matches the TipTap editor's enabled marks and nodes.
 */
final class HtmlSanitizer
{
    /** Whitespace a tag-text reader may accept between attributes. */
    private const SEPARATOR = '[\s\p{Z}\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}]';

    public static function clean(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        static $purifier = null;
        $purifier ??= self::makePurifier();

        return self::neutraliseMentionSpan($purifier->purify($html));
    }

    /**
     * HTMLPurifier leaves an apostrophe raw inside a double-quoted value, so a
     * `data-label` or a `class` token could spell out another attribute to a
     * reader that searches tag text. Both are decoration; drop only what does,
     * and leave the rest of the tag and its text untouched. Purifier output
     * cannot hold a raw `>` inside a value, so a plain scan stays linear on
     * hostile input where a quote-aware pattern would backtrack.
     */
    private static function neutraliseMentionSpan(string $html): string
    {
        $parts = [];
        $offset = 0;

        while (($start = stripos($html, '<span', $offset)) !== false) {
            if (! self::startsTag($html, $start)) {
                $offset = $start + 5;

                continue;
            }

            $end = strpos($html, '>', $start);

            if ($end === false) {
                break;
            }

            $parts[] = substr($html, $offset, $start - $offset);
            $parts[] = self::neutraliseTag(substr($html, $start, $end - $start + 1));
            $offset = $end + 1;
        }

        $parts[] = substr($html, $offset);

        return implode('', $parts);
    }

    private static function startsTag(string $html, int $start): bool
    {
        $next = $html[$start + 5] ?? '';

        return $next === '' || ! (ctype_alnum($next) || $next === '_');
    }

    private static function neutraliseTag(string $tag): string
    {
        if (preg_match('/\sdata-type\s*=\s*"mention"/i', $tag) !== 1) {
            return $tag;
        }

        return self::dropAttributeShapedDecoration(self::dropAttributeShapedLabel($tag));
    }

    private static function dropAttributeShapedDecoration(string $tag): string
    {
        $tag = self::dropAttributeClassTokens($tag);

        if (preg_match('/\sdata-mention-suggestion-char\s*=\s*"([^"]*)"/i', $tag, $char) === 1
            && self::readsAsAttribute(html_entity_decode($char[1], ENT_QUOTES | ENT_HTML5))) {
            $tag = str_replace($char[0], '', $tag);
        }

        return $tag;
    }

    private static function dropAttributeShapedLabel(string $tag): string
    {
        if (preg_match('/\sdata-label\s*=\s*"([^"]*)"/i', $tag, $label) !== 1
            || ! self::readsAsAttribute(html_entity_decode($label[1], ENT_QUOTES | ENT_HTML5))) {
            return $tag;
        }

        return str_replace($label[0], '', $tag);
    }

    private static function dropAttributeClassTokens(string $tag): string
    {
        if (preg_match('/\sclass\s*=\s*"([^"]*)"/i', $tag, $class) !== 1) {
            return $tag;
        }

        $tokens = array_map(
            static fn (string $token): string => htmlspecialchars($token, ENT_QUOTES),
            array_values(array_filter(
                preg_split('/\s+/', html_entity_decode($class[1], ENT_QUOTES | ENT_HTML5)) ?: [],
                static fn (string $token): bool => $token !== '' && ! str_contains($token, '='),
            )),
        );

        return str_replace($class[0], $tokens === [] ? '' : ' class="'.implode(' ', $tokens).'"', $tag);
    }

    private static function readsAsAttribute(string $value): bool
    {
        return preg_match('/(^|'.self::SEPARATOR.')[a-z_:][a-z0-9_:.-]*'.self::SEPARATOR.'*=/iu', $value) === 1;
    }

    private static function makePurifier(): \HTMLPurifier
    {
        $config = HTMLPurifier_Config::createDefault();
        // A custom HTMLDefinition is registered below (mention data-*
        // attributes), so caching stays off to avoid writing serialized files
        // to the vendor dir.
        $config->set('Cache.DefinitionImpl', null);
        // `span` carries the TipTap mention node; only its mention attributes
        // are allowed, so a forged span cannot smuggle on*/style/script.
        $config->set('HTML.Allowed', 'p,br,strong,em,s,u,code,pre,blockquote[data-redline-highlight|data-occurrence],a[href|title],ul,ol,li,span[data-type|data-id|data-label|data-mention-suggestion-char|class]');
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        // Force links to open safely (target=_blank + rel=noopener noreferrer).
        $config->set('HTML.TargetBlank', true);
        $config->set('Attr.AllowedFrameTargets', ['_blank']);

        // HTMLPurifier's default HTML 4.01 doctype has no `data-*` attributes,
        // so listing them in HTML.Allowed alone still drops them (with a
        // warning); they must be registered on the element definition.
        $definition = $config->getHTMLDefinition(true);
        $definition->addAttribute('span', 'data-type', 'Text');
        $definition->addAttribute('span', 'data-id', 'Text');
        $definition->addAttribute('span', 'data-label', 'Text');
        $definition->addAttribute('span', 'data-mention-suggestion-char', 'Text');
        // The highlight node's attributes: the matched page text lives in the
        // attribute (the block's text is only its display copy) and
        // `data-occurrence` is the 0-based nth match inside the report element.
        $definition->addAttribute('blockquote', 'data-redline-highlight', 'Text');
        $definition->addAttribute('blockquote', 'data-occurrence', 'Text');

        return new \HTMLPurifier($config);
    }
}
