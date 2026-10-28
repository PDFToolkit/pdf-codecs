<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final class Resolution
{
    /** @var list<Subband> */ public array $bands = [];
    public function __construct(public readonly Rect $bounds, public readonly int $number, public readonly int $precinctX, public readonly int $precinctY, public readonly int $columns, public readonly int $rows, public readonly int $firstX, public readonly int $firstY)
    {
    }
}
