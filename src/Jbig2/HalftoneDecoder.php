<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;

/** T.88 6.6/6.7 and Annex C, including skipped grid cells and all composition operators.
 */
final readonly class HalftoneDecoder
{
    public function __construct(private DecodeBudget $budget, private GenericBitmapDecoder $generic, private MmrBitmapDecoder $mmr)
    {
    }

    /**
     * @return non-empty-list<Bitmap>
     */
    public function patterns(BitInput $input): array
    {
        $flags = $input->unsigned(1);
        $mmr = ($flags & 1) !== 0;
        $template = ($flags >> 1) & 3;
        if (($flags & 0xf8) !== 0 || $mmr && $template !== 0) {
            throw new MalformedImage('Invalid JBIG2 pattern dictionary flags.');
        }
        $width = $input->unsigned(1);
        $height = $input->unsigned(1);
        $count = $input->unsigned(4) + 1;
        if ($count > $this->budget->limits->maxSegments) {
            throw new ResourceLimit('JBIG2 pattern count exceeds its configured limit.');
        }
        $this->budget->reserve($count * 32);
        if ($width === 0 || $height === 0) {
            throw new MalformedImage('JBIG2 patterns must have positive dimensions.');
        }
        $adaptive = [[-$width, 0]];
        if ($template === 0) {
            $adaptive = [...$adaptive, [-3, -1], [2, -2], [-2, -2]];
        }
        $collective = $mmr ? $this->mmr->decode($input, $width * $count, $height, false)
            : $this->generic->decode($width * $count, $height, $template, false, $adaptive, new ArithmeticContext($input, $this->budget), implicitAdaptive: true);
        $patterns = [$collective->crop(0, 0, $width, $height)];
        for ($index = 1; $index < $count; ++$index) {
            $patterns[] = $collective->crop($index * $width, 0, $width, $height);
        }
        return $patterns;
    }

    /**
     * @param non-empty-list<Bitmap> $patterns
     */
    public function region(RegionInfo $info, BitInput $input, array $patterns): Bitmap
    {
        $flags = $input->unsigned(1);
        $mmr = ($flags & 1) !== 0;
        $template = ($flags >> 1) & 3;
        $skipEnabled = ($flags & 8) !== 0;
        $operator = ($flags >> 4) & 7;
        if ($operator > 4 || $mmr && ($skipEnabled || $template !== 0)) {
            throw new MalformedImage('Invalid JBIG2 halftone flags.');
        }
        $gridWidth = $input->unsigned(4);
        $gridHeight = $input->unsigned(4);
        $offsetX = $input->signed(4);
        $offsetY = $input->signed(4);
        $vectorX = $input->unsigned(2);
        $vectorY = $input->unsigned(2);
        $this->budget->dimensions($gridWidth, $gridHeight, 1);
        $region = new Bitmap($info->width, $info->height, $this->budget, ($flags >> 7) & 1);
        $pattern = $patterns[0];
        $skip = $skipEnabled ? new Bitmap($gridWidth, $gridHeight, $this->budget) : null;
        if ($skip !== null) {
            $this->budget->work($gridWidth * $gridHeight);
            for ($row = 0; $row < $gridHeight; ++$row) {
                for ($column = 0; $column < $gridWidth; ++$column) {
                    $x = ($offsetX + $row * $vectorY + $column * $vectorX) >> 8;
                    $y = ($offsetY + $row * $vectorX - $column * $vectorY) >> 8;
                    $skip->set($column, $row, (int) ($x + $pattern->width <= 0 || $x >= $info->width || $y + $pattern->height <= 0 || $y >= $info->height));
                }
            }
        }
        $adaptive = [[$template <= 1 ? 3 : 2, -1]];
        if ($template === 0) {
            $adaptive = [...$adaptive, [-3, -1], [2, -2], [-2, -2]];
        }
        $bits = 0;
        for ($value = count($patterns) - 1; $value > 0; $value >>= 1) {
            ++$bits;
        }
        $context = new ArithmeticContext($input, $this->budget);
        $planes = [];
        for ($bit = $bits - 1; $bit >= 0; --$bit) {
            $planes[$bit] = $mmr ? $this->mmr->decode($input, $gridWidth, $gridHeight, true)
                : $this->generic->decode($gridWidth, $gridHeight, $template, false, $adaptive, $context, $skip);
        }
        $this->budget->work($gridWidth * $gridHeight);
        for ($row = 0; $row < $gridHeight; ++$row) {
            for ($column = 0; $column < $gridWidth; ++$column) {
                $binary = 0;
                $index = 0;
                for ($bit = $bits - 1; $bit >= 0; --$bit) {
                    $binary ^= $planes[$bit]->get($column, $row);
                    $index |= $binary << $bit;
                }
                $pattern = $patterns[$index] ?? throw new MalformedImage('JBIG2 halftone index exceeds its pattern dictionary.');
                $x = ($offsetX + $row * $vectorY + $column * $vectorX) >> 8;
                $y = ($offsetY + $row * $vectorX - $column * $vectorY) >> 8;
                $region->compose($pattern, $x, $y, $operator);
            }
        }
        return $region;
    }
}
