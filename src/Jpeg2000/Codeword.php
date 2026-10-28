<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final class Codeword
{
    public string $bytes = '';
    public int $passes = 0;
    public function __construct(public readonly int $startPass, public readonly bool $raw)
    {
    }
}
