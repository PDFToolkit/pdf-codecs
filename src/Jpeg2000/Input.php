<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\MalformedImage;

/** A bounded view; all lengths are checked before slicing or advancing. */
final class Input
{
    public int $position;
    public readonly int $end;
    public function __construct(public readonly string $bytes, int $start = 0, ?int $end = null)
    {
        $this->end = $end ?? strlen($bytes);
        if ($start < 0 || $start > $this->end || $this->end > strlen($bytes)) {
            throw new MalformedImage('Invalid JPEG 2000 input boundary.');
        }
        $this->position = $start;
    }
    public function remaining(): int
    {
        return $this->end - $this->position;
    }
    /** @phpstan-impure */
    public function u8(): int
    {
        $this->need(1);
        return ord($this->bytes[$this->position++]);
    }
    /** @phpstan-impure */
    public function u16(): int
    {
        return ($this->u8() << 8) | $this->u8();
    }
    /** @phpstan-impure */
    public function u32(): int
    {
        return ($this->u16() << 16) | $this->u16();
    }
    /** @phpstan-impure */
    public function take(int $length): string
    {
        $this->need($length);
        $value = substr($this->bytes, $this->position, $length);
        $this->position += $length;
        return $value;
    }
    /** @phpstan-impure */
    public function skip(int $length): void
    {
        $this->need($length);
        $this->position += $length;
    }
    /** @phpstan-impure */
    public function view(int $length): self
    {
        $this->need($length);
        $result = new self($this->bytes, $this->position, $this->position + $length);
        $this->position += $length;
        return $result;
    }
    public function done(): void
    {
        if ($this->remaining() !== 0) {
            throw new MalformedImage('Unexpected JPEG 2000 marker or box payload.');
        }
    }
    private function need(int $length): void
    {
        if ($length < 0 || $length > $this->remaining()) {
            throw new MalformedImage('Truncated JPEG 2000 data.');
        }
    }
}
