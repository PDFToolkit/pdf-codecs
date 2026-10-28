<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

final class PacketBits
{
    private int $buffer = 0;
    private int $left = 0;
    private bool $stuffed = false;
    public function __construct(public readonly Input $input, private readonly DecodeBudget $budget)
    {
    }
    /** @phpstan-impure */
    public function bit(): int
    {
        $this->budget->work();
        if ($this->left === 0) {
            $this->buffer = $this->input->u8();
            $this->left = $this->stuffed ? 7 : 8;
            if ($this->stuffed && ($this->buffer & 128) !== 0) {
                throw new MalformedImage('Invalid packet-header bit stuffing.');
            }
            $this->stuffed = $this->buffer === 255;
        }
        return ($this->buffer >> --$this->left) & 1;
    }
    /** @phpstan-impure */
    public function read(int $count): int
    {
        if ($count < 0 || $count > 31) {
            throw new MalformedImage('Excessive packet-header integer.');
        }
        $value = 0;
        while ($count-- > 0) {
            $value = ($value << 1) | $this->bit();
        }
        return $value;
    }
    /** @phpstan-impure */
    public function align(): void
    {
        if ($this->left > 0 && ($this->buffer & ((1 << $this->left) - 1)) !== 0) {
            throw new MalformedImage('Nonzero packet-header padding.');
        }
        $this->left = 0;
        if ($this->stuffed) {
            if ($this->input->u8() !== 0) {
                throw new MalformedImage('Invalid final packet-header stuffing.');
            }
            $this->stuffed = false;
        }
    }
    /** @phpstan-impure */
    public function passes(): int
    {
        if ($this->bit() === 0) {
            return 1;
        }
        if ($this->bit() === 0) {
            return 2;
        }
        $v = $this->read(2);
        if ($v < 3) {
            return 3 + $v;
        }
        $v = $this->read(5);
        return $v < 31 ? 6 + $v : 37 + $this->read(7);
    }
}
