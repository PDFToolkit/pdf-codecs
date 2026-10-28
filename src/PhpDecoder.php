<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

use PDFToolkit\Codecs\Jbig2\Jbig2Decoder;
use PDFToolkit\Codecs\Jpeg\JpegDecoder;
use PDFToolkit\Codecs\Jpeg2000\Jpeg2000Decoder;

/** Pure PHP dispatch; every call receives its own decoding state and resource budget. */
final readonly class PhpDecoder implements Decoder
{
    public function __construct(private DecodeLimits $limits = new DecodeLimits())
    {
    }

    public function decode(DecodeRequest $request): DecodedImage
    {
        $decoder = match ($request->codec) {
            Codec::Jpeg => new JpegDecoder($this->limits),
            Codec::Jpeg2000 => new Jpeg2000Decoder($this->limits),
            Codec::Jbig2 => new Jbig2Decoder($this->limits),
        };
        return $decoder->decode($request);
    }
}
