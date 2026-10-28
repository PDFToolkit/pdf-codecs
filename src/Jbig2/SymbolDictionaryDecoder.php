<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;

/** T.88 6.5 and 7.4.2; direct, collective and refinement/aggregate symbols.
 */
final readonly class SymbolDictionaryDecoder
{
    public function __construct(private DecodeBudget $budget, private GenericBitmapDecoder $generic, private MmrBitmapDecoder $mmr, private HuffmanSelection $selection, private TextRegionDecoder $text, private StandardTables $standard)
    {
    }

    /**
     * @param list<SymbolDictionary> $dictionaries
     * @param list<HuffmanTable> $custom
     */
    public function decode(BitInput $input, array $dictionaries, array $custom): SymbolDictionary
    {
        $flags = $input->unsigned(2);
        if (($flags & 0xe000) !== 0) {
            throw new MalformedImage('Reserved JBIG2 symbol dictionary flags.');
        }
        $huffman = ($flags & 1) !== 0;
        $refinement = ($flags & 2) !== 0;
        $template = ($flags >> 10) & 3;
        $refinementTemplate = ($flags >> 12) & 1;
        if (!$huffman && ($flags & 252) !== 0 || $huffman && $template !== 0 || !$refinement && ($refinementTemplate !== 0 || ($flags & 128) !== 0) || $huffman && !$refinement && ($flags & 768) !== 0) {
            throw new MalformedImage('Inconsistent JBIG2 symbol dictionary coding flags.');
        }
        if (!$huffman && $custom !== []) {
            throw new MalformedImage('An arithmetic dictionary cannot refer to Huffman tables.');
        }
        $adaptive = $this->points($input, $huffman ? 0 : ($template === 0 ? 4 : 1));
        $refinementAdaptive = $this->points($input, $refinement && $refinementTemplate === 0 ? 2 : 0);
        $signature = json_encode([$huffman, $refinement, $template, $refinementTemplate, $adaptive, $refinementAdaptive], JSON_THROW_ON_ERROR);
        $exportCount = $input->unsigned(4);
        $newCount = $input->unsigned(4);
        if ($newCount > $this->budget->limits->maxSegments || $exportCount > $this->budget->limits->maxSegments) {
            throw new ResourceLimit('JBIG2 symbol count exceeds its configured limit.');
        }
        $this->budget->reserve($newCount * 64 + $exportCount * 32);
        $context = new ArithmeticContext($input, $this->budget);
        $symbols = [];
        $retained = null;
        foreach ($dictionaries as $dictionary) {
            $this->budget->reserve(count($dictionary->symbols) * 32);
            foreach ($dictionary->symbols as $symbol) {
                $symbols[] = $symbol;
            }
            $retained = $dictionary;
        }
        if (($flags & 256) !== 0) {
            if ($retained === null || $retained->retained === null || $retained->codingSignature !== $signature) {
                throw new MalformedImage('JBIG2 retained bitmap contexts are missing or incompatible.');
            }
            $context->useBitmapContexts($retained->retained);
        }
        if ($exportCount > count($symbols) + $newCount) {
            throw new MalformedImage('JBIG2 dictionary exports more symbols than it contains.');
        }
        $codeLength = $this->codeLength(count($symbols) + $newCount);
        if ($huffman) {
            $codeLength = max(1, $codeLength);
        }
        $tables = $huffman ? $this->selection->dictionary($flags, $custom) : [];
        $new = [];
        $height = 0;
        while (count($new) < $newCount) {
            $this->budget->work();
            $height += $huffman ? $tables['DH']->required($input) : $context->required('IADH');
            $width = 0;
            $totalWidth = 0;
            $widths = [];
            do {
                $this->budget->work();
                $delta = $huffman ? $tables['DW']->decode($input) : $context->integer('IADW');
                if ($delta === null) {
                    break;
                }
                if (count($new) + count($widths) >= $newCount) {
                    throw new MalformedImage('JBIG2 height class exceeds its declared symbol count.');
                }
                $width += $delta;
                if (!is_int($width) || !is_int($height)) {
                    throw new MalformedImage('JBIG2 symbol coordinate arithmetic overflow.');
                }
                $this->budget->dimensions(max(1, $width), max(1, $height), 1);
                if ($width < 0 || $height < 0) {
                    throw new MalformedImage('Negative JBIG2 symbol dimensions.');
                }
                $totalWidth += $width;
                if ($refinement) {
                    $instances = $huffman ? $tables['AGGINST']->required($input) : $context->required('IAAI');
                    if ($instances < 1) {
                        throw new MalformedImage('A JBIG2 aggregate needs a positive instance count.');
                    }
                    $this->budget->reserve((count($symbols) + count($new)) * 32);
                    $available = [...$symbols, ...$new];
                    if ($instances > 1) {
                        $parameters = new TextParameters($huffman, true, $instances, refinementTemplate: $refinementTemplate, adaptive: $refinementAdaptive);
                        $bitmap = $this->text->decode($width, $height, $parameters, $available, $codeLength, $context, $input, $huffman ? $this->selection->aggregate() : []);
                    } else {
                        $identifier = $huffman ? $input->bits($codeLength) : $context->identifier($codeLength);
                        $dx = $huffman ? $this->standard->get(15)->required($input) : $context->required('IARDX');
                        $dy = $huffman ? $this->standard->get(15)->required($input) : $context->required('IARDY');
                        $reference = $available[$identifier] ?? throw new MalformedImage('JBIG2 refinement refers to an unavailable symbol.');
                        $refinementContext = $context;
                        if ($huffman) {
                            $size = $this->standard->get(1)->required($input);
                            $refinementContext = $context->substream($input->bounded($size));
                        }
                        $bitmap = $this->generic->refine($width, $height, $refinementTemplate, $reference, $dx, $dy, false, $refinementAdaptive, $refinementContext);
                    }
                    $new[] = $bitmap;
                } elseif ($huffman) {
                    $this->budget->reserve(32);
                    $widths[] = $width;
                } else {
                    $new[] = $this->generic->decode($width, $height, $template, false, $adaptive, $context);
                }
            } while (true);
            if ($huffman && !$refinement) {
                $size = $tables['BMSIZE']->required($input);
                $input->align();
                if ($size === 0) {
                    $collective = new Bitmap($totalWidth, $height, $this->budget);
                    for ($y = 0; $y < $height; ++$y) {
                        for ($x = 0; $x < $totalWidth; ++$x) {
                            $collective->set($x, $y, $input->bit());
                        }
                        $input->align();
                    }
                } else {
                    $collective = $this->mmr->decode($input->bounded($size), $totalWidth, $height, false);
                }
                $offset = 0;
                foreach ($widths as $width) {
                    $new[] = $collective->crop($offset, 0, $width, $height);
                    $offset += $width;
                }
            }
        }
        $this->budget->reserve((count($symbols) + count($new)) * 32);
        $all = [...$symbols, ...$new];
        $exports = [];
        $flag = false;
        $index = 0;
        while ($index < count($all)) {
            $this->budget->work();
            $run = $huffman ? $tables['EX']->required($input) : $context->required('IAEX');
            if ($run < 0 || $run > count($all) - $index) {
                throw new MalformedImage('JBIG2 export run exceeds its dictionary.');
            }
            for ($end = $index + $run; $index < $end; ++$index) {
                if ($flag) {
                    $exports[] = $all[$index];
                }
            }
            $flag = !$flag;
        }
        if (count($exports) !== $exportCount) {
            throw new MalformedImage('JBIG2 exported symbol count does not match its header.');
        }
        return new SymbolDictionary($exports, ($flags & 512) !== 0 ? $context : null, $template, $refinementTemplate, $signature);
    }

    /**
     * @return list<array{int,int}>
     */
    private function points(BitInput $input, int $count): array
    {
        $points = [];
        for ($index = 0; $index < $count; ++$index) {
            $points[] = [$input->signed(1), $input->signed(1)];
        }
        return $points;
    }

    private function codeLength(int $symbols): int
    {
        $length = 0;
        for ($value = max(0, $symbols - 1); $value > 0; $value >>= 1) {
            ++$length;
        }
        return $length;
    }
}
