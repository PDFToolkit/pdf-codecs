<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Bounded byte/bit view over an immutable segment; no implicit zero padding. */
final class BitInput
{
    private int $bit = 0;
    private readonly int $start;

    public function __construct(public readonly string $bytes, public int $position, public readonly int $end, public readonly DecodeBudget $budget)
    {
        $this->start = $position;
        if ($position < 0 || $end < $position || $end > strlen($bytes)) {
            throw new MalformedImage('Invalid JBIG2 segment byte range.');
        }
    }

    public function bit(): int
    {
        $this->budget->work();
        if ($this->position >= $this->end) {
            throw new MalformedImage('Truncated JBIG2 bit data.');
        }
        $value = (ord($this->bytes[$this->position]) >> (7 - $this->bit)) & 1;
        if (++$this->bit === 8) {
            $this->bit = 0;
            ++$this->position;
        }
        return $value;
    }

    public function bits(int $count): int
    {
        if ($count < 0 || $count > 32) {
            throw new MalformedImage('Invalid JBIG2 bit-field size.');
        }
        $value = 0;
        for ($index = 0; $index < $count; ++$index) {
            $value = ($value << 1) | $this->bit();
        }
        return $value;
    }

    public function align(): void
    {
        if ($this->bit !== 0) {
            ++$this->position;
            $this->bit = 0;
        }
    }

    public function unsigned(int $bytes): int
    {
        if ($this->bit !== 0 || $bytes < 1 || $bytes > 4 || $bytes > $this->end - $this->position) {
            throw new MalformedImage('Truncated or unaligned JBIG2 integer.');
        }
        $this->budget->work($bytes);
        $value = 0;
        for ($index = 0; $index < $bytes; ++$index) {
            $value = ($value << 8) | ord($this->bytes[$this->position++]);
        }
        return $value;
    }

    public function signed(int $bytes): int
    {
        $value = $this->unsigned($bytes);
        return ($value & (1 << ($bytes * 8 - 1))) !== 0 ? $value - (1 << ($bytes * 8)) : $value;
    }

    public function bounded(int $length): self
    {
        $this->align();
        if ($length < 0 || $length > $this->end - $this->position) {
            throw new MalformedImage('A JBIG2 substream exceeds its enclosing segment.');
        }
        $view = new self($this->bytes, $this->position, $this->position + $length, $this->budget);
        $this->position += $length;
        return $view;
    }

    public function bitOffset(): int
    {
        return $this->bit;
    }

    public function restore(int $position, int $bit): void
    {
        if ($position < $this->start || $position > $this->end || $bit < 0 || $bit > 7 || $position === $this->end && $bit !== 0) {
            throw new MalformedImage('Invalid JBIG2 bit cursor position.');
        }
        $this->position = $position;
        $this->bit = $bit;
    }

    public function remaining(): int
    {
        return ($this->end - $this->position) * 8 - $this->bit;
    }
}
