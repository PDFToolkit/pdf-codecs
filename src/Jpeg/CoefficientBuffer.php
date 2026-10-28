<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Packed signed coefficients avoid one PHP array/hash entry per coefficient. @internal */
final class CoefficientBuffer
{
    private string $bytes;

    public function __construct(private readonly int $count, DecodeBudget $budget)
    {
        $budget->reserve($count * 4);
        $this->bytes = str_repeat("\0", $count * 4);
    }

    public function get(int $index): int
    {
        $position = $this->position($index);
        $value = ord($this->bytes[$position]) | ord($this->bytes[$position + 1]) << 8
            | ord($this->bytes[$position + 2]) << 16 | ord($this->bytes[$position + 3]) << 24;
        return $value >= 0x80000000 ? $value - 0x100000000 : $value;
    }

    public function set(int $index, int $value): void
    {
        $position = $this->position($index);
        if ($value < -0x80000000 || $value > 0x7fffffff) {
            throw new MalformedImage('JPEG coefficient exceeds its signed range.');
        }
        for ($i = 0; $i < 4; ++$i) {
            $this->bytes[$position + $i] = chr(($value >> ($i * 8)) & 255);
        }
    }

    private function position(int $index): int
    {
        if ($index < 0 || $index >= $this->count) {
            throw new MalformedImage('JPEG coefficient lies outside its block.');
        }
        return $index * 4;
    }
}
