<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** One decoding operation owns all accounting, including global segments and intermediate buffers. */
final class DecodeBudget
{
    private int $operations = 0;
    private int $allocated = 0;
    private int $produced = 0;

    public function __construct(public readonly DecodeLimits $limits = new DecodeLimits())
    {
    }

    public function input(DecodeRequest $request): void
    {
        if (strlen($request->bytes) > $this->limits->maxInputBytes - strlen($request->globals ?? '')) {
            throw new ResourceLimit('Encoded input exceeds its byte budget.');
        }
    }

    public function work(int $count = 1): void
    {
        if ($count < 0 || $count > $this->limits->maxWork - $this->operations) {
            throw new ResourceLimit('Decoder work budget exhausted.');
        }
        $this->operations += $count;
    }

    /** Cumulative allocations, including copied buffers; this is not a PHP process memory limit. */
    public function reserve(int $bytes): void
    {
        if ($bytes < 0 || $bytes > $this->limits->maxMemoryBytes - $this->allocated) {
            throw new ResourceLimit('Decoder cumulative allocation budget exhausted.');
        }
        $this->allocated += $bytes;
    }

    public function output(int $bytes): void
    {
        if ($bytes < 0 || $bytes > $this->limits->maxOutputBytes - $this->produced) {
            throw new ResourceLimit('Decoded samples exceed their byte budget.');
        }
        $this->produced += $bytes;
    }

    public function dimensions(int $width, int $height, int $components): void
    {
        if ($width < 1 || $height < 1 || $width > $this->limits->maxDimension || $height > $this->limits->maxDimension
            || $width > intdiv($this->limits->maxPixels, $height) || $components < 1 || $components > $this->limits->maxComponents) {
            throw new ResourceLimit('Image dimensions or component count exceed their budget.');
        }
    }
}
