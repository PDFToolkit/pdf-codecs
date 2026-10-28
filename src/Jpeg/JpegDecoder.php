<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\DecodedImage;
use PDFToolkit\Codecs\Decoder;
use PDFToolkit\Codecs\UnsupportedFeature;

/** PDF DCTDecode: eight-bit Huffman sequential and progressive JPEG. */
final readonly class JpegDecoder implements Decoder
{
    public function __construct(private DecodeLimits $limits = new DecodeLimits())
    {
    }

    public function decode(DecodeRequest $request): DecodedImage
    {
        if ($request->codec !== Codec::Jpeg) {
            throw new UnsupportedFeature('The JPEG decoder accepts DCTDecode requests only.');
        }
        return (new JpegSession($request, $this->limits))->decode();
    }
}
