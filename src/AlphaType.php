<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

enum AlphaType: string
{
    case None = 'none';
    case Unassociated = 'unassociated';
    case Associated = 'associated';
}
