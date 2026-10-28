<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Packed JBIG2 pixels, zero white/one black; page export explicitly reverses PDF polarity. */
final class Bitmap
{
    private string $bytes;
    public readonly int $stride;

    public function __construct(public readonly int $width, public readonly int $height, private readonly DecodeBudget $budget, int $default = 0)
    {
        if ($width < 0 || $height < 0) {
            throw new MalformedImage('Negative JBIG2 bitmap dimensions.');
        }
        $budget->dimensions(max(1, $width), max(1, $height), 1);
        if ($default !== 0 && $default !== 1) {
            throw new MalformedImage('Invalid JBIG2 default pixel.');
        }
        $this->stride = intdiv($width + 7, 8);
        $budget->reserve($this->stride * $height);
        $this->bytes = str_repeat($default ? "\xff" : "\0", $this->stride * $height);
    }

    public function get(int $x, int $y): int
    {
        if ($x < 0 || $y < 0 || $x >= $this->width || $y >= $this->height) {
            return 0;
        }
        return (ord($this->bytes[$y * $this->stride + intdiv($x, 8)]) >> (7 - ($x & 7))) & 1;
    }

    public function set(int $x, int $y, int $value): void
    {
        if ($x < 0 || $y < 0 || $x >= $this->width || $y >= $this->height || ($value !== 0 && $value !== 1)) {
            throw new MalformedImage('JBIG2 pixel lies outside its bitmap.');
        }
        $position = $y * $this->stride + intdiv($x, 8);
        $mask = 1 << (7 - ($x & 7));
        $this->bytes[$position] = chr((ord($this->bytes[$position]) & ~$mask) | ($value ? $mask : 0));
    }

    public function compose(self $source, int $left, int $top, int $operator): void
    {
        if ($operator < 0 || $operator > 4) {
            throw new MalformedImage('Invalid JBIG2 combination operator.');
        }
        $this->budget->work($source->width * $source->height);
        for ($y = max(0, -$top); $y < min($source->height, $this->height - $top); ++$y) {
            for ($x = max(0, -$left); $x < min($source->width, $this->width - $left); ++$x) {
                $a = $this->get($left + $x, $top + $y);
                $b = $source->get($x, $y);
                $value = match ($operator) {
                    0 => $a | $b, 1 => $a & $b, 2 => $a ^ $b, 3 => 1 ^ $a ^ $b, 4 => $b
                };
                $this->set($left + $x, $top + $y, $value);
            }
        }
    }

    public function crop(int $left, int $top, int $width, int $height): self
    {
        if ($left < 0 || $top < 0 || $width > $this->width - $left || $height > $this->height - $top) {
            throw new MalformedImage('JBIG2 symbol crop exceeds its collective bitmap.');
        }
        $copy = new self($width, $height, $this->budget);
        $this->budget->work($width * $height);
        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $copy->set($x, $y, $this->get($left + $x, $top + $y));
            }
        }
        return $copy;
    }

    public function pdfSamples(): string
    {
        $this->budget->output(strlen($this->bytes));
        $this->budget->reserve(strlen($this->bytes));
        $output = ~$this->bytes;
        if (($this->width & 7) !== 0) {
            $mask = 0xff << (8 - ($this->width & 7));
            for ($y = 0; $y < $this->height; ++$y) {
                $position = ($y + 1) * $this->stride - 1;
                $output[$position] = chr(ord($output[$position]) & $mask);
            }
        }
        return $output;
    }
}
