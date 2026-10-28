<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final readonly class Box
{
    public function __construct(public string $type, public Input $contents)
    {
    }
}
