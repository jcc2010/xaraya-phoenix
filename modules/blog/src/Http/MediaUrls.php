<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\Http;

use Xaraya\Kernel\Routing\UrlGenerator;
use Xaraya\Module\Blog\Blog;
use Xaraya\Module\Blog\Media\ImageCopies;
use Xaraya\Module\Blog\Media\MediaLocalizer;
use Xaraya\Module\Blog\Media\MediaStore;
use Xaraya\Module\Blog\Post\Post;

final class MediaUrls
{
    public function __construct(
        private readonly MediaStore $store,
        private readonly UrlGenerator $urls,
        private readonly ImageCopies $copies,
    ) {}

    /**
     * @param list<Post> $posts
     * @return array<string, string> source media URL => absolute local URL
     */
    public function map(Blog $blog, array $posts): array
    {
        $sources = [];
        foreach ($posts as $post) {
            array_push($sources, ...MediaLocalizer::urls($post));
        }

        return $this->mapUrls($blog, $sources);
    }

    /**
     * @param list<string> $urls
     * @return array<string, string> source media URL => absolute local URL, for the URLs stored locally
     */
    public function mapUrls(Blog $blog, array $urls): array
    {
        if ($blog->media !== 'local' || $urls === []) {
            return [];
        }
        $map = [];
        foreach ($this->store->lookup($blog->id, array_values(array_unique($urls))) as $url => $media) {
            $map[$url] = $this->url($media['id'], $media['ext']);
        }

        return $map;
    }

    /**
     * The smaller copies pages may offer for the pictures of photo posts. Feeds don't use this.
     *
     * @param list<Post> $posts
     * @param array<string, string> $media from map()
     * @return array<string, array{srcset: string, width: int, height: int}> by the URL the page shows; a picture without copies is left out
     */
    public function pictures(array $posts, array $media): array
    {
        $shown = [];
        foreach ($posts as $post) {
            foreach ($post->kind === 'photo' ? MediaLocalizer::pictures($post) : [] as $url) {
                $url = $media[$url] ?? $url;
                if (preg_match('#/media/([0-9a-hjkmnp-tv-z]{26})\.([a-z0-9]{2,5})$#D', $url, $m) === 1 && $url === $this->url($m[1], $m[2])) {
                    $shown[$m[1]] = $url;
                }
            }
        }
        $out = [];
        foreach ($this->store->findMany(array_map(strval(...), array_keys($shown))) as $id => $row) {
            $width = (int) $row['width'];
            $choices = [];
            foreach ($this->copies->widths($row) as $copy) {
                $choices[] = $this->urls->generate('blog.media.copy', ['id' => $id, 'width' => $copy, 'ext' => MediaStore::TYPES[(string) $row['mime']]], true) . " {$copy}w";
            }
            if ($choices === []) {
                continue;
            }
            if ($width <= max(ImageCopies::WIDTHS)) {
                $choices[] = "{$shown[$id]} {$width}w";
            }
            $out[$shown[$id]] = ['srcset' => implode(', ', $choices), 'width' => $width, 'height' => (int) $row['height']];
        }

        return $out;
    }

    private function url(string $id, string $ext): string
    {
        return $this->urls->generate('blog.media', ['id' => $id, 'ext' => $ext], true);
    }
}
