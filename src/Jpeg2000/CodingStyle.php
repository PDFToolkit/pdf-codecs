<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\UnsupportedFeature;

final readonly class CodingStyle
{
    /** @param list<array{int,int}> $precincts */
    public function __construct(public int $levels, public int $blockX, public int $blockY, public int $options, public bool $reversible, public array $precincts)
    {
    }
    public static function read(Input $input, int $flags): self
    {
        $levels = $input->u8();
        $x = $input->u8();
        $y = $input->u8();
        $options = $input->u8();
        $transform = $input->u8();
        if ($levels > 32 || $x > 8 || $y > 8 || $x + $y > 8) {
            throw new MalformedImage('Invalid JPEG 2000 coding style.');
        }
        if (($options & 0xc0) !== 0) {
            throw new UnsupportedFeature('Extended/HT code-block coding is not supported.');
        }
        if ($transform > 1) {
            throw new UnsupportedFeature('JPEG 2000 Part 2 wavelet kernels require an explicit extension decoder.');
        }
        $precincts = [];
        for ($r = 0;$r <= $levels;++$r) {
            $v = ($flags & 1) !== 0 ? $input->u8() : 255;
            $px = $v & 15;
            $py = $v >> 4;
            if ($r > 0 && ($px === 0 || $py === 0)) {
                throw new MalformedImage('A decomposed precinct cannot have a zero exponent.');
            }
            $precincts[] = [$px,$py];
        }
        return new self($levels, $x + 2, $y + 2, $options, $transform === 1, $precincts);
    }
    public function terminated(int $pass): bool
    {
        return ($this->options & 4) !== 0 || (($this->options & 1) !== 0 && ($pass === 9 || ($pass > 9 && $pass % 3 !== 1)));
    }
    public function raw(int $pass): bool
    {
        return ($this->options & 1) !== 0 && $pass >= 10 && $pass % 3 !== 0;
    }
}
