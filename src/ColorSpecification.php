<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** One original JPEG 2000 colr alternative, including its exact method payload. */
final readonly class ColorSpecification
{
    /** @param list<int|float> $parameters */
    public function __construct(public int $method, public int $precedence, public int $approximation, public string $methodData, public ?int $enumeratedSpace = null, public ?string $iccProfile = null, public array $parameters = [])
    {
        if ($method < 0 || $method > 255 || $precedence < -128 || $precedence > 127 || $approximation < 0 || $approximation > 4 || $methodData === '') {
            throw new \InvalidArgumentException('Invalid colour specification fields.');
        }
        if (!array_is_list($parameters)) {
            throw new \InvalidArgumentException('Colour parameters must be an ordered numeric list.');
        }
        foreach ($parameters as $parameter) {
            if ((!is_int($parameter) && !is_float($parameter)) || !is_finite((float) $parameter)) {
                throw new \InvalidArgumentException('Colour parameters must be finite numbers.');
            }
        }
        if ($method === 1) {
            if ($enumeratedSpace === null || $enumeratedSpace < 0 || $enumeratedSpace > 4294967295 || strlen($methodData) < 4 || ((unpack('N', $methodData) ?: [])[1] ?? null) !== $enumeratedSpace || $iccProfile !== null) {
                throw new \InvalidArgumentException('Enumerated colour metadata must match its exact payload.');
            }
        } elseif ($enumeratedSpace !== null || $parameters !== []) {
            throw new \InvalidArgumentException('Enumerated metadata requires colour method one.');
        }
        if ($method === 2 || $method === 3) {
            if ($iccProfile !== $methodData) {
                throw new \InvalidArgumentException('ICC metadata must retain the exact method payload.');
            }
        } elseif ($iccProfile !== null) {
            throw new \InvalidArgumentException('ICC metadata requires an ICC colour method.');
        }
    }
}
