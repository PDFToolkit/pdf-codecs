<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

/** T.88 text/aggregate region parameters, independent of the segment transport.
 */
final readonly class TextParameters
{
    /**
     * @param list<array{int,int}> $adaptive
     */
    public function __construct(
        public bool $huffman,
        public bool $refinement,
        public int $instances,
        public int $logStrip = 0,
        public int $corner = 1,
        public bool $transposed = false,
        public int $operator = 0,
        public int $default = 0,
        public int $dsOffset = 0,
        public int $refinementTemplate = 0,
        public array $adaptive = [],
        public int $huffmanFlags = 0,
    ) {
    }
}
