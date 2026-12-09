<?php

namespace App\Support;

use RuntimeException;

/** An image that CleanImage will not take (R8-17). The reason is one of the constants, never a file name or content. */
final class ImageRefused extends RuntimeException
{
    public const NOT_IMAGE = 'not-image';

    public const FILE_TOO_LARGE = 'file-too-large';

    public const IMAGE_TOO_LARGE = 'image-too-large';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
