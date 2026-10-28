<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** Original cdef channel and association; outputChannel identifies its returned plane. */
final readonly class ChannelDefinition
{
    public function __construct(public int $channel, public int $type, public int $association, public int $outputChannel)
    {
        if ($channel < 0 || $channel > 65535 || $outputChannel < 0 || $outputChannel > 65535 || $association < 0 || $association > 65535 || !in_array($type, [0, 1, 2, 65535], true)) {
            throw new \InvalidArgumentException('Invalid JPEG 2000 channel definition.');
        }
    }
}
