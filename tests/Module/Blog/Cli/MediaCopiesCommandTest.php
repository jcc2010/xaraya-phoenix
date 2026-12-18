<?php

declare(strict_types=1);

namespace Xaraya\Tests\Module\Blog\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Xaraya\Module\Blog\Media\MediaStore;
use Xaraya\Tests\Module\Blog\BlogTestCase;
use Xaraya\Tests\Module\Blog\Support\Images;

#[RequiresPhpExtension('gd')]
final class MediaCopiesCommandTest extends BlogTestCase
{
    public function testMakesTheCopiesAndCorrectsTurnedPhotos(): void
    {
        $app = $this->enableBlog();
        $blog = $this->nativeBlog($app);
        $store = $app->container()->get(MediaStore::class);
        $turned = $store->ingest($blog, Images::jpeg(1200, 600, 6), null, $this->now());
        $this->db($app)->update('media', ['width' => 1200, 'height' => 600], ['id' => $turned['id']]); // as 3.0.2 stored it
        $store->ingest($blog, Images::jpeg(1000, 500), null, $this->now());
        $store->ingest($blog, Images::png(100, 50), null, $this->now());
        $store->ingest($blog, Images::withChunk(Images::png(500, 400), 'acTL', pack('NN', 2, 0)), null, $this->now());

        [$code, $out, $err] = $this->xar(['media:copies', 'notes']);
        self::assertSame(0, $code, $err);
        self::assertSame("notes: 4 image(s) checked, 3 smaller copies ready, 1 left as the original, 1 size(s) corrected.\n", $out);
        $row = $store->find((string) $turned['id']) ?? self::fail();
        self::assertSame([600, 1200], [(int) $row['width'], (int) $row['height']]);
        self::assertCount(3, glob($this->tmp . '/copies/notes/*.jpg') ?: []);

        [, $out] = $this->xar(['media:copies', 'notes']);
        self::assertStringContainsString('0 size(s) corrected', $out);
    }

    public function testFailsWhenCopiesCannotBeWritten(): void
    {
        $app = $this->enableBlog();
        $app->container()->get(MediaStore::class)->ingest($this->nativeBlog($app), Images::png(500, 400), null, $this->now());
        file_put_contents($this->tmp . '/blocked', '');
        [$code, , $err] = $this->xar(['media:copies', 'notes'], $this->app(['blog.copies' => $this->tmp . '/blocked']));
        self::assertSame(1, $code);
        self::assertStringContainsString('1 could not be made', $err);
    }

    public function testNeedsAKnownHandle(): void
    {
        $this->enableBlog();
        self::assertSame(1, $this->xar(['media:copies'])[0]);
        self::assertSame(1, $this->xar(['media:copies', 'nope'])[0]);
    }
}
