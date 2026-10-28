<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** Encoded colour interpretation retained separately from exact component values. */
final readonly class ColorInformation
{
    /** @param list<int|float> $parameters */
    public function __construct(public string $space = 'Unknown', public ?int $enumeratedSpace = null, public ?string $iccProfile = null, public array $parameters = [])
    {
        if (!in_array($space, ['Unknown', 'Gray', 'RGB', 'CMYK', 'YCbCr', 'Lab', 'ICC'], true)) {
            throw new \InvalidArgumentException('Unknown decoded colour interpretation.');
        }
    }
}
