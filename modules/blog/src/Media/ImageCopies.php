<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\Media;

use GdImage;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Smaller copies of stored images, made once on first request and kept under $directory. The work is bounded: only
 * WIDTHS exist, an image is measured before it is decoded, and one resize runs at a time.
 *
 * Without GD (or its support for a type) no copy is offered and pages show the original.
 */
final class ImageCopies
{
    /** The only widths there are, in pixels. The blog.media.copy route lists the same ones. */
    public const WIDTHS = [480, 960, 1600];

    /** The most pixels GD is given to decode: a 24-megapixel phone photo fits. */
    public const MAX_PIXELS = 25_000_000;

    /** Memory GD may take per source pixel: 4 for the image, and as much again while reading a PNG. */
    private const BYTES_PER_PIXEL = 9;

    private const HEADROOM = 32_000_000;

    /** @param float $wait seconds to wait for another resize to finish */
    public function __construct(
        private readonly string $uploads,
        private readonly string $directory,
        private readonly LoggerInterface $logger,
        private readonly float $wait = 5.0,
    ) {}

    /**
     * The widths a page may offer for a media row: those below the image's own. Reads no file.
     *
     * @param array<string, mixed> $row
     * @return list<int>
     */
    public function widths(array $row): array
    {
        $width = (int) ($row['width'] ?? 0);
        $height = (int) ($row['height'] ?? 0);
        if (!self::supports((string) $row['mime']) || $width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            return [];
        }

        return array_values(array_filter(self::WIDTHS, static fn(int $w): bool => $w < $width));
    }

    /**
     * The copy of a media row's file at one of WIDTHS, made now if it isn't there yet.
     *
     * @param array<string, mixed> $row
     */
    public function copy(array $row, int $width): ImageCopy
    {
        $path = (string) $row['path'];
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $target = rtrim($this->directory, '/') . '/' . substr($path, 0, -strlen($extension) - 1) . "-{$width}.{$extension}";
        $known = self::known($target);
        if ($known !== null) {
            return $known;
        }
        if (!in_array($width, $this->widths($row), true)) {
            return new ImageCopy(null, self::supports((string) $row['mime'])); // GD may be installed later
        }
        $lock = null;
        try {
            $lock = $this->lock(dirname($target));
            if ($lock === null) {
                return new ImageCopy(null, false);
            }
            clearstatcache(true);
            $known = self::known($target); // another request may have made it while this one waited
            if ($known !== null) {
                return $known;
            }
            $bytes = @file_get_contents(rtrim($this->uploads, '/') . '/' . $path);
            if ($bytes === false) {
                throw new RuntimeException('the original cannot be read');
            }
            $copy = self::resize($bytes, $width);
            // A copy that saves nothing is as useless as one that can't be made: an empty marker remembers both.
            $useful = $copy !== null && strlen($copy) < strlen($bytes);
            self::write($useful ? $target : $target . '.none', $useful ? $copy : '');

            return new ImageCopy($useful ? $target : null);
        } catch (Throwable $e) {
            $this->logger->warning('No {width} px copy of {path}: {reason}', ['width' => $width, 'path' => $path, 'reason' => $e->getMessage()]);

            return new ImageCopy(null, false);
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private static function known(string $target): ?ImageCopy
    {
        return match (true) {
            is_file($target) => new ImageCopy($target),
            is_file($target . '.none') => new ImageCopy(null),
            default => null,
        };
    }

    private static function supports(string $mime): bool
    {
        return function_exists('imagetypes') && match ($mime) {
            'image/jpeg' => (imagetypes() & IMG_JPG) !== 0,
            'image/png' => (imagetypes() & IMG_PNG) !== 0,
            'image/webp' => (imagetypes() & IMG_WEBP) !== 0,
            default => false, // a GIF may be animated, and an AVIF is small already and slow to write
        };
    }

    /** @return resource|null the lock every resize on this site takes, or null when it stays taken */
    private function lock(string $targetDirectory)
    {
        if (!is_dir($targetDirectory) && !@mkdir($targetDirectory, 0775, true) && !is_dir($targetDirectory)) {
            throw new RuntimeException("cannot create {$targetDirectory}");
        }
        $handle = @fopen(rtrim($this->directory, '/') . '/.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException("cannot open the lock file in {$this->directory}");
        }
        $until = microtime(true) + $this->wait;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) {
                fclose($handle);

                return null;
            }
            usleep(50_000);
        }

        return $handle;
    }

    private static function write(string $file, string $bytes): void
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $bytes) !== strlen($bytes) || !@rename($tmp, $file)) {
            @unlink($tmp);

            throw new RuntimeException("cannot write {$file}");
        }
    }

    /**
     * The picture $width pixels wide as shown, in the same format, or null when a copy would spoil it.
     *
     * @throws RuntimeException when the memory it needs isn't available
     */
    private static function resize(string $bytes, int $width): ?string
    {
        $file = ImageFile::read($bytes);
        $jpeg = $file?->mime === 'image/jpeg';
        if (
            $file === null || !self::supports($file->mime)
            || $file->width * $file->height > self::MAX_PIXELS
            || $file->displaySize()[0] <= $width
            || $file->animated // GD keeps one frame
            || $file->channels === 4 // a CMYK JPEG: GD gets its colours wrong
            || (!$jpeg && $file->orientation !== 1) // browsers differ on these
            || ($file->mime === 'image/webp' && $file->profile !== '') // GD can't write it back
        ) {
            return null;
        }
        $limit = self::reserve($file->width * $file->height * self::BYTES_PER_PIXEL + self::HEADROOM);
        try {
            $source = @imagecreatefromstring($bytes);
            if ($source === false || (imageistruecolor($source) && imagecolortransparent($source) >= 0)) {
                return null; // unreadable, or one colour marked see-through, which resampling would paint solid
            }
            $sideways = $jpeg && $file->orientation >= 5;
            // The small copy is turned, not the large original, so GD never holds two large images.
            [$w, $h] = $sideways
                ? [max(1, (int) round($width * $file->width / $file->height)), max(1, $width)]
                : [max(1, $width), max(1, (int) round($width * $file->height / $file->width))];
            $copy = imagecreatetruecolor($w, $h);
            imagealphablending($copy, false);
            imagesavealpha($copy, true);
            imagecopyresampled($copy, $source, 0, 0, 0, 0, $w, $h, $file->width, $file->height);
            unset($source);

            return self::withProfile(self::encode($jpeg ? self::upright($copy, $file->orientation) : $copy, $file->mime), $file);
        } finally {
            unset($source, $copy);
            if ($limit !== null) {
                @ini_set('memory_limit', $limit);
            }
        }
    }

    /**
     * Makes room for $bytes more, raising memory_limit if need be.
     *
     * @return ?string the limit to put back afterwards
     */
    private static function reserve(int $bytes): ?string
    {
        $old = (string) ini_get('memory_limit');
        $limit = ini_parse_quantity($old);
        $needed = memory_get_usage() + $bytes;
        if ($limit <= 0 || $limit >= $needed) {
            return null;
        }
        @ini_set('memory_limit', (string) $needed);
        if (ini_parse_quantity((string) ini_get('memory_limit')) < $needed) {
            @ini_set('memory_limit', $old);

            throw new RuntimeException("it needs {$needed} bytes of memory and memory_limit is {$old}");
        }

        return $old;
    }

    /** Applies an EXIF orientation, which the copy's file no longer carries. */
    private static function upright(GdImage $image, int $orientation): GdImage
    {
        $turn = [3 => 180, 5 => 270, 6 => 270, 7 => 270, 8 => 90][$orientation] ?? 0; // counter-clockwise
        if ($turn !== 0) {
            $turned = imagerotate($image, $turn, 0);
            if ($turned === false) {
                throw new RuntimeException('GD could not turn it');
            }
            $image = $turned;
        }
        if ($orientation === 2 || $orientation === 5) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4 || $orientation === 7) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        return $image;
    }

    private static function encode(GdImage $image, string $mime): string
    {
        ob_start();
        try {
            $ok = match ($mime) {
                'image/png' => imagepng($image, null, 6),
                'image/webp' => imagewebp($image, null, 80),
                default => imageinterlace($image, true) && imagejpeg($image, null, 82),
            };
        } finally {
            $bytes = (string) ob_get_clean();
        }
        if (!$ok || $bytes === '') {
            throw new RuntimeException("GD could not write {$mime}");
        }

        return $bytes;
    }

    /** Puts the original's colour profile back: after a JPEG's start marker, or after a PNG's IHDR chunk. */
    private static function withProfile(string $copy, ImageFile $original): string
    {
        // A grey picture's profile would not fit the RGB copy.
        if ($original->profile === '' || $original->grey) {
            return $copy;
        }
        $at = $original->mime === 'image/jpeg' ? 2 : 33;

        return substr($copy, 0, $at) . $original->profile . substr($copy, $at);
    }
}
