<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final readonly class Rect
{
    public int $width;
    public int $height;
    public function __construct(public int $x0, public int $y0, public int $x1, public int $y1)
    {
        $this->width = max(0, $x1 - $x0);
        $this->height = max(0, $y1 - $y0);
    }
    public function reduce(int $scale): self
    {
        return new self(self::ceil($this->x0, $scale), self::ceil($this->y0, $scale), self::ceil($this->x1, $scale), self::ceil($this->y1, $scale));
    }
    public static function ceil(int $value, int $divisor): int
    {
        return $value >= 0 ? intdiv($value + $divisor - 1, $divisor) : -intdiv(-$value, $divisor);
    }
}
