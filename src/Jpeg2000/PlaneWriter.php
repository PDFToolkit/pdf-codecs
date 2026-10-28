<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\ComponentPlane;
use PDFToolkit\Codecs\DecodeBudget;

final readonly class PlaneWriter
{
    public function __construct(private DecodeBudget $budget)
    {
    }
    /** @param array<int,int|float> $samples */
    public function write(Component $component, array $samples, bool $centered = true): ComponentPlane
    {
        $b = $component->bounds;
        $rowBytes = intdiv($b->width * $component->precision + 7, 8);
        $length = $rowBytes * $b->height;
        $this->budget->output($length);
        $this->budget->reserve($length);
        $bytes = str_repeat("\0", $length);
        $offset = $component->signed || !$centered ? 0 : 1 << ($component->precision - 1);
        $minimum = $component->signed ? -(1 << ($component->precision - 1)) : 0;
        $maximum = $component->signed ? (1 << ($component->precision - 1)) - 1 : (1 << $component->precision) - 1;
        $mask = (1 << $component->precision) - 1;
        foreach ($samples as $i => $sample) {
            $this->budget->work($component->precision);
            $value = max($minimum, min($maximum, (int)floor($sample + $offset + 0.5))) & $mask;
            $bit = intdiv($i, $b->width) * $rowBytes * 8 + ($i % $b->width) * $component->precision;
            for ($k = $component->precision - 1;$k >= 0;--$k,++$bit) {
                if ((($value >> $k) & 1) !== 0) {
                    $index = intdiv($bit, 8);
                    $bytes[$index] = chr(ord($bytes[$index]) | (1 << (7 - ($bit & 7))));
                }
            }
        }
        return new ComponentPlane($b->width, $b->height, $component->precision, $component->signed, $bytes, $component->dx, $component->dy, $b->x0, $b->y0);
    }
}
