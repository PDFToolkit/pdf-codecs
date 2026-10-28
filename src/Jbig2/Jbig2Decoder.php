<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\ColorInformation;
use PDFToolkit\Codecs\ComponentPlane;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\DecodedImage;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\Decoder;

/** Pure PHP JBIG2; one request owns global segments, page state, contexts and resource accounting. */
final readonly class Jbig2Decoder implements Decoder
{
    public function __construct(private DecodeLimits $limits = new DecodeLimits())
    {
    }

    public function decode(DecodeRequest $request): DecodedImage
    {
        if ($request->codec !== Codec::Jbig2) {
            throw new \InvalidArgumentException('Jbig2Decoder requires a JBIG2 request.');
        }
        $budget = new DecodeBudget($this->limits);
        $budget->input($request);
        $reader = new SegmentReader($budget);
        $globals = $request->globals === null || $request->globals === '' ? [] : $reader->read($request->globals, true);
        $segments = [...$globals, ...$reader->read($request->bytes)];
        $bitmap = (new Jbig2Session($budget))->decode($segments);
        return new DecodedImage(
            $bitmap->width,
            $bitmap->height,
            [new ComponentPlane($bitmap->width, $bitmap->height, 1, false, $bitmap->pdfSamples())],
            new ColorInformation('Gray')
        );
    }
}
