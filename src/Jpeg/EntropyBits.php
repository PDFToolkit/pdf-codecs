<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Entropy bytes stop strictly at markers; restart ordering belongs to the scan. @internal */
final class EntropyBits
{
    private int $value = 0;
    private int $remaining = 0;

    public function __construct(private readonly JpegInput $input, private readonly DecodeBudget $budget)
    {
    }

    public function bit(): int
    {
        $this->budget->work();
        if ($this->remaining === 0) {
            $this->value = $this->input->byte();
            if ($this->value === 255 && $this->input->byte() !== 0) {
                throw new MalformedImage('Premature marker in JPEG entropy data.');
            }
            $this->remaining = 8;
        }
        return ($this->value >> --$this->remaining) & 1;
    }

    public function receive(int $count): int
    {
        $value = 0;
        for ($i = 0; $i < $count; ++$i) {
            $value = ($value << 1) | $this->bit();
        }
        return $value;
    }

    public function signed(int $count): int
    {
        if ($count === 0) {
            return 0;
        }
        $value = $this->receive($count);
        return $value < (1 << ($count - 1)) ? $value - (1 << $count) + 1 : $value;
    }

    public function align(): void
    {
        if (($this->value & ((1 << $this->remaining) - 1)) !== (1 << $this->remaining) - 1) {
            throw new MalformedImage('JPEG entropy padding bits must be one.');
        }
        $this->remaining = 0;
    }
}
