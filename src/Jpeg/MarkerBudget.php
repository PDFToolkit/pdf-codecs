<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\ResourceLimit;

/** Includes restart markers as well as outer segments. @internal */
final class MarkerBudget
{
    private int $count = 0;

    public function __construct(private readonly DecodeBudget $budget)
    {
    }

    public function consume(): void
    {
        if (++$this->count > $this->budget->limits->maxSegments) {
            throw new ResourceLimit('JPEG marker count exceeds its budget.');
        }
    }
}
