<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\Http;

use Xaraya\Kernel\Routing\UrlGenerator;
use Xaraya\Module\Blog\Blog;
use Xaraya\Module\Blog\Media\MediaLocalizer;
use Xaraya\Module\Blog\Media\MediaStore;
use Xaraya\Module\Blog\Post\Post;

final class MediaUrls
{
    public function __construct(private readonly MediaStore $store, private readonly UrlGenerator $urls) {}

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
            $map[$url] = $this->urls->generate('blog.media', ['id' => $media['id'], 'ext' => $media['ext']], true);
        }

        return $map;
    }
}
