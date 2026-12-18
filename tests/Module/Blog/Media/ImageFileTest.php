<?php

declare(strict_types=1);

namespace Xaraya\Tests\Module\Blog\Media;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Xaraya\Module\Blog\Media\ImageFile;
use Xaraya\Tests\Module\Blog\Support\Images;

#[RequiresPhpExtension('gd')]
final class ImageFileTest extends TestCase
{
    private static function read(string $bytes): ImageFile
    {
        return ImageFile::read($bytes) ?? self::fail('not read');
    }

    public function testReadsAPlainImageOfEachType(): void
    {
        foreach (['image/jpeg' => Images::jpeg(40, 20), 'image/png' => Images::png(40, 20), 'image/webp' => Images::webp(40, 20)] as $mime => $bytes) {
            $file = self::read($bytes);
            self::assertSame([$mime, 40, 20, 1, false, ''], [$file->mime, $file->width, $file->height, $file->orientation, $file->animated, $file->profile]);
            self::assertSame([40, 20], $file->displaySize());
        }
    }

    public function testOrientationSwapsTheDisplayedSizeOfAQuarterTurn(): void
    {
        foreach ([1 => [40, 20], 2 => [40, 20], 3 => [40, 20], 4 => [40, 20], 5 => [20, 40], 6 => [20, 40], 7 => [20, 40], 8 => [20, 40]] as $orientation => $size) {
            $file = self::read(Images::jpeg(40, 20, $orientation));
            self::assertSame($orientation, $file->orientation);
            self::assertSame($size, $file->displaySize());
        }
    }

    public function testReadsBothByteOrdersAndIgnoresBadOrientations(): void
    {
        $png = Images::png(4, 4);
        self::assertSame(6, self::read(Images::withChunk($png, 'eXIf', Images::tiff(6)))->orientation);
        self::assertSame(6, self::read(Images::withChunk($png, 'eXIf', Images::tiff(6, false)))->orientation);
        self::assertSame(8, self::read(Images::extendedWebp(Images::webp(4, 4), 'EXIF', Images::tiff(8)))->orientation);
        foreach ([Images::tiff(0), Images::tiff(9), '', 'MM', "MM\0*\xFF\xFF\xFF\xFF", substr(Images::tiff(6), 0, 14), "II*\0" . pack('V', 8) . "\xFF\xFF"] as $tiff) {
            self::assertSame(1, self::read(Images::withChunk($png, 'eXIf', $tiff))->orientation);
        }
    }

    public function testFindsAnimation(): void
    {
        self::assertTrue(self::read(Images::withChunk(Images::png(4, 4), 'acTL', pack('NN', 2, 0)))->animated);
        self::assertTrue(self::read(Images::extendedWebp(Images::webp(4, 4), 'ANIM', "\0\0\0\0\0\0"))->animated);
    }

    public function testKeepsTheColourProfile(): void
    {
        self::assertStringContainsString(Images::ICC, self::read(Images::jpeg(8, 8, profile: true))->profile);
        self::assertStringContainsString("iCCPp3\0", self::read(Images::withChunk(Images::png(8, 8), 'iCCP', "p3\0\0x"))->profile);
        self::assertNotSame('', self::read(Images::extendedWebp(Images::webp(8, 8), 'ICCP', 'abc'))->profile);
    }

    public function testRefusesWhatIsNotAnImageAndSurvivesTruncation(): void
    {
        self::assertNull(ImageFile::read(''));
        self::assertNull(ImageFile::read('<svg/>'));
        foreach ([Images::jpeg(40, 20, 6, true), Images::withChunk(Images::png(40, 20), 'eXIf', Images::tiff(6)), Images::extendedWebp(Images::webp(40, 20), 'EXIF', Images::tiff(6))] as $bytes) {
            for ($length = 0; $length < min(400, strlen($bytes)); $length++) {
                $file = ImageFile::read(substr($bytes, 0, $length));
                self::assertTrue($file === null || in_array($file->orientation, [1, 6], true));
            }
        }
    }
}
