<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final readonly class TileOutput
{
    /** @param list<Component> $definitions
     * @param array<int,array<int,int|float>> $samples */
    public function __construct(public array $definitions, public array $samples)
    {
    }
}
