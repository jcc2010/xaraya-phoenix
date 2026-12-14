<?php

declare(strict_types=1);

namespace Xaraya\Tests\Module\Blog\Media;

use Nyholm\Psr7\ServerRequest;
use Xaraya\Kernel\App;
use Xaraya\Module\Blog\Media\MediaStore;
use Xaraya\Module\Blog\Source\FetchResult;
use Xaraya\Module\Blog\Source\HttpFetcher;
use Xaraya\Module\Blog\Sync\Syncer;
use Xaraya\Tests\Module\Blog\BlogTestCase;
use Xaraya\Tests\Module\Blog\Support\FeedFactory;
use Xaraya\Tests\Module\Blog\Support\FixtureFetcher;

final class LocalMediaTest extends BlogTestCase
{
    private HttpFetcher $fetcher;

    /**
     * @param array<string, mixed> $overrides
     * @param list<array<string, mixed>> $now the source's `_athenana.now` list on page 1
     */
    private function seeded(string $media, array $overrides = [], array $now = []): App
    {
        $this->enableBlog();
        $app = $this->app($overrides);
        $blog = $this->blogs($app)->create([
            'handle' => 'src', 'mode' => 'mirror', 'source_url' => 'https://src.test/blog/src/feed.json',
            'source_format' => 'athena', 'media' => $media,
        ], $this->now());
        $items = FeedFactory::items(2);
        $items[0]['image'] = 'https://img.test/a.png';
        $items[1]['content_html'] = '<p>Look:</p><img src="https://img.test/inline.png" alt="">';
        $png = (string) base64_decode(MediaStoreTest::PNG, true);
        $pages = FeedFactory::pages($items);
        if ($now !== []) {
            $pages['https://src.test/blog/src/feed.json']['_athenana'] = ['now' => $now, 'now_url' => 'https://src.test/blog/src/now'];
        }
        $fetcher = FeedFactory::fetcher($pages)
            ->on('https://img.test/a.png', new FetchResult(200, $png))
            ->on('https://img.test/inline.png', new FetchResult(200, $png))
            ->on('https://img.test/now.png', new FetchResult(200, $png))
            ->on('https://img.test/gone.png', new FetchResult(404, ''));
        $this->fetcher = $fetcher;
        $app->container()->instance(HttpFetcher::class, $fetcher);
        $app->container()->get(Syncer::class)->sync($blog, true, $this->now());

        return $this->app($overrides);
    }

    public function testLocalBlogServesRewrittenMedia(): void
    {
        $app = $this->seeded('local');
        $feed = json_decode((string) $app->handle(new ServerRequest('GET', '/blog/src/feed.json'))->getBody(), true);
        $image = $feed['items'][0]['image'];
        self::assertMatchesRegularExpression('#^http://xar\.test/media/[0-9a-z]{26}\.png$#', $image);

        $single = json_decode((string) $app->handle(new ServerRequest('GET', '/s/' . substr($feed['items'][0]['id'], -26) . '.json'))->getBody(), true);
        self::assertSame($image, $single['image']);

        $rss = (string) $app->handle(new ServerRequest('GET', '/blog/src/feed.xml'))->getBody();
        self::assertStringContainsString('<media:content url="' . $image . '"', $rss);

        $file = $app->handle(new ServerRequest('GET', (string) parse_url($image, PHP_URL_PATH)));
        self::assertSame(200, $file->getStatusCode());
        self::assertSame('image/png', $file->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=31536000, immutable', $file->getHeaderLine('Cache-Control'));
        self::assertSame(base64_decode(MediaStoreTest::PNG, true), (string) $file->getBody());
        self::assertSame('nosniff', $file->getHeaderLine('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $file->getHeaderLine('Content-Security-Policy'));

        $id = substr((string) parse_url($image, PHP_URL_PATH), 7, 26);
        self::assertSame(404, $app->handle(new ServerRequest('GET', "/media/{$id}.jpg"))->getStatusCode(), 'wrong extension');
        self::assertSame(404, $app->handle(new ServerRequest('GET', '/media/01aaaaaaaaaaaaaaaaaaaaaaaa.png'))->getStatusCode());
    }

    public function testLocalBlogRewritesImagesInsidePostHtml(): void
    {
        $app = $this->seeded('local');
        $feed = json_decode((string) $app->handle(new ServerRequest('GET', '/blog/src/feed.json'))->getBody(), true);
        $html = (string) $feed['items'][1]['content_html'];
        self::assertMatchesRegularExpression('#^<p>Look:</p><img src="http://xar\.test/media/[0-9a-z]{26}\.png" alt="">$#', $html);
        preg_match('#src="([^"]+)"#', $html, $m);
        $local = $m[1];

        $rss = (string) $app->handle(new ServerRequest('GET', '/blog/src/feed.xml'))->getBody();
        self::assertStringContainsString(htmlspecialchars('<img src="' . $local . '"', ENT_XML1 | ENT_QUOTES), $rss);
        self::assertStringNotContainsString('img.test/inline.png', $rss);

        $id = substr((string) $feed['items'][1]['id'], -26);
        $page = (string) $app->handle(new ServerRequest('GET', '/s/' . $id))->getBody();
        self::assertStringContainsString('src="' . $local . '"', $page);
        self::assertStringNotContainsString('img.test/inline.png', $page);
    }

    public function testRemoteBlogKeepsInlineImages(): void
    {
        $app = $this->seeded('remote');
        $feed = json_decode((string) $app->handle(new ServerRequest('GET', '/blog/src/feed.json'))->getBody(), true);
        self::assertSame('<p>Look:</p><img src="https://img.test/inline.png" alt="">', $feed['items'][1]['content_html']);
    }

    public function testRemoteBlogKeepsSourceUrls(): void
    {
        $app = $this->seeded('remote');
        $feed = json_decode((string) $app->handle(new ServerRequest('GET', '/blog/src/feed.json'))->getBody(), true);
        self::assertSame('https://img.test/a.png', $feed['items'][0]['image']);
        self::assertDirectoryDoesNotExist($this->tmp . '/uploads/src');
    }

    public function testStorageFailureDoesNotAbortSync(): void
    {
        file_put_contents($this->tmp . '/notadir', 'x');
        $app = $this->seeded('local', ['blog.uploads' => $this->tmp . '/notadir']);
        $feed = json_decode((string) $app->handle(new ServerRequest('GET', '/blog/src/feed.json'))->getBody(), true);
        self::assertCount(2, $feed['items']);
        self::assertSame('https://img.test/a.png', $feed['items'][0]['image']);
    }

    public function testFullSyncBackfillsAfterSwitchingToLocal(): void
    {
        $app = $this->seeded('remote');
        $app->container()->instance(HttpFetcher::class, $this->fetcher);
        $repo = $this->blogs($app);
        $blog = $repo->update($repo->find('src') ?? throw new \RuntimeException(), ['media' => 'local'], $this->now());
        $app->container()->get(Syncer::class)->sync($blog, true, $this->now());
        $feed = json_decode((string) $app->handle(new ServerRequest('GET', '/blog/src/feed.json'))->getBody(), true);
        self::assertMatchesRegularExpression('#^http://xar\.test/media/[0-9a-z]{26}\.png$#', $feed['items'][0]['image']);
    }

    public function testSyncStoresTheNowCoversOfALocalBlog(): void
    {
        $now = [
            ['verb' => 'watching', 'title' => 'Stored', 'image' => 'https://img.test/now.png'],
            ['verb' => 'reading', 'title' => 'Gone', 'image' => 'https://img.test/gone.png'],
        ];
        $app = $this->seeded('local', [], $now);
        $blog = $this->blogs($app)->find('src') ?? throw new \RuntimeException();
        $stored = $app->container()->get(MediaStore::class)->lookup($blog->id, ['https://img.test/now.png', 'https://img.test/gone.png']);
        self::assertSame(['https://img.test/now.png'], array_keys($stored), 'a cover that fails stays remote; the sync goes on');
        $home = (string) $app->handle(new ServerRequest('GET', '/blog/src'))->getBody();
        self::assertMatchesRegularExpression('#<span class="now-cover"><img src="http://xar\.test/media/[0-9a-z]{26}\.png"#', $home);
        self::assertStringContainsString('<img src="https://img.test/gone.png"', $home);
    }

    public function testRemoteBlogLeavesNowCoversAlone(): void
    {
        $app = $this->seeded('remote', [], [['title' => 'Remote', 'image' => 'https://img.test/now.png']]);
        $blog = $this->blogs($app)->find('src') ?? throw new \RuntimeException();
        self::assertSame([], $app->container()->get(MediaStore::class)->lookup($blog->id, ['https://img.test/now.png']));
        self::assertStringContainsString('<img src="https://img.test/now.png"', (string) $app->handle(new ServerRequest('GET', '/blog/src'))->getBody());
    }

    public function testADeadCoverIsTriedOncePerListNotEverySync(): void
    {
        $app = $this->seeded('local', [], [['title' => 'Gone', 'image' => 'https://img.test/gone.png']]);
        $count = static fn(FixtureFetcher $f): int => count(array_filter($f->requests, static fn(array $r): bool => $r['url'] === 'https://img.test/gone.png'));
        $fetcher = $this->fetcher;
        self::assertInstanceOf(FixtureFetcher::class, $fetcher);
        self::assertSame(1, $count($fetcher));
        $app->container()->instance(HttpFetcher::class, $fetcher);
        $blog = $this->blogs($app)->find('src') ?? throw new \RuntimeException();
        $app->container()->get(Syncer::class)->sync($blog, false, $this->now());
        self::assertSame(1, $count($fetcher), 'an unchanged list is not fetched again');
        $app->container()->get(Syncer::class)->sync($blog, true, $this->now());
        self::assertSame(2, $count($fetcher), 'a full sync retries');
    }
}
