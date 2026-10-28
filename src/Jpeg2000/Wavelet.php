<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;

/** T.800 F.3: lifting on the absolute grid; integer 5/3 and double 9/7. */
final readonly class Wavelet
{
    public function __construct(private DecodeBudget $budget)
    {
    }
    /** @return array<int,int|float> */
    public function decode(TileComponent $component): array
    {
        $previous = [];
        $previousBounds = null;
        foreach ($component->resolutions as $resolution) {
            $bounds = $resolution->bounds;
            $this->budget->reserve($bounds->width * $bounds->height * 32);
            $samples = array_fill(0, $bounds->width * $bounds->height, 0);
            if ($previousBounds !== null) {
                for ($y = $previousBounds->y0;$y < $previousBounds->y1;++$y) {
                    for ($x = $previousBounds->x0;$x < $previousBounds->x1;++$x) {
                        $samples[(2 * $y - $bounds->y0) * $bounds->width + 2 * $x - $bounds->x0] = $previous[($y - $previousBounds->y0) * $previousBounds->width + $x - $previousBounds->x0];
                    }
                }
            }
            foreach ($resolution->bands as $band) {
                $hx = $band->kind === 'HL' || $band->kind === 'HH' ? 1 : 0;
                $hy = $band->kind === 'LH' || $band->kind === 'HH' ? 1 : 0;
                foreach ($band->precincts as $group) {
                    foreach ($group->blocks as $block) {
                        if (!$block->included) {
                            continue;
                        }
                        $values = (new BitModel($block, $band, $this->budget))->decode();
                        $b = $block->bounds;
                        $index = 0;
                        for ($y = $b->y0;$y < $b->y1;++$y) {
                            for ($x = $b->x0;$x < $b->x1;++$x) {
                                $dx = $resolution->number === 0 ? $x : 2 * $x + $hx;
                                $dy = $resolution->number === 0 ? $y : 2 * $y + $hy;
                                $samples[($dy - $bounds->y0) * $bounds->width + $dx - $bounds->x0] = $values[$index++];
                            }
                        }
                    }
                }
            }
            if ($resolution->number > 0 && $bounds->width > 0 && $bounds->height > 0) {
                for ($y = 0;$y < $bounds->height;++$y) {
                    $this->budget->reserve($bounds->width * 32);
                    $line = array_slice($samples, $y * $bounds->width, $bounds->width);
                    $this->line($line, $bounds->x0, $component->coding->reversible);
                    foreach ($line as $x => $v) {
                        $samples[$y * $bounds->width + $x] = $v;
                    }
                }
                for ($x = 0;$x < $bounds->width;++$x) {
                    $this->budget->reserve($bounds->height * 32);
                    $line = [];
                    for ($y = 0;$y < $bounds->height;++$y) {
                        $line[] = $samples[$y * $bounds->width + $x];
                    }
                    $this->line($line, $bounds->y0, $component->coding->reversible);
                    foreach ($line as $y => $v) {
                        $samples[$y * $bounds->width + $x] = $v;
                    }
                }
            }
            $previous = $samples;
            $previousBounds = $bounds;
        }
        return $previous;
    }
    /** @param array<int,int|float> $line */
    private function line(array &$line, int $origin, bool $reversible): void
    {
        $n = count($line);
        $this->budget->work($n * 5);
        if ($n === 1) {
            if (($origin & 1) !== 0) {
                $line[0] /= 2;
            }
            return;
        }
        $low = $origin & 1;
        $high = 1 - $low;
        if ($reversible) {
            for ($i = $low;$i < $n;$i += 2) {
                $line[$i] -= ((int)$line[$i === 0 ? 1 : $i - 1] + (int)$line[$i + 1 === $n ? $n - 2 : $i + 1] + 2) >> 2;
            }
            for ($i = $high;$i < $n;$i += 2) {
                $line[$i] += ((int)$line[$i === 0 ? 1 : $i - 1] + (int)$line[$i + 1 === $n ? $n - 2 : $i + 1]) >> 1;
            }
            return;
        }
        for ($i = 0;$i < $n;++$i) {
            $line[$i] *= (($i + $origin) & 1) === 0 ? 1.230174104914001 : 1 / 1.230174104914001;
        }
        foreach ([[$low,0.443506852043971],[$high,0.882911075530934],[$low,-0.052980118572961],[$high,-1.586134342059924]] as [$start,$factor]) {
            for ($i = $start;$i < $n;$i += 2) {
                $line[$i] -= $factor * ($line[$i === 0 ? 1 : $i - 1] + $line[$i + 1 === $n ? $n - 2 : $i + 1]);
            }
        }
    }
}
