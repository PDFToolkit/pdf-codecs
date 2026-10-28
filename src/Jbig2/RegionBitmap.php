<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

final readonly class RegionBitmap
{
    public function __construct(public RegionInfo $info, public Bitmap $bitmap)
    {
    }
}
