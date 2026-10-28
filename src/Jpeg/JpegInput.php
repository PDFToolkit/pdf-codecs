<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\DecodeBudget;

/** Bounded cursor shared by marker and entropy readers; never scans for recovery. @internal */
final class JpegInput
{
    public int $position = 0;
    public readonly int $length;

    public function __construct(private readonly string $bytes, private readonly DecodeBudget $budget)
    {
        $this->length = strlen($bytes);
    }

    /** @phpstan-impure */
    public function byte(): int
    {
        $this->budget->work();
        if ($this->position >= $this->length) {
            throw new MalformedImage('Truncated JPEG input.');
        }
        return ord($this->bytes[$this->position++]);
    }

    public function word(): int
    {
        return ($this->byte() << 8) | $this->byte();
    }

    public function take(int $length): string
    {
        if ($length < 0 || $length > $this->length - $this->position) {
            throw new MalformedImage('JPEG segment extends past the encoded input.');
        }
        $this->budget->work($length);
        $value = substr($this->bytes, $this->position, $length);
        $this->position += $length;
        return $value;
    }

    public function marker(): int
    {
        if ($this->byte() !== 0xff) {
            throw new MalformedImage('Expected a JPEG marker at the segment boundary.');
        }
        do {
            $marker = $this->byte();
        } while ($marker === 0xff);
        if ($marker === 0) {
            throw new MalformedImage('Stuffed entropy byte outside a JPEG scan.');
        }
        return $marker;
    }

    public function segmentEnd(): int
    {
        $length = $this->word();
        if ($length < 2 || $length - 2 > $this->length - $this->position) {
            throw new MalformedImage('Invalid JPEG segment length.');
        }
        return $this->position + $length - 2;
    }

    public function finish(int $end): void
    {
        if ($this->position !== $end) {
            throw new MalformedImage('JPEG segment length disagrees with its contents.');
        }
    }
}
