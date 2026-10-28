<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;

final class ExtensionHeader
{
    /** @var list<int> */ public array $depths = [];
    /** @var array<int,MarkerSeries> */ public array $arrays = [];
    /** @var array<int,MarkerSeries> */ public array $collections = [];
    /** @var list<int> */ public array $order = [];
    /** @var array<int,Nonlinearity> */ public array $nonlinear = [];
    public ?Nonlinearity $defaultNonlinear = null;
    public function read(int $marker, Input $s, DecodeBudget $budget, bool $tile): void
    {
        switch ($marker) {
            case 0xff78:if ($tile || $this->depths !== []) {
                throw new MalformedImage('CBD must appear once in the main header.');
            }
                $n = $s->u16();
                $count = $n & 32767;
                if ($count === 0 || $count > $budget->limits->maxComponents) {
                    throw new ResourceLimit('Reconstructed component count exceeds its budget.');
                }
                $uniform = ($n & 32768) !== 0;
                $depth = $uniform ? $s->u8() : 0;
                for ($i = 0;$i < $count;++$i) {
                    $v = $uniform ? $depth : $s->u8();
                    if (($v & 127) > 37) {
                        throw new MalformedImage('Invalid reconstructed component precision.');
                    }
                    $this->depths[] = $v;
                }
                break;
            case 0xff74:$z = $s->u16();
                $format = $s->u16();
                $key = $format & 1023;
                if (($format & 61440) !== 0 || ($format & 255) === 0 || (($format >> 8) & 3) === 3) {
                    throw new MalformedImage('Invalid transform array descriptor.');
                }
                if ($z === 0) {
                    $this->arrays[$key] = new MarkerSeries($s->u16(), $format);
                }
                $series = $this->arrays[$key] ?? throw new MalformedImage('Missing transform array start.');
                if ($series->format !== $format) {
                    throw new MalformedImage('Transform array format changed.');
                }
                $series->append($z, $s->take($s->remaining()), $budget);
                break;
            case 0xff75:$z = $s->u16();
                $index = $s->u8();
                if ($z === 0) {
                    $this->collections[$index] = new MarkerSeries($s->u16(), 0);
                }
                $series = $this->collections[$index] ?? throw new MalformedImage('Missing transform collection start.');
                $series->append($z, $s->take($s->remaining()), $budget);
                break;
            case 0xff77:$n = $s->u8();
                if ($n > 1) {
                    throw new UnsupportedFeature('Multiple JPX transform stages are outside the baseline profile.');
                }
                $this->order = [];
                for ($i = 0;$i < $n;++$i) {
                    $this->order[] = $s->u8();
                }
                break;
            case 0xff76:$c = $s->u16();
                if ($c !== 65535 && $c >= $budget->limits->maxComponents) {
                    throw new ResourceLimit('Non-linearity component index exceeds its budget.');
                }
                $n = Nonlinearity::read($s, $budget);
                if ($c === 65535) {
                    $this->defaultNonlinear = $n;
                } else {
                    $this->nonlinear[$c] = $n;
                }
                break;
        }
    }
    /** @return list<int|float> */
    public function array(int $index, int $type, int $count, DecodeBudget $budget): array
    {
        $series = $this->arrays[($type << 8) | $index] ?? throw new MalformedImage('Missing transform array.');
        $s = $series->input();
        $format = ($series->format >> 10) & 3;
        $size = [2,4,4,8][$format];
        if ($s->remaining() !== $size * $count) {
            throw new MalformedImage('Transform array dimensions disagree.');
        }
        $budget->reserve($count * 32);
        $values = [];
        for ($i = 0;$i < $count;++$i) {
            if ($format === 0) {
                $v = $s->u16();
                if ($v >= 32768) {
                    $v -= 65536;
                }
            } elseif ($format === 1) {
                $v = $s->u32();
                if ($v >= 2147483648) {
                    $v -= 4294967296;
                }
            } else {
                $unpacked = unpack($format === 2 ? 'Gvalue' : 'Evalue', $s->take($size));
                if ($unpacked === false) {
                    throw new MalformedImage('Invalid IEEE transform value.');
                }
                $v = $unpacked['value'];
            }
            if (!is_int($v) && !is_float($v)) {
                throw new MalformedImage('Invalid transform array element.');
            }
            if (!is_finite((float)$v)) {
                throw new MalformedImage('Non-finite transform coefficient.');
            }
            $values[] = $v;
        }
        return $values;
    }
}
