<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\MalformedImage;

final readonly class Quantization
{
    /** @param non-empty-list<array{int,int}> $steps */
    public function __construct(public int $guard, public int $style, public array $steps)
    {
    }
    public static function read(Input $input): self
    {
        $sq = $input->u8();
        $style = $sq & 31;
        if ($style > 2) {
            throw new MalformedImage('Reserved JPEG 2000 quantization style.');
        }
        $steps = [];
        while ($input->remaining() > 0) {
            if ($style === 0) {
                $v = $input->u8();
                if (($v & 7) !== 0) {
                    throw new MalformedImage('Reserved quantization bits are not zero.');
                }
                $steps[] = [$v >> 3,0];
            } else {
                $v = $input->u16();
                $steps[] = [$v >> 11,$v & 2047];
            }
        }
        if ($steps === [] || ($style === 1 && count($steps) !== 1)) {
            throw new MalformedImage('Invalid quantization step count.');
        }
        return new self($sq >> 5, $style, $steps);
    }
    /** @return array{int,float} magnitude bitplanes, step */
    public function band(int $index, int $resolution, int $precision, int $gain, CodingStyle $coding): array
    {
        if (($coding->reversible && $this->style !== 0) || (!$coding->reversible && $this->style === 0)) {
            throw new MalformedImage('Quantization and wavelet transforms disagree.');
        }
        if ($this->style !== 1 && count($this->steps) !== 1 + 3 * $coding->levels) {
            throw new MalformedImage('Quantization table does not match decomposition levels.');
        }
        [$epsilon,$mu] = $this->steps[$this->style === 1 ? 0 : $index];
        if ($this->style === 1 && $resolution > 0) {
            $epsilon -= ($resolution - 1);
        }
        return [$this->guard + $epsilon - 1,$coding->reversible ? 1.0 : (2.0 ** ($precision + $gain - $epsilon)) * (1 + $mu / 2048)];
    }
}
