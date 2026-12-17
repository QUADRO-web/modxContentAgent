<?php

namespace ContentAgent\Media;

final class Image
{
    public function __construct(
        public readonly int $sourceId,
        public readonly string $path,
        public readonly string $url,
        public readonly int $width,
        public readonly int $height,
        public readonly int $size,
        public readonly string $extension,
    ) {
    }
}
