<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** T.88 6.2/6.3, context layouts adapted from PDF.js ce871674, Apache-2.0.
 */
final readonly class GenericBitmapDecoder
{
    private const TEMPLATES = [
        [[-1, -2], [0, -2], [1, -2], [-2, -1], [-1, -1], [0, -1], [1, -1], [2, -1], [-4, 0], [-3, 0], [-2, 0], [-1, 0]],
        [[-1, -2], [0, -2], [1, -2], [2, -2], [-2, -1], [-1, -1], [0, -1], [1, -1], [2, -1], [-3, 0], [-2, 0], [-1, 0]],
        [[-1, -2], [0, -2], [1, -2], [-2, -1], [-1, -1], [0, -1], [1, -1], [-2, 0], [-1, 0]],
        [[-3, -1], [-2, -1], [-1, -1], [0, -1], [1, -1], [-4, 0], [-3, 0], [-2, 0], [-1, 0]],
    ];
    private const PREDICTION = [0x9b25, 0x0795, 0x00e5, 0x0195];
    private const REFINEMENT = [
        [[[0, -1], [1, -1], [-1, 0]], [[0, -1], [1, -1], [-1, 0], [0, 0], [1, 0], [-1, 1], [0, 1], [1, 1]]],
        [[[-1, -1], [0, -1], [1, -1], [-1, 0]], [[0, -1], [-1, 0], [0, 0], [1, 0], [0, 1], [1, 1]]],
    ];

    public function __construct(private DecodeBudget $budget)
    {
    }

    /**
     * @param list<array{int,int}> $adaptive
     */
    public function decode(int $width, int $height, int $template, bool $prediction, array $adaptive, ArithmeticContext $context, ?Bitmap $skip = null, bool $extended = false, bool $implicitAdaptive = false): Bitmap
    {
        if (!isset(self::TEMPLATES[$template]) || count($adaptive) !== ($template === 0 ? ($extended ? 12 : 4) : 1) || $extended && $template !== 0) {
            throw new MalformedImage('Invalid JBIG2 generic template.');
        }
        foreach ($adaptive as [$x, $y]) {
            $this->causal($x, $y, $implicitAdaptive);
        }
        // Context bit identity must not change when adaptive coordinates move.
        $nominal = $extended ? [[-2, 0], [0, -2], [-2, -1], [-1, -2], [1, -2], [2, -1], [-3, 0], [-4, 0], [2, -2], [3, -1], [-2, -2], [-3, -1]] : ($template === 0 ? [[3, -1], [-3, -1], [2, -2], [-2, -2]] : [[$template === 1 ? 3 : 2, -1]]);
        $ordered = [];
        foreach ($extended ? [[-1, -1], [0, -1], [1, -1], [-1, 0]] : self::TEMPLATES[$template] as $point) {
            $ordered[] = [$point, $point];
        }
        foreach ($nominal as $index => $point) {
            $ordered[] = [$point, $adaptive[$index]];
        }
        usort($ordered, static fn (array $a, array $b): int => $a[0][1] <=> $b[0][1] ?: $a[0][0] <=> $b[0][0]);
        $points = array_column($ordered, 1);
        $bitmap = new Bitmap($width, $height, $this->budget);
        $this->budget->work($width * $height);
        $typical = 0;
        for ($y = 0; $y < $height; ++$y) {
            if ($prediction) {
                $typical ^= $context->bit('GB', self::PREDICTION[$template]);
            }
            for ($x = 0; $x < $width; ++$x) {
                if ($typical !== 0) {
                    $bitmap->set($x, $y, $bitmap->get($x, $y - 1));
                } elseif ($skip === null || $skip->get($x, $y) === 0) {
                    $label = 0;
                    foreach ($points as [$dx, $dy]) {
                        $label = ($label << 1) | $bitmap->get($x + $dx, $y + $dy);
                    }
                    $bitmap->set($x, $y, $context->bit('GB', $label));
                }
            }
        }
        return $bitmap;
    }

    /**
     * @param list<array{int,int}> $adaptive
     */
    public function refine(int $width, int $height, int $template, Bitmap $reference, int $offsetX, int $offsetY, bool $prediction, array $adaptive, ArithmeticContext $context): Bitmap
    {
        if (!isset(self::REFINEMENT[$template]) || count($adaptive) !== ($template === 0 ? 2 : 0)) {
            throw new MalformedImage('Invalid JBIG2 refinement template.');
        }
        [$coding, $references] = self::REFINEMENT[$template];
        if ($template === 0) {
            $this->causal(...$adaptive[0]);
            $coding[] = $adaptive[0];
            $references[] = $adaptive[1];
        }
        $bitmap = new Bitmap($width, $height, $this->budget);
        $this->budget->work($width * $height);
        $typical = 0;
        for ($y = 0; $y < $height; ++$y) {
            if ($prediction) {
                $typical ^= $context->bit('GR', $template === 0 ? 0x20 : 0x08, 8192);
            }
            for ($x = 0; $x < $width; ++$x) {
                // 6.3.5.6: typical pixels require all nine reference neighbours to agree.
                $predicted = $reference->get($x - $offsetX, $y - $offsetY);
                $agrees = $typical !== 0;
                for ($dy = -1; $dy <= 1 && $agrees; ++$dy) {
                    for ($dx = -1; $dx <= 1; ++$dx) {
                        if ($reference->get($x - $offsetX + $dx, $y - $offsetY + $dy) !== $predicted) {
                            $agrees = false;
                            break;
                        }
                    }
                }
                if ($agrees) {
                    $bitmap->set($x, $y, $predicted);
                    continue;
                }
                $label = 0;
                foreach ($coding as [$dx, $dy]) {
                    $label = ($label << 1) | $bitmap->get($x + $dx, $y + $dy);
                }
                foreach ($references as [$dx, $dy]) {
                    $label = ($label << 1) | $reference->get($x + $dx - $offsetX, $y + $dy - $offsetY);
                }
                $bitmap->set($x, $y, $context->bit('GR', $label, 8192));
            }
        }
        return $bitmap;
    }

    private function causal(int $x, int $y, bool $implicit = false): void
    {
        if ($x < ($implicit ? -255 : -128) || $x > 127 || $y < -128 || $y > 0 || $y === 0 && $x >= 0) {
            throw new MalformedImage('A JBIG2 adaptive coding pixel must precede the current pixel.');
        }
    }
}
