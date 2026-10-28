<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\Decoder;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\DecodedImage;

final readonly class Jpeg2000Decoder implements Decoder
{
    public function __construct(private DecodeLimits $limits = new DecodeLimits())
    {
    }
    public function decode(DecodeRequest $request): DecodedImage
    {
        if ($request->codec !== Codec::Jpeg2000) {
            throw new \InvalidArgumentException('The JPEG 2000 decoder requires JPXDecode input.');
        }
        $budget = new DecodeBudget($this->limits);
        $budget->input($request);
        return str_starts_with($request->bytes, "\xff\x4f") ? (new Codestream($budget))->decode($request->bytes) : (new Jp2Container($request->bytes, $budget))->decode();
    }
}
