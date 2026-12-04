<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\Media;

/**
 * Finds and rewrites the `src` of `<img>` tags inside post HTML (content_html, the Athena comment).
 *
 * Works on the markup as a string, so everything but the matched attribute values comes back byte for byte: the
 * sanitiser's cache keys and the feed's parity with the source are untouched for posts without local media.
 */
final class InlineImages
{
    /**
     * One markup token at the current offset: a comment, a raw-text element with its contents, a tag (quoted values may
     * hold `>`) or a bogus comment. An `<img` inside any of these is not an image, so they are consumed whole.
     */
    private const TOKEN = '#\G(?:<!--.*?-->|<(script|style|textarea|title|xmp|iframe|noembed|noframes|noscript)(?=[\s/>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>.*?</\1\s*>|</?[a-zA-Z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>|<[!?][^>]*>)#is';

    /** One attribute, scanned left to right so a quoted value is consumed whole and never searched for `src=`. */
    private const ATTRIBUTE = '#(?<=[\s/"\'])([^\s"\'>/=]+)(\s*=\s*)?(?(2)(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))#';

    /** @return list<string> the decoded http(s) src of every `<img>`, in order, without repeats */
    public static function sources(string $html): array
    {
        $urls = [];
        foreach (self::images($html) as [, $tag]) {
            $src = self::src($tag);
            if ($src !== null && preg_match('#^https?://#i', $src[1]) === 1) {
                $urls[$src[1]] = true;
            }
        }

        return array_keys($urls);
    }

    /** @param array<string, string> $media source URL => replacement URL */
    public static function rewrite(string $html, array $media): string
    {
        if ($media === []) {
            return $html;
        }
        // From the end, so earlier offsets stay valid.
        foreach (array_reverse(self::images($html)) as [$at, $tag]) {
            $src = self::src($tag);
            $replacement = $src === null ? null : ($media[$src[1]] ?? null);
            if ($src === null || $replacement === null) {
                continue;
            }
            [$offset, , $length] = $src;
            $html = substr_replace($html, 'src="' . htmlspecialchars($replacement, ENT_QUOTES | ENT_HTML5) . '"', $at + $offset, $length);
        }

        return $html;
    }

    /**
     * Every `<img>` tag that is markup: not inside another tag, a comment or a raw-text element such as `<script>`.
     * Stops at the first tag it can't read (an unclosed quote or comment), since a browser's reading of the rest is
     * then a guess.
     *
     * @return list<array{0: int, 1: string}> offset and text of each tag, in order
     */
    private static function images(string $html): array
    {
        if (stripos($html, '<img') === false) {
            return [];
        }
        $images = [];
        $at = 0;
        while (($lt = strpos($html, '<', $at)) !== false) {
            if (preg_match('#\G[a-zA-Z/!?]#', $html, $m, 0, $lt + 1) !== 1) {
                $at = $lt + 1; // a bare "<" is text

                continue;
            }
            if (preg_match(self::TOKEN, $html, $m, 0, $lt) !== 1) {
                break;
            }
            if (preg_match('#^<img(?=[\s/>])#i', $m[0]) === 1) {
                $images[] = [$lt, $m[0]];
            }
            $at = $lt + strlen($m[0]);
        }

        return $images;
    }

    /**
     * The tag's first `src` attribute, as browsers read it. A protocol-relative value (`//host/x.png`) reads as https.
     *
     * Null as well when anything between the attributes isn't whitespace or `/`: an attribute name starting with `=`
     * or a quote, or a quote inside a name or an unquoted value. Browsers read those differently from this scanner,
     * so rewriting there could turn text inside a value into a live attribute.
     *
     * @return array{0: int, 1: string, 2: int}|null byte offset of the attribute, its decoded value, its length
     */
    private static function src(string $tag): ?array
    {
        $inner = substr($tag, 0, -1);
        preg_match_all(self::ATTRIBUTE, $inner, $attributes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, 4);
        $src = null;
        $end = 4;
        foreach ($attributes as $m) {
            if (strspn($inner, " \t\n\r\f/", $end) !== $m[0][1] - $end) {
                return null;
            }
            $end = $m[0][1] + strlen($m[0][0]);
            if ($src !== null || strtolower($m[1][0]) !== 'src') {
                continue;
            }
            $raw = null;
            foreach ([3, 4, 5] as $group) {
                if (isset($m[$group]) && $m[$group][1] >= 0) {
                    $raw = $m[$group][0];
                }
            }
            $src = $raw === null ? false : [$m[0][1], trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')), strlen($m[0][0])];
        }
        if (strspn($inner, " \t\n\r\f/", $end) !== strlen($inner) - $end || !is_array($src)) {
            return null;
        }
        if (preg_match('#^//[^/]#', $src[1]) === 1) {
            $src[1] = 'https:' . $src[1];
        }

        return $src;
    }
}
