<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

interface Decoder
{
    public function decode(DecodeRequest $request): DecodedImage;
}
