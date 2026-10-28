<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\Arithmetic\ContextBuffer;
use PDFToolkit\Codecs\Arithmetic\MqDecoder;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/**
 * T.800 Annex D. Scan organization adapted from Mozilla PDF.js (Apache-2.0),
 * revision ce87167432819f85df49b6b16c7a78556e9a4ee0, src/core/jpx.js.
 * Explicit 64-bit coefficients, ROI, raw bypass and causal contexts replace
 * the original Uint32 magnitudes and unsupported-style recovery.
 */
final class BitModel
{
    private string $significant;
    private string $negative;
    private string $flags;
    /** @var array<int,int> */ private array $magnitudes;
    /** @var array<int,int> */ private array $lastPlanes;
    /** @var array<int,int> */ private array $shifts;
    private ContextBuffer $contexts;
    private MqDecoder|RawBits $decoder;
    private bool $raw = false;
    private int $plane;
    private readonly int $width;
    private readonly int $height;
    public function __construct(private readonly Codeblock $block, private readonly Subband $band, private readonly DecodeBudget $budget)
    {
        $this->width = $block->bounds->width;
        $this->height = $block->bounds->height;
        $n = $this->width * $this->height;
        $budget->reserve($n * 104);
        $this->significant = str_repeat("\0", $n);
        $this->negative = $this->significant;
        $this->flags = $this->significant;
        $this->magnitudes = array_fill(0, $n, 0);
        $this->lastPlanes = array_fill(0, $n, 0);
        $this->shifts = array_fill(0, $n, 0);
        $this->contexts = new ContextBuffer(19, $budget);
        $this->reset();
    }
    /** @return list<int|float> */
    public function decode(): array
    {
        foreach ($this->block->segments as $segment) {
            $this->raw = $segment->raw;
            $bytes = $segment->bytes === '' ? "\xff" : $segment->bytes;
            $this->decoder = $this->raw ? new RawBits($segment->bytes, $this->budget) : new MqDecoder($bytes, 0, strlen($bytes), $this->budget);
            for ($pass = $segment->startPass;$pass < $segment->startPass + $segment->passes;++$pass) {
                $this->plane = $this->band->magnitudeBits + $this->band->roi - $this->block->zeroPlanes - 1 - intdiv($pass + 2, 3);
                if ($this->plane < 0) {
                    throw new MalformedImage('Code-block coding passes exceed available bitplanes.');
                }
                match($pass % 3) {
                    0 => $this->cleanup(),1 => $this->significance(),2 => $this->refinement(),default => throw new MalformedImage('Invalid coding pass.')
                }
                ;
                if ($pass % 3 === 0 && ($this->block->coding->options & 32) !== 0) {
                    $symbol = 0;
                    for ($i = 0;$i < 4;++$i) {
                        $symbol = ($symbol << 1) | $this->read(17);
                    }
                    if ($symbol !== 10) {
                        throw new MalformedImage('Invalid JPEG 2000 segmentation symbol.');
                    }
                }
                if (($this->block->coding->options & 2) !== 0) {
                    $this->reset();
                }
            }
        }
        $result = [];
        foreach ($this->magnitudes as $i => $value) {
            $this->budget->work();
            if ($value !== 0) {
                $p = $this->lastPlanes[$i];
                $offset = $p > 0 ? 2.0 ** ($p - 1) : ($this->block->coding->reversible ? 0.0 : 0.5);
                $number = ($value + $offset) * $this->band->step;
                if ($this->block->coding->reversible) {
                    $number = (int)$number;
                }
                $result[] = $this->negative[$i] !== "\0" ? -$number : $number;
            } else {
                $result[] = 0;
            }
        }
        return $result;
    }
    private function reset(): void
    {
        $this->contexts->reset();
        $this->contexts->set(0, 4, 0);
        $this->contexts->set(17, 46, 0);
        $this->contexts->set(18, 3, 0);
    }
    private function read(int $context): int
    {
        return $this->decoder instanceof RawBits ? $this->decoder->bit() : $this->decoder->readBit($this->contexts, $context);
    }
    private function sig(int $x, int $y): int
    {
        return $x < 0 || $y < 0 || $x >= $this->width || $y >= $this->height ? 0 : ord($this->significant[$y * $this->width + $x]);
    }
    /** @return array{int,int,int} */
    private function neighbours(int $x, int $y): array
    {
        $below = ($this->block->coding->options & 8) === 0 || ($y & 3) !== 3;
        $h = $this->sig($x - 1, $y) + $this->sig($x + 1, $y);
        $v = $this->sig($x, $y - 1) + ($below ? $this->sig($x, $y + 1) : 0);
        $d = $this->sig($x - 1, $y - 1) + $this->sig($x + 1, $y - 1) + ($below ? $this->sig($x - 1, $y + 1) + $this->sig($x + 1, $y + 1) : 0);
        return [$h,$v,$d];
    }
    private function context(int $x, int $y): int
    {
        [$h,$v,$d] = $this->neighbours($x, $y);
        if ($this->band->kind === 'HH') {
            return $d >= 3 ? 8 : ($d === 2 ? ($h + $v > 0 ? 7 : 6) : ($d === 1 ? ($h + $v >= 2 ? 5 : ($h + $v === 1 ? 4 : 3)) : min(2, $h + $v)));
        }
        if ($this->band->kind === 'HL') {
            [$h,$v] = [$v,$h];
        }
        return $h === 2 ? 8 : ($h === 1 ? ($v > 0 ? 7 : ($d > 0 ? 6 : 5)) : ($v === 2 ? 4 : ($v === 1 ? 3 : min(2, $d))));
    }
    private function signContribution(int $x, int $y): int
    {
        return $this->sig($x, $y) === 0 ? 0 : ($this->negative[$y * $this->width + $x] !== "\0" ? -1 : 1);
    }
    private function become(int $x, int $y, int $i): void
    {
        if ($this->raw) {
            $negative = $this->read(0);
        } else {
            $h = max(-1, min(1, $this->signContribution($x - 1, $y) + $this->signContribution($x + 1, $y)));
            $below = ($this->block->coding->options & 8) === 0 || ($y & 3) !== 3;
            $v = max(-1, min(1, $this->signContribution($x, $y - 1) + ($below ? $this->signContribution($x, $y + 1) : 0)));
            $c = 3 * $h + $v;
            $negative = $this->read(9 + abs($c)) ^ ($c < 0 ? 1 : 0);
        }
        $this->significant[$i] = "\1";
        $this->negative[$i] = chr($negative);
        $this->flags[$i] = chr(ord($this->flags[$i]) | 2);
        $this->shifts[$i] = $this->plane >= $this->band->roi ? $this->band->roi : 0;
        $this->coefficient($i, 1);
    }
    private function coefficient(int $i, int $bit): void
    {
        $position = $this->plane - $this->shifts[$i];
        if ($position > 37) {
            throw new MalformedImage('Coefficient exceeds the JPEG 2000 magnitude range.');
        }
        if ($position >= 0) {
            if ($bit !== 0) {
                $this->magnitudes[$i] |= 1 << $position;
            }
            $this->lastPlanes[$i] = $position;
        }
    }
    private function significance(): void
    {
        for ($stripe = 0;$stripe < $this->height;$stripe += 4) {
            for ($x = 0;$x < $this->width;++$x) {
                for ($y = $stripe;$y < min($stripe + 4, $this->height);++$y) {
                    $this->budget->work();
                    $i = $y * $this->width + $x;
                    $this->flags[$i] = chr(ord($this->flags[$i]) & ~1);
                    if ($this->significant[$i] !== "\0" || array_sum($this->neighbours($x, $y)) === 0) {
                        continue;
                    }
                    if ($this->read($this->context($x, $y)) === 1) {
                        $this->become($x, $y, $i);
                    }
                    $this->flags[$i] = chr(ord($this->flags[$i]) | 1);
                }
            }
        }
    }
    private function refinement(): void
    {
        for ($stripe = 0;$stripe < $this->height;$stripe += 4) {
            for ($x = 0;$x < $this->width;++$x) {
                for ($y = $stripe;$y < min($stripe + 4, $this->height);++$y) {
                    $this->budget->work();
                    $i = $y * $this->width + $x;
                    $f = ord($this->flags[$i]);
                    if ($this->significant[$i] === "\0" || ($f & 1) !== 0) {
                        continue;
                    }
                    $context = ($f & 2) !== 0 ? (array_sum($this->neighbours($x, $y)) === 0 ? 14 : 15) : 16;
                    $this->coefficient($i, $this->read($context));
                    $this->flags[$i] = chr(($f & ~2) | 1);
                }
            }
        }
    }
    private function cleanup(): void
    {
        for ($stripe = 0;$stripe < $this->height;$stripe += 4) {
            for ($x = 0;$x < $this->width;++$x) {
                $end = min($stripe + 4, $this->height);
                $run = $end - $stripe === 4;
                for ($y = $stripe;$run && $y < $end;++$y) {
                    $i = $y * $this->width + $x;
                    $run = $this->significant[$i] === "\0" && (ord($this->flags[$i]) & 1) === 0 && array_sum($this->neighbours($x, $y)) === 0;
                }
                $y = $stripe;
                if ($run) {
                    if ($this->read(18) === 0) {
                        continue;
                    }
                    $y += ($this->read(17) << 1) | $this->read(17);
                    $this->become($x, $y, $y * $this->width + $x);
                    ++$y;
                }
                for (;$y < $end;++$y) {
                    $this->budget->work();
                    $i = $y * $this->width + $x;
                    if ($this->significant[$i] !== "\0" || (ord($this->flags[$i]) & 1) !== 0) {
                        continue;
                    }
                    if ($this->read($this->context($x, $y)) === 1) {
                        $this->become($x, $y, $i);
                    }
                }
            }
        }
    }
}
