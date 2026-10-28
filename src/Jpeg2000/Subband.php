<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final class Subband
{
    /** @var array<int,PrecinctBand> */ public array $precincts = [];
    public function __construct(public readonly Rect $bounds, public readonly string $kind, public readonly int $magnitudeBits, public readonly float $step, public readonly int $roi)
    {
    }
}
