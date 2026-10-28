<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

final class TagTree
{
    /** @var list<array<int,int>> */ private array $values = [];
    /** @var list<array<int,int>> */ private array $low = [];
    /** @var list<int> */ private array $widths = [];
    public function __construct(int $width, int $height, DecodeBudget $budget)
    {
        do {
            $count = $width * $height;
            $budget->reserve($count * 64);
            $this->widths[] = $width;
            $this->values[] = array_fill(0, $count, PHP_INT_MAX);
            $this->low[] = array_fill(0, $count, 0);
            $width = intdiv($width + 1, 2);
            $height = intdiv($height + 1, 2);
        } while ($count > 1);
    }
    public function below(int $x, int $y, int $threshold, PacketBits $bits): bool
    {
        $path = [];
        foreach ($this->widths as $width) {
            $path[] = $y * $width + $x;
            $x = intdiv($x, 2);
            $y = intdiv($y, 2);
        }
        $low = 0;
        for ($level = count($path) - 1;$level >= 0;--$level) {
            $index = $path[$level];
            $low = max($low, $this->low[$level][$index]);
            while ($low < $threshold && $low < $this->values[$level][$index]) {
                if ($bits->bit() === 1) {
                    $this->values[$level][$index] = $low;
                } else {
                    ++$low;
                }
            }
            $this->low[$level][$index] = $low;
        }
        return $this->values[0][$path[0]] < $threshold;
    }
    public function value(int $x, int $y, PacketBits $bits, int $maximum): int
    {
        for ($t = 1;$t <= $maximum + 1;++$t) {
            if ($this->below($x, $y, $t, $bits)) {
                return $t - 1;
            }
        }
        throw new MalformedImage('Excessive zero bit-plane count.');
    }
}
