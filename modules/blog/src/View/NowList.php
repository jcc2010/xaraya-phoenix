<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\View;

use Xaraya\Module\Blog\Blog;

/**
 * The source blog's "Now" list (what its owner is watching, reading, listening to …), as Athena/Denison sends it in
 * the feed's `_athenana.now` and the sync keeps in `blogs.extra`. Read defensively: it is a remote site's data.
 *
 * @phpstan-type NowItem array{verb: string, label: string, title: string, maker: ?string, year: ?int, image: ?string, url: ?string, at: ?string}
 */
final class NowList
{
    public const MAX = 12;

    /**
     * @param list<NowItem> $items newest first
     */
    private function __construct(public readonly array $items, public readonly ?string $url) {}

    public static function fromBlog(Blog $blog): self
    {
        return self::fromExtra($blog->extra);
    }

    /** @param array<string, mixed> $extra */
    public static function fromExtra(array $extra): self
    {
        $athenana = is_array($extra['_athenana'] ?? null) ? $extra['_athenana'] : [];
        $list = $athenana['now'] ?? null;
        $items = [];
        foreach (is_array($list) && array_is_list($list) ? $list : [] as $entry) {
            $item = is_array($entry) ? self::item($entry) : null;
            if ($item !== null) {
                $items[] = $item;
            }
            if (count($items) === self::MAX) {
                break;
            }
        }

        return new self($items, $items === [] ? null : self::url($athenana['now_url'] ?? null));
    }

    /** @return list<string> the covers to store locally, each once */
    public function images(): array
    {
        return array_values(array_unique(array_filter(array_column($this->items, 'image'), 'is_string')));
    }

    /** @param array<string, string> $map source cover URL => local URL */
    public function withImages(array $map): self
    {
        $items = $this->items;
        foreach ($items as $i => $item) {
            if ($item['image'] !== null && isset($map[$item['image']])) {
                $items[$i]['image'] = $map[$item['image']];
            }
        }

        return new self($items, $this->url);
    }

    /**
     * @param array<mixed> $entry
     * @return NowItem|null
     */
    private static function item(array $entry): ?array
    {
        $title = self::text($entry['title'] ?? null, 300);
        if ($title === null) {
            return null;
        }
        $verb = self::text($entry['verb'] ?? null, 20) ?? '';
        $year = $entry['year'] ?? null;
        if (is_string($year) && preg_match('/^\d{4}$/D', $year) === 1) {
            $year = (int) $year;
        }
        $at = $entry['at'] ?? null;
        $at = is_string($at) && preg_match('/^(\d{4}-\d{2}-\d{2})(?:\z|T)/', $at, $m) === 1 ? $m[1] : null;

        return [
            'verb' => $verb,
            'label' => self::text($entry['label'] ?? null, 40) ?? ($verb === '' ? 'Now' : mb_substr(ucfirst($verb), 0, 40)),
            'title' => $title,
            'maker' => self::text($entry['maker'] ?? null, 300),
            'year' => is_int($year) && $year >= 1000 && $year <= 9999 ? $year : null,
            'image' => self::url($entry['image'] ?? null),
            'url' => self::url($entry['url'] ?? null),
            'at' => $at,
        ];
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function url(mixed $value): ?string
    {
        return is_string($value) && preg_match('#^https?://\S+$#iD', $value) === 1 && strlen($value) <= 2048 ? $value : null;
    }
}
