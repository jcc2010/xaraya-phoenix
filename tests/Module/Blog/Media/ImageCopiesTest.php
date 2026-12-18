<?php

declare(strict_types=1);

namespace Xaraya\Tests\Module\Blog\Media;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Xaraya\Module\Blog\Media\ImageCopies;
use Xaraya\Tests\Module\Blog\Support\Images;

#[RequiresPhpExtension('gd')]
final class ImageCopiesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/xar-copies-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/uploads/pics', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['copies/pics', 'copies', 'uploads/pics', 'uploads', ''] as $sub) {
            $dir = rtrim("{$this->dir}/{$sub}", '/');
            array_map(static fn(string $f): bool => is_file($f) && unlink($f), glob("{$dir}/{,.}*", GLOB_BRACE) ?: []);
            @rmdir($dir);
        }
    }

    private function copies(float $wait = 0.2): ImageCopies
    {
        return new ImageCopies("{$this->dir}/uploads", "{$this->dir}/copies", new NullLogger(), $wait);
    }

    /** @return array<string, mixed> a media row for $bytes, stored as pics/a.$ext */
    private function row(string $bytes, string $ext, ?int $width = null, ?int $height = null): array
    {
        file_put_contents("{$this->dir}/uploads/pics/a.{$ext}", $bytes);
        $size = [$width, $height];
        if ($width === null || $height === null) {
            $size = getimagesizefromstring($bytes) ?: self::fail('not an image');
        }

        return ['path' => "pics/a.{$ext}", 'mime' => ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'][$ext], 'width' => $size[0], 'height' => $size[1]];
    }

    public function testOffersOnlyWidthsBelowTheImagesOwn(): void
    {
        $copies = $this->copies();
        $jpeg = static fn(?int $w, ?int $h): array => ['path' => 'x.jpg', 'mime' => 'image/jpeg', 'width' => $w, 'height' => $h];
        self::assertSame([480, 960, 1600], $copies->widths($jpeg(4032, 3024)));
        self::assertSame([480, 960], $copies->widths($jpeg(1600, 900)));
        self::assertSame([], $copies->widths($jpeg(480, 4000)));
        self::assertSame([], $copies->widths($jpeg(null, null)));
        self::assertSame([], $copies->widths($jpeg(6000, 5000)), '30 megapixels are never decoded');
        self::assertSame([480], $copies->widths(['mime' => 'image/webp'] + $jpeg(500, 500)));
        foreach (['image/gif', 'image/avif', 'audio/mpeg'] as $mime) {
            self::assertSame([], $copies->widths(['mime' => $mime] + $jpeg(4000, 3000)));
        }
    }

    public function testMakesASmallerCopyOnceInTheSameFormat(): void
    {
        foreach (['jpg' => Images::jpeg(1000, 500), 'png' => Images::png(1000, 500), 'webp' => Images::webp(1000, 500)] as $ext => $bytes) {
            $row = $this->row($bytes, $ext);
            $copy = $this->copies()->copy($row, 480);
            self::assertSame("{$this->dir}/copies/pics/a-480.{$ext}", $copy->path);
            $info = getimagesize((string) $copy->path) ?: self::fail('not an image');
            self::assertSame([480, 240, $row['mime']], [$info[0], $info[1], $info['mime']]);
            self::assertLessThan(strlen($bytes), filesize((string) $copy->path));
            unlink("{$this->dir}/uploads/pics/a.{$ext}");
            self::assertSame($copy->path, $this->copies()->copy($row, 480)->path, 'the stored copy is served');
        }
    }

    public function testTurnsTheCopyTheWayThePhotoIsShown(): void
    {
        // Corners of the shown picture, from red, green / blue, white as stored: [top left, top right, bottom left].
        $corners = [2 => 'grw', 3 => 'wbg', 4 => 'bwr', 5 => 'rbg', 6 => 'brw', 7 => 'wgb', 8 => 'gwr'];
        foreach ($corners as $orientation => $expected) {
            @unlink("{$this->dir}/copies/pics/a-480.jpg");
            $turned = $orientation >= 5;
            $row = $this->row(Images::jpeg(1200, 600, $orientation), 'jpg', $turned ? 600 : 1200, $turned ? 1200 : 600);
            $copy = imagecreatefromjpeg((string) $this->copies()->copy($row, 480)->path) ?: self::fail("orientation {$orientation}");
            [$w, $h] = [imagesx($copy), imagesy($copy)];
            self::assertSame($turned ? [480, 960] : [480, 240], [$w, $h]);
            $at = static function (int $x, int $y) use ($copy): string {
                $c = (int) imagecolorat($copy, $x, $y);
                [$r, $g, $b] = [$c >> 16 & 255, $c >> 8 & 255, $c & 255];

                return min($r, $g, $b) > 150 ? 'w' : ['r', 'g', 'b'][(int) array_search(max($r, $g, $b), [$r, $g, $b], true)];
            };
            self::assertSame($expected, $at(40, 40) . $at($w - 40, 40) . $at(40, $h - 40), "orientation {$orientation}");
        }
    }

    public function testCarriesTheColourProfileButNoExif(): void
    {
        $path = (string) $this->copies()->copy($this->row(Images::jpeg(1000, 500, 3, true), 'jpg'), 480)->path;
        $bytes = (string) file_get_contents($path);
        self::assertStringContainsString(Images::ICC, $bytes);
        self::assertStringNotContainsString('Exif', $bytes);
        self::assertNotFalse(@imagecreatefromstring($bytes));

        $png = Images::withChunk(Images::png(1000, 500), 'gAMA', pack('N', 45455));
        $copy = (string) file_get_contents((string) $this->copies()->copy($this->row($png, 'png'), 480)->path);
        self::assertStringContainsString('gAMA', $copy);
        self::assertNotFalse(@imagecreatefromstring($copy));
    }

    public function testKeepsTransparency(): void
    {
        $image = imagecreatetruecolor(1000, 500);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        for ($x = 0; $x < 1000; $x++) {
            imageline($image, $x, 0, $x, 499, ($x < 500 ? 127 << 24 : 0) | ($x * 7919 & 0xFFFFFF));
        }
        ob_start();
        imagepng($image);
        $copy = imagecreatefrompng((string) $this->copies()->copy($this->row((string) ob_get_clean(), 'png'), 480)->path) ?: self::fail();
        self::assertSame(127, (int) imagecolorat($copy, 10, 10) >> 24 & 127);
        self::assertSame(0, (int) imagecolorat($copy, 470, 10) >> 24 & 127);
    }

    public function testLeavesPicturesItWouldSpoilAloneAndRemembers(): void
    {
        $webp = Images::webp(1000, 500);
        $cases = [
            'animated PNG' => ['png', Images::withChunk(Images::png(1000, 500), 'acTL', pack('NN', 2, 0))],
            'animated WebP' => ['webp', Images::extendedWebp($webp, 'ANIM', "\0\0\0\0\0\0")],
            'turned PNG' => ['png', Images::withChunk(Images::png(1000, 500), 'eXIf', Images::tiff(6))],
            'WebP with a profile' => ['webp', Images::extendedWebp($webp, 'ICCP', 'abcd')],
            'PNG with one see-through colour' => ['png', self::keyed()],
            'cut short' => ['png', substr(Images::png(1000, 500), 0, 200)],
        ];
        foreach ($cases as $name => [$ext, $bytes]) {
            $copy = $this->copies()->copy($this->row($bytes, $ext, 1000, 500), 480);
            self::assertNull($copy->path, $name);
            self::assertTrue($copy->permanent, $name);
            self::assertFileExists("{$this->dir}/copies/pics/a-480.{$ext}.none", $name);
            unlink("{$this->dir}/uploads/pics/a.{$ext}");
            self::assertTrue($this->copies()->copy($this->row('', $ext, 1000, 500), 480)->permanent, "{$name}: not tried again");
            unlink("{$this->dir}/copies/pics/a-480.{$ext}.none");
        }
    }

    public function testMeasuresTheFileItselfBeforeDecodingIt(): void
    {
        // The row says 1000 px; the header says 60,000 × 60,000. Decoding would need 14 GB.
        $png = Images::png(10, 10);
        $ihdr = 'IHDR' . pack('NN', 60000, 60000) . substr($png, 24, 5);
        $bomb = substr($png, 0, 12) . $ihdr . pack('N', crc32($ihdr)) . substr($png, 33);
        $copy = $this->copies()->copy($this->row($bomb, 'png', 1000, 500), 480);
        self::assertNull($copy->path);
        self::assertTrue($copy->permanent);
    }

    public function testACopyThatSavesNothingIsNotKept(): void
    {
        // Black and white noise takes one bit a pixel; the copy's greys take far more.
        $image = imagecreate(500, 500) ?: self::fail();
        imagecolorallocate($image, 0, 0, 0);
        $white = (int) imagecolorallocate($image, 255, 255, 255);
        mt_srand(3);
        for ($i = 0; $i < 125_000; $i++) {
            imagesetpixel($image, mt_rand(0, 499), mt_rand(0, 499), $white);
        }
        ob_start();
        imagepng($image);
        $copy = $this->copies()->copy($this->row((string) ob_get_clean(), 'png'), 480);
        self::assertNull($copy->path);
        self::assertTrue($copy->permanent);
    }

    public function testABusyResizerIsNotPermanent(): void
    {
        $row = $this->row(Images::jpeg(1000, 500), 'jpg');
        mkdir($this->dir . '/copies');
        $lock = fopen($this->dir . '/copies/.lock', 'c') ?: self::fail();
        flock($lock, LOCK_EX);
        $copy = $this->copies(0.2)->copy($row, 480);
        self::assertNull($copy->path);
        self::assertFalse($copy->permanent);
        flock($lock, LOCK_UN);
        self::assertNotNull($this->copies()->copy($row, 480)->path);
    }

    public function testAnUnwritableDirectoryIsNotPermanent(): void
    {
        $row = $this->row(Images::jpeg(1000, 500), 'jpg');
        file_put_contents($this->dir . '/copies', 'a file');
        $copy = $this->copies()->copy($row, 480);
        self::assertNull($copy->path);
        self::assertFalse($copy->permanent);
    }

    /** An RGB PNG without alpha whose pure black is transparent (a tRNS chunk). */
    private static function keyed(): string
    {
        $image = Images::picture(1000, 500);
        imagefilledrectangle($image, 0, 0, 200, 200, 0);
        imagesavealpha($image, false);
        imagecolortransparent($image, 0);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
