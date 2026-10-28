<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** T.801 Annex K: point transforms operate on native, unshifted samples. */
final readonly class Nonlinearity
{
    /** @param list<float> $parameters */
    public function __construct(public int $depth, public int $type, public array $parameters)
    {
    }
    public static function read(Input $s, DecodeBudget $budget): self
    {
        $depth = $s->u8();
        $type = $s->u8();
        if (($depth & 127) > 37 || $type > 2) {
            throw new MalformedImage('Invalid non-linearity parameters.');
        }
        $p = [];
        if ($type === 1) {
            for ($i = 0;$i < 5;++$i) {
                $p[] = $s->u8() + $s->u16() / 65535;
            }
            if ($p[0] <= 0 || $p[1] <= 0 || $p[3] <= 0) {
                throw new MalformedImage('Gamma exponent, slope and scale must be positive.');
            }
        } elseif ($type === 2) {
            $n = $s->u16() + 1;
            $min = $s->u32() / 4294967295;
            $max = $s->u32() / 4294967295;
            $bits = $s->u8();
            if ($n < 2 || $n > 8192 || $min >= $max || $bits < 1 || $bits > 32) {
                throw new MalformedImage('Invalid non-linearity lookup table.');
            }
            $budget->reserve(($n + 2) * 32);
            $p = [$min,$max];
            $mask = (1 << $bits) - 1;
            for ($i = 0;$i < $n;++$i) {
                $v = $bits <= 8 ? $s->u8() : ($bits <= 16 ? $s->u16() : $s->u32());
                if ($v > $mask) {
                    throw new MalformedImage('Non-linearity lookup sample exceeds its precision.');
                }
                $p[] = $v / $mask;
            }
        }
        return new self($depth, $type, $p);
    }
    public function apply(int|float $value, Component $source): float
    {
        if ($this->type === 0) {
            return (float)$value;
        }
        $bits = ($this->depth & 127) + 1;
        $signed = ($this->depth & 128) !== 0;
        if ($this->type === 1) {
            [$exponent,$slope,$threshold,$a,$b] = $this->parameters;
            $fy = (1 << $source->precision) - 1;
            $fz = (1 << $bits) - 1;
            if ($fy <= 0) {
                throw new MalformedImage('Gamma transformation has a zero normalization range.');
            }
            $normalized = $value / $fy;
            $absolute = abs($normalized);
            $z = $absolute <= $threshold ? $absolute / $slope : (($absolute + $b) / $a) ** (1 / $exponent);
            $result = ($normalized < 0 ? -$z : $z) * $fz;
        } else {
            $min = $this->parameters[0];
            $max = $this->parameters[1];
            $n = count($this->parameters) - 2;
            if ($n > (1 << $source->precision)) {
                throw new MalformedImage('Non-linearity lookup exceeds the input precision.');
            }
            $y = ($value + ($source->signed ? 1 << ($source->precision - 1) : 0)) / ((1 << $source->precision) - 1);
            $position = (max($min, min($max, $y)) - $min) * ($n - 1) / ($max - $min);
            $index = min($n - 2, (int)floor($position));
            $z = $this->parameters[$index + 2] + ($position - $index) * ($this->parameters[$index + 3] - $this->parameters[$index + 2]);
            $result = $z * ((1 << $bits) - 1) - ($signed ? 1 << ($bits - 1) : 0);
        }
        if (!is_finite($result)) {
            throw new MalformedImage('Non-finite non-linearity result.');
        }
        return $result;
    }
}
