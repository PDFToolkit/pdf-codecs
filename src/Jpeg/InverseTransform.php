<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Separable inverse DCT from the mathematical definition in ITU T.81 A.3.3. @internal */
final class InverseTransform
{
    /** @var list<float> */
    private array $basis = [];
    /** @var array<int, float> */
    private array $temporary;

    public function __construct(private readonly DecodeBudget $budget)
    {
        $budget->reserve(16384);
        $budget->work(64);
        for ($x = 0; $x < 8; ++$x) {
            for ($u = 0; $u < 8; ++$u) {
                $this->basis[] = ($u === 0 ? M_SQRT1_2 : 1.0) * cos((2 * $x + 1) * $u * M_PI / 16) / 2;
            }
        }
        $this->temporary = array_fill(0, 64, 0.0);
    }

    public function samples(JpegComponent $component): string
    {
        $quantization = $component->quantization ?? throw new MalformedImage('Missing JPEG quantization table.');
        $this->budget->reserve($component->width * $component->height);
        $samples = str_repeat("\0", $component->width * $component->height);
        for ($by = 0; $by < $component->blocksY; ++$by) {
            for ($bx = 0; $bx < $component->blocksX; ++$bx) {
                $this->budget->work(1024);
                $offset = $component->offset($bx, $by);
                for ($v = 0; $v < 8; ++$v) {
                    for ($x = 0; $x < 8; ++$x) {
                        $sum = 0.0;
                        for ($u = 0; $u < 8; ++$u) {
                            $k = $v * 8 + $u;
                            $sum += $this->basis[$x * 8 + $u] * $component->coefficients->get($offset + $k) * $quantization[$k];
                        }
                        $this->temporary[$v * 8 + $x] = $sum;
                    }
                }
                for ($y = 0; $y < min(8, $component->height - $by * 8); ++$y) {
                    for ($x = 0; $x < min(8, $component->width - $bx * 8); ++$x) {
                        $sum = 0.0;
                        for ($v = 0; $v < 8; ++$v) {
                            $sum += $this->basis[$y * 8 + $v] * $this->temporary[$v * 8 + $x];
                        }
                        $samples[($by * 8 + $y) * $component->width + $bx * 8 + $x] = chr(max(0, min(255, (int) floor($sum + 128.5))));
                    }
                }
            }
        }
        return $samples;
    }
}
