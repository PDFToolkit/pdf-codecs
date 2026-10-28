<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

enum Codec: string
{
    case Jpeg = 'DCTDecode';
    case Jpeg2000 = 'JPXDecode';
    case Jbig2 = 'JBIG2Decode';
}
