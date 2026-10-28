<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

final class RawBits
{
    private int $position = 0;
    private int $left = 0;
    private int $buffer = 0;
    private bool $stuffed = false;
    public function __construct(private readonly string $bytes, private readonly DecodeBudget $budget)
    {
    }
    /** @phpstan-impure */
    public function bit(): int
    {
        $this->budget->work();
        if ($this->left === 0) {
            $actual = $this->position < strlen($this->bytes);
            $this->buffer = $actual ? ord($this->bytes[$this->position++]) : 255;
            $this->left = $this->stuffed ? 7 : 8;
            if ($actual && $this->stuffed && ($this->buffer & 128) !== 0) {
                throw new MalformedImage('Invalid raw codeword bit stuffing.');
            }
            $this->stuffed = $this->buffer === 255;
        }
        return ($this->buffer >> --$this->left) & 1;
    }
}
