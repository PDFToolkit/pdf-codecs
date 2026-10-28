<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

/** Exported symbols and optional retained bitmap arithmetic contexts, owned by one request.
 */
final readonly class SymbolDictionary
{
    /**
     * @param list<Bitmap> $symbols
     */
    public function __construct(public array $symbols, public ?ArithmeticContext $retained, public int $template, public int $refinementTemplate, public string $codingSignature)
    {
    }
}
