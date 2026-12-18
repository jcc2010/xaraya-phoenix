<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\Cli;

use InvalidArgumentException;
use Xaraya\Kernel\Cli\Command;
use Xaraya\Kernel\Cli\Input;
use Xaraya\Kernel\Cli\Output;
use Xaraya\Module\Blog\BlogRepository;
use Xaraya\Module\Blog\Media\ImageCopies;
use Xaraya\Module\Blog\Media\MediaStore;

/**
 * Makes the smaller copies of a blog's stored images ahead of their first view, and corrects the stored size of
 * photos that 3.0.2 and earlier measured lying on their side. Safe to run again.
 */
final class MediaCopiesCommand extends Command
{
    private const CHUNK = 200;

    public function __construct(
        private readonly BlogRepository $blogs,
        private readonly MediaStore $store,
        private readonly ImageCopies $copies,
    ) {}

    public function name(): string
    {
        return 'media:copies';
    }

    public function description(): string
    {
        return "Make the smaller copies of a blog's stored images now instead of on first view";
    }

    public function usage(): string
    {
        return 'media:copies <handle>';
    }

    public function run(Input $input, Output $output): int
    {
        $handle = $input->argument(0);
        if ($handle === null) {
            $output->error('Usage: xar ' . $this->usage());

            return 1;
        }
        $blog = $this->blogs->find($handle) ?? throw new InvalidArgumentException("Unknown blog '{$handle}'");
        if (!extension_loaded('gd')) {
            $output->error('Smaller copies need the gd extension; without it pages show the originals.');

            return 1;
        }
        $images = $ready = $originals = $corrected = $failed = 0;
        $after = '';
        while (($rows = $this->store->imagesAfter($blog->id, $after, self::CHUNK)) !== []) {
            foreach ($rows as $row) {
                $after = (string) $row['id'];
                $images++;
                $measured = $this->store->correctSize($row);
                $corrected += $measured === $row ? 0 : 1;
                foreach ($this->copies->widths($measured) as $width) {
                    $copy = $this->copies->copy($measured, $width);
                    match (true) {
                        $copy->path !== null => $ready++,
                        $copy->permanent => $originals++,
                        default => $failed++,
                    };
                }
            }
        }
        $output->line("{$handle}: {$images} image(s) checked, {$ready} smaller copies ready, {$originals} left as the original, {$corrected} size(s) corrected.");
        if ($failed > 0) {
            $output->error("{$failed} could not be made (see the log). Run this again once that is fixed.");
        }

        return $failed > 0 ? 1 : 0;
    }
}
