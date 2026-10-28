<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

/** A shared bounded bit cursor; peeking preserves work accounting. */
final readonly class MmrBits
{
    public function __construct(private BitInput $input)
    {
    }

    public function read(int $count = 1): int
    {
        return $this->input->bits($count);
    }

    public function peek(int $count): ?int
    {
        if ($this->input->remaining() < $count) {
            return null;
        }
        $position = $this->input->position;
        $offset = $this->input->bitOffset();
        try {
            return $this->read($count);
        } finally {
            $this->input->restore($position, $offset);
        }
    }
}
