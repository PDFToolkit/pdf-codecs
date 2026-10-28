<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final class Codeblock
{
    public bool $included = false;
    public int $zeroPlanes = 0;
    public int $lblock = 3;
    public int $passes = 0;
    /** @var list<Codeword> */ public array $segments = [];
    public function __construct(public readonly Rect $bounds, public readonly int $column, public readonly int $row, public readonly CodingStyle $coding)
    {
    }
}
