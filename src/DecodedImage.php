<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** Component planes preserve precision, sampling geometry, colour metadata and alpha association. */
final readonly class DecodedImage
{
    /** @param non-empty-list<ComponentPlane> $components */
    public function __construct(public int $width, public int $height, public array $components, public ColorInformation $color = new ColorInformation(), public int $originX = 0, public int $originY = 0)
    {
        if ($width < 1 || $height < 1 || $originX < 0 || $originY < 0 || !array_is_list($components) || $components === []) {
            throw new \InvalidArgumentException('A decoded image requires a geometry and ordered components.');
        }
        foreach ($components as $component) {
            if (!$component instanceof ComponentPlane) {
                throw new \InvalidArgumentException('Decoded components must be explicit component planes.');
            }
        }
    }
}
