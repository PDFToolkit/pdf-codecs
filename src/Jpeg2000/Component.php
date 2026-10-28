<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final readonly class Component
{
    public function __construct(public int $precision, public bool $signed, public int $dx, public int $dy, public Rect $bounds)
    {
    }
}
