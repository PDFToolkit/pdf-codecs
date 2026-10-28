<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

/** Immutable segment transport and explicit reference/retention metadata.
 */
final readonly class Segment
{
    /**
     * @param list<int> $references
     * @param list<bool> $retained
     */
    public function __construct(public int $number, public int $type, public int $page, public array $references, public array $retained, public bool $deferred, public BitInput $input, public ?int $actualRows = null)
    {
    }
}
