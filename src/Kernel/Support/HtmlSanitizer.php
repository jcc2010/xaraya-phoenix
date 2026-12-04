<?php

declare(strict_types=1);

namespace Xaraya\Kernel\Support;

use DOMCdataSection;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Allowlist HTML sanitiser for untrusted fragments (blog posts, descriptions). Parses with DOMDocument as UTF-8,
 * keeps only the allowed elements and attributes, checks every URL, and serialises again. Every link gets a forced
 * rel (and target=_blank when it leaves the site host); every image gets a forced referrerpolicy="no-referrer",
 * because some hosts (Athena) refuse hotlinked media sent with a cross-origin Referer. The source cannot choose its
 * own rel, target or referrerpolicy. Idempotent: clean(clean($x)) === clean($x).
 */
final class HtmlSanitizer
{
    /**
     * The output format's version. Bump it whenever clean() would produce different HTML for the same input:
     * cached sanitised HTML is keyed by it and never expires.
     */
    public const VERSION = 2;

    public const IMG_REFERRER_POLICY = 'no-referrer';

    /** Elements nested deeper than this are dropped with their content. */
    public const MAX_DEPTH = 64;

    /** @var array<string, list<string>> element => allowed attributes */
    public const ALLOWED = [
        'p' => [], 'br' => [], 'strong' => [], 'em' => [], 'b' => [], 'i' => [], 'u' => [], 's' => [],
        'blockquote' => ['cite'], 'q' => ['cite'], 'cite' => [], 'code' => [], 'pre' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'a' => ['href', 'title'], 'img' => ['src', 'alt', 'width', 'height'],
        'figure' => [], 'figcaption' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'hr' => [],
        'sup' => [], 'sub' => [], 'span' => [],
    ];

    /** Removed together with everything inside them. */
    public const DROPPED = [
        'script', 'style', 'iframe', 'frame', 'object', 'embed', 'form', 'input', 'button', 'textarea',
        'select', 'svg', 'math', 'template', 'noscript',
    ];

    private const URL_ATTRIBUTES = ['href', 'src', 'cite'];

    public const LINK_REL = 'nofollow noopener ugc';

    /** @param ?string $siteHost links to any other host open in a new tab */
    public function __construct(private readonly ?string $siteHost = null) {}

    /** The host whose links stay in the same tab; part of the output, so callers fold it into cache keys. */
    public function siteHost(): ?string
    {
        return $this->siteHost;
    }

    public function clean(string $html): string
    {
        $html = str_replace("\0", '', mb_scrub($html, 'UTF-8'));
        if (trim($html) === '') {
            return '';
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            // libxml only ever sees ASCII, so a <meta charset> inside the content cannot re-decode anything.
            $ascii = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
            $doc->loadHTML('<html><head><meta charset="utf-8"></head><body>' . $ascii . '</body></html>', LIBXML_NONET | LIBXML_COMPACT | LIBXML_HTML_NODEFDTD);
            $doc->encoding = 'UTF-8';
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return '';
        }
        $this->children($body, 0);
        $out = '';
        foreach ($body->childNodes as $node) {
            $out .= (string) $doc->saveHTML($node);
        }

        return $out;
    }

    /** True for http:, https:, mailto: (when allowed) and scheme-less URLs, after decoding entities and removing whitespace and control characters. */
    public static function isSafeUrl(string $value, bool $allowMailto = false): bool
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return false;
        }
        $check = self::normalizeUrl($value);
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $check, $m) !== 1) {
            return true;
        }
        $scheme = strtolower($m[1]);

        return $scheme === 'http' || $scheme === 'https' || ($allowMailto && $scheme === 'mailto');
    }

    private static function normalizeUrl(string $value): string
    {
        $decoded = html_entity_decode(mb_scrub($value, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return (string) preg_replace('/[\s\x00-\x1f\x7f]+/u', '', $decoded);
    }

    private function children(DOMNode $parent, int $depth): void
    {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            $this->node($node, $depth);
        }
    }

    private function node(DOMNode $node, int $depth): void
    {
        $parent = $node->parentNode;
        if ($parent === null) {
            return;
        }
        if ($node instanceof DOMCdataSection) {
            $parent->replaceChild(new DOMText($node->data), $node);

            return;
        }
        if ($node instanceof DOMText) {
            return;
        }
        if (!$node instanceof DOMElement) {
            $parent->removeChild($node); // comments, processing instructions

            return;
        }
        $name = strtolower($node->nodeName);
        if (in_array($name, self::DROPPED, true) || $depth >= self::MAX_DEPTH) {
            $parent->removeChild($node);

            return;
        }
        $this->children($node, $depth + 1);
        if ($name === 'h1') {
            $node = $this->rename($node, 'h2');
            $name = 'h2';
        }
        if (!array_key_exists($name, self::ALLOWED)) {
            while ($node->firstChild !== null) {
                $parent->insertBefore($node->firstChild, $node);
            }
            $parent->removeChild($node);

            return;
        }
        $this->attributes($node, self::ALLOWED[$name]);
        if ($name === 'img' && trim($node->getAttribute('src')) === '') {
            $parent->removeChild($node);
        } elseif ($name === 'img') {
            $node->setAttribute('referrerpolicy', self::IMG_REFERRER_POLICY);
        } elseif ($name === 'a') {
            $this->link($node);
        }
    }

    private function rename(DOMElement $node, string $name): DOMElement
    {
        $renamed = new DOMElement($name);
        $node->parentNode?->replaceChild($renamed, $node);
        while ($node->firstChild !== null) {
            $renamed->appendChild($node->firstChild);
        }

        return $renamed;
    }

    /** @param list<string> $allowed */
    private function attributes(DOMElement $node, array $allowed): void
    {
        $names = [];
        foreach ($node->attributes as $attribute) {
            $names[] = $attribute->nodeName;
        }
        foreach ($names as $attribute) {
            $key = strtolower($attribute);
            $value = $node->getAttribute($attribute);
            $keep = in_array($key, $allowed, true) && match (true) {
                in_array($key, self::URL_ATTRIBUTES, true) => self::isSafeUrl($value, $key === 'href'),
                $key === 'width', $key === 'height' => preg_match('/^\d{1,5}$/D', $value) === 1,
                default => true,
            };
            if (!$keep) {
                $node->removeAttribute($attribute);
            } elseif (in_array($key, self::URL_ATTRIBUTES, true) && trim($value, " \t\n\r\f") !== $value) {
                // Browsers strip surrounding whitespace from URLs; do it here rather than rely on libxml's serialiser,
                // which trims it in some versions and keeps it in others.
                $node->setAttribute($attribute, trim($value, " \t\n\r\f"));
            }
        }
    }

    private function link(DOMElement $node): void
    {
        $node->setAttribute('rel', self::LINK_REL);
        $host = $node->hasAttribute('href') ? parse_url(self::normalizeUrl($node->getAttribute('href')), PHP_URL_HOST) : null;
        if (is_string($host) && $host !== '' && ($this->siteHost === null || strcasecmp($host, $this->siteHost) !== 0)) {
            $node->setAttribute('target', '_blank');
        }
    }
}
