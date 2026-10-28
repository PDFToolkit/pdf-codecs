<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** Explicit per-request ceilings, checked before allocation or iteration. */
final readonly class DecodeLimits
{
    public function __construct(
        public int $maxInputBytes = 67108864,
        public int $maxOutputBytes = 67108864,
        public int $maxPixels = 16777216,
        public int $maxDimension = 65536,
        public int $maxComponents = 16,
        public int $maxWork = 100000000,
        public int $maxMemoryBytes = 268435456,
        public int $maxDepth = 64,
        public int $maxSegments = 100000,
        public int $maxMetadataBytes = 4194304,
        public int $maxTiles = 4096,
    ) {
        foreach (get_object_vars($this) as $value) {
            if ($value < 1) {
                throw new \InvalidArgumentException('Decoder limits must be positive integers.');
            }
        }
    }
}
