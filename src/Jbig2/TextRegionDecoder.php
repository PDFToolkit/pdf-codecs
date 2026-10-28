<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** T.88 6.4; arithmetic/Huffman text and refinement, all corners/transposition/operators.
 */
final readonly class TextRegionDecoder
{
    public function __construct(private DecodeBudget $budget, private GenericBitmapDecoder $generic)
    {
    }

    /**
     * @param list<Bitmap> $symbols
     * @param array<string,HuffmanTable> $tables
     */
    public function decode(int $width, int $height, TextParameters $settings, array $symbols, int $codeLength, ArithmeticContext $context, BitInput $input, array $tables): Bitmap
    {
        $bitmap = new Bitmap($width, $height, $this->budget, $settings->default);
        $stripSize = 1 << $settings->logStrip;
        $stripT = -$this->value('DT', $settings, $context, $input, $tables);
        $firstS = 0;
        $instances = 0;
        while ($instances < $settings->instances) {
            $this->budget->work();
            $stripT += $this->value('DT', $settings, $context, $input, $tables);
            $firstS += $this->value('FS', $settings, $context, $input, $tables);
            $currentS = $firstS;
            do {
                $this->budget->work();
                if ($instances >= $settings->instances) {
                    throw new MalformedImage('JBIG2 text strip exceeds its declared instance count.');
                }
                $currentT = $stripSize === 1 ? 0 : ($settings->huffman ? $input->bits($settings->logStrip) : $context->required('IAIT'));
                if ($currentT < 0 || $currentT >= $stripSize) {
                    throw new MalformedImage('JBIG2 within-strip coordinate exceeds its strip.');
                }
                $t = $stripSize * $stripT + $currentT;
                $identifier = $settings->huffman ? (isset($tables['ID']) ? $tables['ID']->required($input) : $input->bits($codeLength)) : $context->identifier($codeLength);
                $symbol = $symbols[$identifier] ?? throw new MalformedImage('JBIG2 text references an unknown symbol.');
                $refine = $settings->refinement ? ($settings->huffman ? $input->bit() : $context->required('IARI')) : 0;
                if ($refine !== 0 && $refine !== 1) {
                    throw new MalformedImage('Invalid JBIG2 refinement indicator.');
                }
                if ($refine !== 0) {
                    $dw = $this->value('RDW', $settings, $context, $input, $tables);
                    $dh = $this->value('RDH', $settings, $context, $input, $tables);
                    $dx = $this->value('RDX', $settings, $context, $input, $tables);
                    $dy = $this->value('RDY', $settings, $context, $input, $tables);
                    $refinement = $context;
                    if ($settings->huffman) {
                        $size = $tables['RSIZE']->required($input);
                        $refinement = $context->substream($input->bounded($size));
                    }
                    $symbol = $this->generic->refine(
                        $symbol->width + $dw,
                        $symbol->height + $dh,
                        $settings->refinementTemplate,
                        $symbol,
                        ($dw >> 1) + $dx,
                        ($dh >> 1) + $dy,
                        false,
                        $settings->adaptive,
                        $refinement
                    );
                }
                // 6.4.5 updates CURS before right/bottom corners and afterwards for left/top.
                $advanceBefore = $settings->transposed ? ($settings->corner & 1) === 0 : ($settings->corner & 2) !== 0;
                $advance = ($settings->transposed ? $symbol->height : $symbol->width) - 1;
                if ($advanceBefore) {
                    $currentS += $advance;
                }
                $left = ($settings->transposed ? $t : $currentS) - (($settings->corner & 2) !== 0 ? $symbol->width - 1 : 0);
                $top = ($settings->transposed ? $currentS : $t) - (($settings->corner & 1) === 0 ? $symbol->height - 1 : 0);
                $bitmap->compose($symbol, $left, $top, $settings->operator);
                if (!$advanceBefore) {
                    $currentS += $advance;
                }
                ++$instances;
                $delta = $settings->huffman ? $tables['DS']->decode($input) : $context->integer('IADS');
                if ($delta === null) {
                    break;
                }
                $currentS += $delta + $settings->dsOffset;
            } while (true);
        }
        return $bitmap;
    }

    /**
     * @param array<string,HuffmanTable> $tables
     */
    private function value(string $name, TextParameters $settings, ArithmeticContext $context, BitInput $input, array $tables): int
    {
        return $settings->huffman ? ($tables[$name] ?? throw new MalformedImage('Missing JBIG2 text Huffman table.'))->required($input) : $context->required('IA' . $name);
    }
}
