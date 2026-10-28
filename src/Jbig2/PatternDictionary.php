<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

final readonly class PatternDictionary
{
    /**
     * @param non-empty-list<Bitmap> $patterns
     */
    public function __construct(public array $patterns)
    {
    }
}
