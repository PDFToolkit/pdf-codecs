<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Arithmetic;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Mutable request-scoped MQ states: seven state bits and one MPS bit per context. */
final class ContextBuffer
{
    private string $bytes;

    public function __construct(public readonly int $size, private readonly DecodeBudget $budget)
    {
        if ($size < 1) {
            throw new \InvalidArgumentException('An MQ context buffer must be nonempty.');
        }
        $budget->reserve($size);
        $this->bytes = str_repeat("\0", $size);
    }

    public function get(int $index): int
    {
        $this->index($index);
        return ord($this->bytes[$index]);
    }

    public function set(int $index, int $state, int $mps): void
    {
        $this->index($index);
        if ($state < 0 || $state > 46 || ($mps !== 0 && $mps !== 1)) {
            throw new MalformedImage('Invalid MQ context state.');
        }
        $this->bytes[$index] = chr(($state << 1) | $mps);
    }

    public function reset(): void
    {
        $this->budget->work($this->size);
        $this->budget->reserve($this->size);
        $this->bytes = str_repeat("\0", $this->size);
    }

    private function index(int $index): void
    {
        if ($index < 0 || $index >= $this->size) {
            throw new MalformedImage('MQ context index exceeds its bounded buffer.');
        }
    }
}
