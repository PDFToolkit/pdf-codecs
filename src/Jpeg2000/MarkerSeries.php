<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

final class MarkerSeries
{
    public int $next = 0;
    public string $bytes = '';
    public function __construct(public readonly int $last, public readonly int $format)
    {
    }
    public function append(int $index, string $bytes, DecodeBudget $budget): void
    {
        if ($index !== $this->next || $index > $this->last) {
            throw new MalformedImage('Incomplete or unordered extension marker series.');
        }
        $budget->reserve(strlen($this->bytes) + strlen($bytes));
        $this->bytes .= $bytes;
        ++$this->next;
    }
    public function input(): Input
    {
        if ($this->next !== $this->last + 1) {
            throw new MalformedImage('Unfinished extension marker series.');
        }
        return new Input($this->bytes);
    }
}
