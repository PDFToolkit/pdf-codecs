<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/**
 * Request-local sequential/progressive entropy decoding (ITU T.81 Annexes F/G).
 * Progressive algorithm reviewed against Mozilla PDF.js jpg.js, Apache-2.0.
 * Exact upstream revision and adaptation notes: resources/jpeg/provenance.json.
 * @internal
 */
final class JpegScan
{
    public const ZIGZAG = [0, 1, 8, 16, 9, 2, 3, 10, 17, 24, 32, 25, 18, 11, 4, 5,
        12, 19, 26, 33, 40, 48, 41, 34, 27, 20, 13, 6, 7, 14, 21, 28,
        35, 42, 49, 56, 57, 50, 43, 36, 29, 22, 15, 23, 30, 37, 44, 51,
        58, 59, 52, 45, 38, 31, 39, 46, 53, 60, 61, 54, 47, 55, 62, 63];
    private int $eobRun = 0;
    private readonly EntropyBits $bits;

    public function __construct(
        private readonly JpegInput $input,
        private readonly DecodeBudget $budget,
        private readonly MarkerBudget $markers,
        private readonly bool $progressive,
        private readonly int $start,
        private readonly int $end,
        private readonly int $previous,
        private readonly int $successive,
    ) {
        $this->bits = new EntropyBits($input, $budget);
    }

    /** @param non-empty-list<JpegComponent> $components */
    public function decode(array $components, int $mcusX, int $mcusY, int $restartInterval): void
    {
        $single = count($components) === 1;
        $total = $single ? $components[0]->blocksX * $components[0]->blocksY : $mcusX * $mcusY;
        foreach ($components as $component) {
            $component->predictor = 0;
        }
        $restart = 0;
        for ($mcu = 0; $mcu < $total; ++$mcu) {
            if ($restartInterval > 0 && $mcu > 0 && $mcu % $restartInterval === 0) {
                if ($this->eobRun !== 0) {
                    throw new MalformedImage('Progressive EOB run crosses a restart boundary.');
                }
                $this->bits->align();
                $this->markers->consume();
                if ($this->input->marker() !== 0xd0 + $restart) {
                    throw new MalformedImage('Missing or out-of-order JPEG restart marker.');
                }
                $restart = ($restart + 1) & 7;
                foreach ($components as $component) {
                    $component->predictor = 0;
                }
            }
            foreach ($components as $component) {
                if ($single) {
                    $this->block($component, $component->offset($mcu % $component->blocksX, intdiv($mcu, $component->blocksX)));
                } else {
                    for ($y = 0; $y < $component->vertical; ++$y) {
                        for ($x = 0; $x < $component->horizontal; ++$x) {
                            $this->block($component, $component->offset(
                                ($mcu % $mcusX) * $component->horizontal + $x,
                                intdiv($mcu, $mcusX) * $component->vertical + $y,
                            ));
                        }
                    }
                }
            }
        }
        if ($this->eobRun !== 0) {
            throw new MalformedImage('Progressive EOB run exceeds the scan.');
        }
        $this->bits->align();
    }

    private function block(JpegComponent $component, int $offset): void
    {
        $this->budget->work(64);
        if (!$this->progressive || ($this->start === 0 && $this->previous === 0)) {
            $category = $this->dc($component)->decode($this->bits);
            if ($category > 11) {
                throw new MalformedImage('Invalid DC category for eight-bit JPEG.');
            }
            $component->predictor += $this->bits->signed($category);
            $component->coefficients->set($offset, $component->predictor * (1 << $this->successive));
        } elseif ($this->start === 0) {
            $component->coefficients->set($offset, $component->coefficients->get($offset) | ($this->bits->bit() << $this->successive));
        }
        if (!$this->progressive) {
            $this->sequentialAc($component, $offset);
        } elseif ($this->start > 0 && $this->previous === 0) {
            $this->firstAc($component, $offset);
        } elseif ($this->start > 0) {
            $this->refineAc($component, $offset);
        }
    }

    private function sequentialAc(JpegComponent $component, int $offset): void
    {
        for ($k = 1; $k < 64;) {
            $symbol = $this->ac($component)->decode($this->bits);
            $size = $symbol & 15;
            $run = $symbol >> 4;
            if ($size === 0) {
                if ($run === 0) {
                    return;
                }
                if ($run !== 15 || $k + 16 > 64) {
                    throw new MalformedImage('Invalid sequential JPEG zero run.');
                }
                $k += 16;
                continue;
            }
            $k += $run;
            if ($size > 10 || $k >= 64) {
                throw new MalformedImage('JPEG AC coefficient exceeds its block or precision.');
            }
            $component->coefficients->set($offset + self::ZIGZAG[$k++], $this->bits->signed($size));
        }
    }

    private function firstAc(JpegComponent $component, int $offset): void
    {
        if ($this->eobRun > 0) {
            --$this->eobRun;
            return;
        }
        for ($k = $this->start; $k <= $this->end;) {
            $symbol = $this->ac($component)->decode($this->bits);
            $size = $symbol & 15;
            $run = $symbol >> 4;
            if ($size === 0) {
                if ($run < 15) {
                    $this->eobRun = (1 << $run) + $this->bits->receive($run) - 1;
                    return;
                }
                $k += 16;
                if ($k > $this->end + 1) {
                    throw new MalformedImage('Progressive JPEG zero run exceeds its spectral band.');
                }
                continue;
            }
            $k += $run;
            if ($size > 10 || $k > $this->end) {
                throw new MalformedImage('Progressive AC coefficient exceeds its band or precision.');
            }
            $component->coefficients->set($offset + self::ZIGZAG[$k++], $this->bits->signed($size) * (1 << $this->successive));
        }
    }

    private function refineAc(JpegComponent $component, int $offset): void
    {
        $k = $this->start;
        if ($this->eobRun === 0) {
            while ($k <= $this->end) {
                $symbol = $this->ac($component)->decode($this->bits);
                $size = $symbol & 15;
                $run = $symbol >> 4;
                $newValue = 0;
                if ($size === 0) {
                    if ($run < 15) {
                        $this->eobRun = (1 << $run) + $this->bits->receive($run);
                        break;
                    }
                    $run = 16;
                } else {
                    if ($size !== 1) {
                        throw new MalformedImage('Progressive AC refinement inserts only a single bit.');
                    }
                    $newValue = $this->bits->signed(1) * (1 << $this->successive);
                }
                while ($k <= $this->end) {
                    $index = $offset + self::ZIGZAG[$k];
                    if ($component->coefficients->get($index) !== 0) {
                        $this->refineCoefficient($component, $index);
                    } elseif ($run === 0) {
                        break;
                    } else {
                        --$run;
                    }
                    ++$k;
                    if ($newValue === 0 && $run === 0) {
                        break;
                    }
                }
                if ($run !== 0 || ($newValue !== 0 && $k > $this->end)) {
                    throw new MalformedImage('Progressive AC refinement exceeds its spectral band.');
                }
                if ($newValue !== 0) {
                    $component->coefficients->set($offset + self::ZIGZAG[$k++], $newValue);
                }
            }
        }
        if ($this->eobRun > 0) {
            for (; $k <= $this->end; ++$k) {
                $index = $offset + self::ZIGZAG[$k];
                if ($component->coefficients->get($index) !== 0) {
                    $this->refineCoefficient($component, $index);
                }
            }
            --$this->eobRun;
        }
    }

    private function refineCoefficient(JpegComponent $component, int $index): void
    {
        $value = $component->coefficients->get($index);
        $bit = 1 << $this->successive;
        if ($this->bits->bit() !== 0 && (abs($value) & $bit) === 0) {
            $component->coefficients->set($index, $value + ($value < 0 ? -$bit : $bit));
        }
    }

    private function dc(JpegComponent $component): HuffmanTable
    {
        return $component->dc ?? throw new MalformedImage('Missing JPEG DC Huffman table.');
    }

    private function ac(JpegComponent $component): HuffmanTable
    {
        return $component->ac ?? throw new MalformedImage('Missing JPEG AC Huffman table.');
    }
}
