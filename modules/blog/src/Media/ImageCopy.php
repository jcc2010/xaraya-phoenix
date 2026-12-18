<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\Media;

/** The answer of ImageCopies::copy(): the copy's file, or why there is none. */
final class ImageCopy
{
    /**
     * @param ?string $path the copy, or null: show the original
     * @param bool $permanent without a copy: true when this file will never have one, false when a later try may
     */
    public function __construct(public readonly ?string $path, public readonly bool $permanent = true) {}
}
