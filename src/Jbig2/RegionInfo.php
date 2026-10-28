<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\UnsupportedFeature;

final readonly class RegionInfo
{
    public int $width;
    public int $height;
    public int $x;
    public int $y;
    public int $operator;

    public function __construct(BitInput $input, ?int $actualRows = null)
    {
        $this->width = $input->unsigned(4);
        $height = $input->unsigned(4);
        if ($actualRows !== null && $actualRows > $height) {
            throw new MalformedImage('JBIG2 actual row count exceeds its declared generic region.');
        }
        $this->height = $actualRows ?? $height;
        $this->x = $input->unsigned(4);
        $this->y = $input->unsigned(4);
        $flags = $input->unsigned(1);
        if (($flags & 8) !== 0) {
            throw new UnsupportedFeature('JBIG2 colour regions cannot be returned as a PDF bilevel image.');
        }
        if (($flags & 0xf0) !== 0 || ($flags & 7) > 4) {
            throw new MalformedImage('Invalid JBIG2 region combination flags.');
        }
        $this->operator = $flags & 7;
    }
}
