<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\Media;

use DateTimeImmutable;
use Xaraya\Module\Blog\Blog;
use Xaraya\Module\Blog\Post\Post;
use Xaraya\Module\Blog\Post\PostRecord;

final class MediaLocalizer
{
    public function __construct(private readonly MediaStore $store) {}

    /** @return list<string> */
    public static function urls(PostRecord|Post $post): array
    {
        $doc = $post->doc;
        $urls = self::pictures($post);
        $urls[] = self::at($doc, '_video', 'thumbnail');
        $urls[] = self::at($doc, '_athenana', 'podcast', 'cover');
        foreach (self::listAt($doc, 'attachments') as $attachment) {
            $urls[] = is_array($attachment) ? ($attachment['url'] ?? null) : null;
        }
        array_push($urls, ...InlineImages::sources($post->contentHtml ?? ''));
        $comment = self::at($doc, '_athenana', 'comment');
        if (is_string($comment)) {
            array_push($urls, ...InlineImages::sources($comment));
        }

        return self::valid($urls);
    }

    /** @return list<string> the URLs of a post's main image and its gallery */
    public static function pictures(PostRecord|Post $post): array
    {
        $urls = [$post->image];
        foreach (self::listAt($post->doc, '_athenana', 'images') as $image) {
            $urls[] = is_array($image) ? ($image['url'] ?? null) : null;
        }

        return self::valid($urls);
    }

    /**
     * @param list<mixed> $urls
     * @return list<string>
     */
    private static function valid(array $urls): array
    {
        $valid = array_filter($urls, static fn(mixed $url): bool => is_string($url) && preg_match('#^https?://#i', $url) === 1);

        return array_values(array_unique($valid));
    }

    /**
     * Stores URLs that are not a post's own (the blog's Now covers); failures are logged by the store.
     *
     * @param list<string> $urls
     */
    public function localizeUrls(Blog $blog, array $urls, DateTimeImmutable $now): int
    {
        $stored = 0;
        foreach ($urls as $url) {
            if ($this->store->localize($blog, $url, $now) !== null) {
                $stored++;
            }
        }

        return $stored;
    }

    public function localize(Blog $blog, PostRecord $record, DateTimeImmutable $now): int
    {
        $stored = 0;
        foreach (self::urls($record) as $url) {
            if ($this->store->localize($blog, $url, $now) !== null) {
                $stored++;
            }
        }

        return $stored;
    }

    /** @param array<mixed> $data */
    private static function at(array $data, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function listAt(array $data, string ...$keys): array
    {
        $value = self::at($data, ...$keys);

        return is_array($value) ? $value : [];
    }
}
