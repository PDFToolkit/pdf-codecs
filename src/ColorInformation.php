<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** Encoded colour interpretation retained separately from exact component values. */
final readonly class ColorInformation
{
    /** @param list<int|float> $parameters
     * @param list<ColorSpecification> $specifications
     */
    public function __construct(public string $space = 'Unknown', public ?int $enumeratedSpace = null, public ?string $iccProfile = null, public array $parameters = [], public array $specifications = [], public ?int $selectedSpecification = null)
    {
        if (!in_array($space, ['Unknown', 'Gray', 'RGB', 'CMYK', 'YCbCr', 'Lab', 'ICC'], true)) {
            throw new \InvalidArgumentException('Unknown decoded colour interpretation.');
        }
        if ($enumeratedSpace !== null && ($enumeratedSpace < 0 || $enumeratedSpace > 4294967295)) {
            throw new \InvalidArgumentException('Invalid enumerated colour space.');
        }
        if (!array_is_list($parameters) || !array_is_list($specifications)) {
            throw new \InvalidArgumentException('Colour parameters and alternatives must be ordered lists.');
        }
        foreach ($parameters as $parameter) {
            if ((!is_int($parameter) && !is_float($parameter)) || !is_finite((float) $parameter)) {
                throw new \InvalidArgumentException('Colour parameters must be finite numbers.');
            }
        }
        foreach ($specifications as $specification) {
            if (!$specification instanceof ColorSpecification) {
                throw new \InvalidArgumentException('Colour alternatives must be explicit specifications.');
            }
        }
        if ($selectedSpecification !== null) {
            $selected = $specifications[$selectedSpecification] ?? throw new \InvalidArgumentException('Selected colour specification is out of range.');
            if ($selected->enumeratedSpace !== $enumeratedSpace || $selected->iccProfile !== $iccProfile || $selected->parameters !== $parameters) {
                throw new \InvalidArgumentException('Selected colour metadata disagrees with its retained alternative.');
            }
        }
    }
}
