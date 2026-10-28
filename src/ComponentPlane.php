<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** Row-padded, MSB-first samples; signed samples use precision-bit two's complement. */
final readonly class ComponentPlane
{
    public int $rowBytes;

    public function __construct(
        public int $width,
        public int $height,
        public int $precision,
        public bool $signed,
        public string $bytes,
        public int $separationX = 1,
        public int $separationY = 1,
        public int $originX = 0,
        public int $originY = 0,
        public AlphaType $alpha = AlphaType::None,
    ) {
        if ($width < 1 || $height < 1 || $precision < 1 || $precision > 38 || $separationX < 1 || $separationY < 1
            || $originX < 0 || $originY < 0 || $width > intdiv(PHP_INT_MAX - 7, $precision)) {
            throw new \InvalidArgumentException('Invalid decoded component geometry or precision.');
        }
        $this->rowBytes = intdiv($width * $precision + 7, 8);
        if ($height > intdiv(PHP_INT_MAX, $this->rowBytes) || strlen($bytes) !== $this->rowBytes * $height) {
            throw new \InvalidArgumentException('Decoded component bytes must exactly match their geometry.');
        }
    }

    public function sample(int $x, int $y): int
    {
        if ($x < 0 || $x >= $this->width || $y < 0 || $y >= $this->height) {
            throw new \OutOfBoundsException('Sample coordinates lie outside this component.');
        }
        $position = $y * $this->rowBytes * 8 + $x * $this->precision;
        $value = 0;
        for ($bit = 0; $bit < $this->precision; ++$bit, ++$position) {
            $value = ($value << 1) | ((ord($this->bytes[intdiv($position, 8)]) >> (7 - ($position & 7))) & 1);
        }
        return $this->signed && ($value & (1 << ($this->precision - 1))) !== 0 ? $value - (1 << $this->precision) : $value;
    }
}
