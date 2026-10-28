<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;

final class Boxes
{
    private int $count = 0;
    private int $metadata = 0;
    public function __construct(private readonly DecodeBudget $budget)
    {
    }
    public function next(Input $input, int $depth): Box
    {
        $this->budget->work();
        if ($depth > $this->budget->limits->maxDepth || ++$this->count > $this->budget->limits->maxSegments) {
            throw new ResourceLimit('JPEG 2000 box budget exhausted.');
        }
        $length = $input->u32();
        $type = $input->take(4);
        $header = 8;
        if ($length === 1) {
            $high = $input->u32();
            $low = $input->u32();
            if ($high !== 0) {
                throw new ResourceLimit('JPEG 2000 box exceeds the supported input budget.');
            }
            $length = $low;
            $header = 16;
        } elseif ($length === 0) {
            $length = $input->remaining() + 8;
        }
        if ($length < $header) {
            throw new MalformedImage('Invalid JPEG 2000 box length.');
        }
        $contents = $input->view($length - $header);
        return new Box($type, $contents);
    }
    public function metadata(int $bytes): void
    {
        if ($bytes > $this->budget->limits->maxMetadataBytes - $this->metadata) {
            throw new ResourceLimit('JPEG 2000 metadata budget exhausted.');
        }
        $this->metadata += $bytes;
        $this->budget->reserve($bytes);
    }
}
