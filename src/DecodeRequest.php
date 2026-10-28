<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** Original encoded bytes and explicit codec parameters; no file or network access. */
final readonly class DecodeRequest
{
    public function __construct(public Codec $codec, public string $bytes, public ?int $colorTransform = null, public ?string $globals = null)
    {
        if ($bytes === '' || $colorTransform !== null && ($codec !== Codec::Jpeg || !in_array($colorTransform, [0, 1], true)) || $globals !== null && $codec !== Codec::Jbig2) {
            throw new \InvalidArgumentException('Codec bytes and parameters must match the explicit format.');
        }
    }
}
