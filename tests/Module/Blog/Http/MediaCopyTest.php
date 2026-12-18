<?php

declare(strict_types=1);

namespace Xaraya\Tests\Module\Blog\Http;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\ResponseInterface;
use Xaraya\Kernel\App;
use Xaraya\Module\Blog\Media\MediaStore;
use Xaraya\Module\Blog\Media\MediaUploader;
use Xaraya\Tests\Module\Blog\Support\Images;

/** Smaller copies: the /media/{id}-{width}.{ext} route, and the srcset that photo posts offer. */
#[RequiresPhpExtension('gd')]
final class MediaCopyTest extends BlogPageTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = $this->enableBlog();
        $this->nativeBlog($this->app);
    }

    /** @return array<string, mixed> */
    private function stored(string $bytes, ?string $sourceUrl = null): array
    {
        $blog = $this->blogs($this->app)->find('notes') ?? self::fail();

        return $this->app->container()->get(MediaStore::class)->ingest($blog, $bytes, $sourceUrl, $this->now());
    }

    private function fetch(string $uri): ResponseInterface
    {
        return $this->app()->handle(new ServerRequest('GET', $uri));
    }

    public function testServesASmallerCopyWithTheOriginalsHeaders(): void
    {
        $bytes = Images::jpeg(1000, 500);
        $id = $this->stored($bytes)['id'];
        $response = $this->fetch("/media/{$id}-480.jpg");
        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertSame([480, 240], array_slice(getimagesizefromstring($body) ?: [], 0, 2));
        self::assertLessThan(strlen($bytes), strlen($body));
        self::assertSame((string) strlen($body), $response->getHeaderLine('Content-Length'));
        $original = $this->fetch("/media/{$id}.jpg");
        foreach (['Content-Type', 'Cache-Control', 'X-Content-Type-Options', 'Content-Security-Policy'] as $header) {
            self::assertSame($original->getHeaderLine($header), $response->getHeaderLine($header), $header);
        }
        self::assertSame($body, (string) $this->fetch("/media/{$id}-480.jpg")->getBody());
        self::assertCount(1, glob($this->tmp . '/copies/notes/*') ?: [], 'one copy however often it is asked for');
    }

    public function testOnlyTheOfferedWidthsExist(): void
    {
        $id = $this->stored(Images::jpeg(1000, 500))['id'];
        foreach (["{$id}-1600.jpg", "{$id}-481.jpg", "{$id}-0480.jpg", "{$id}-.jpg", "{$id}-480.png", '01aaaaaaaaaaaaaaaaaaaaaaaa-480.jpg'] as $name) {
            self::assertSame(404, $this->fetch('/media/' . $name)->getStatusCode(), $name);
        }
        self::assertDirectoryDoesNotExist($this->tmp . '/copies');
    }

    public function testSendsToTheOriginalWhenThereIsNoCopy(): void
    {
        $id = $this->stored(Images::withChunk(Images::png(1000, 500), 'acTL', pack('NN', 2, 0)))['id'];
        $response = $this->fetch("/media/{$id}-480.png");
        self::assertSame(302, $response->getStatusCode());
        self::assertSame("/media/{$id}.png", $response->getHeaderLine('Location'));
        self::assertSame('public, max-age=86400', $response->getHeaderLine('Cache-Control'));

        $id = $this->stored(Images::jpeg(1000, 500))['id'];
        file_put_contents($this->tmp . '/blocked', '');
        $response = $this->app(['blog.copies' => $this->tmp . '/blocked'])->handle(new ServerRequest('GET', "/media/{$id}-480.jpg"));
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'), 'a full disk may be mended');
    }

    public function testNewRotatedPhotosAreStoredWithTheSizeTheyAreShownAt(): void
    {
        $row = $this->stored(Images::jpeg(1000, 500, 6));
        self::assertSame([500, 1000], [(int) $row['width'], (int) $row['height']]);
    }

    public function testPhotoPostsOfferTheCopies(): void
    {
        $uploader = $this->app->container()->get(MediaUploader::class);
        $wide = $uploader->url($this->stored(Images::jpeg(1700, 850)));
        $small = $uploader->url($this->stored(Images::png(300, 200)));
        $blog = $this->blogs($this->app)->find('notes') ?? self::fail();
        $single = $this->addPost($this->app, $blog, self::postRecord(1, ['kind' => 'photo', 'image' => $wide]));
        $gallery = $this->addPost($this->app, $blog, self::postRecord(2, ['kind' => 'photo', 'image' => $wide, 'doc' => ['_athenana' => ['images' => [
            ['url' => $wide, 'width' => 1700, 'height' => 850], ['url' => $small, 'width' => 300, 'height' => 200], ['url' => 'https://far.test/a.jpg', 'width' => 4000, 'height' => 3000],
        ]]]]));
        $stem = substr($wide, 0, -4);
        $srcset = "srcset=\"{$stem}-480.jpg 480w, {$stem}-960.jpg 960w, {$stem}-1600.jpg 1600w\"";

        [, $html] = $this->both("/s/{$single}");
        self::assertStringContainsString("<img src=\"{$wide}\" alt=\"\" loading=\"lazy\" referrerpolicy=\"no-referrer\" width=\"1700\" height=\"850\" {$srcset} sizes=\"(min-width: 72rem) 50rem,", $html);
        self::assertSame(200, $this->fetch((string) parse_url("{$stem}-1600.jpg", PHP_URL_PATH))->getStatusCode());

        [, $html] = $this->both("/s/{$gallery}");
        self::assertStringContainsString("{$srcset} sizes=\"(min-width: 24rem) 20rem,", $html);
        self::assertSame(1, substr_count(self::main($html), 'srcset='), 'not for small or remote pictures');
        [, $html] = $this->both('/blog/notes');
        self::assertSame(2, substr_count(self::main($html), 'srcset='));

        $feed = (string) $this->fetch('/blog/notes/feed.json')->getBody();
        self::assertStringNotContainsString('-480.jpg', $feed);
        self::assertStringNotContainsString('-480.jpg', (string) $this->fetch('/blog/notes/feed.xml')->getBody());
    }

    public function testAPictureUnder1600PixelsIsItsOwnLargestChoice(): void
    {
        $app = $this->app;
        $this->stored(Images::jpeg(1000, 500), 'https://img.test/a.jpg');
        $blog = $this->blogs($app)->update($this->blogs($app)->find('notes') ?? self::fail(), ['media' => 'local'], $this->now());
        $id = $this->addPost($app, $blog, self::postRecord(1, ['kind' => 'photo', 'image' => 'https://img.test/a.jpg']));
        [, $html] = $this->both("/s/{$id}");
        self::assertMatchesRegularExpression('#srcset="\S+/media/(\w{26})-480\.jpg 480w, \S+/media/\1-960\.jpg 960w, \S+/media/\1\.jpg 1000w"#', $html);
    }
}
