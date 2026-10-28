<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final class TileComponent
{
    /** @var list<Resolution> */ public array $resolutions = [];
    public function __construct(public readonly Component $definition, public readonly Rect $bounds, public readonly CodingStyle $coding, public readonly Quantization $quantization, public readonly int $roi)
    {
    }
}
