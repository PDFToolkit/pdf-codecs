<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\DecodeBudget;

/** Frame component and its request-local progressive state. @internal */
final class JpegComponent
{
    public int $predictor = 0;
    /** @var list<int> */
    public array $approximation;
    /** @var list<int>|null */
    public ?array $quantization = null;
    public ?HuffmanTable $dc = null;
    public ?HuffmanTable $ac = null;
    public readonly CoefficientBuffer $coefficients;
    public readonly int $width;
    public readonly int $height;
    public readonly int $blocksX;
    public readonly int $blocksY;
    public readonly int $stride;

    public function __construct(
        public readonly int $id,
        public readonly int $horizontal,
        public readonly int $vertical,
        public readonly int $quantizationId,
        int $width,
        int $height,
        int $maximumH,
        int $maximumV,
        DecodeBudget $budget,
    ) {
        $this->width = intdiv($width * $horizontal + $maximumH - 1, $maximumH);
        $this->height = intdiv($height * $vertical + $maximumV - 1, $maximumV);
        $this->blocksX = intdiv($this->width + 7, 8);
        $this->blocksY = intdiv($this->height + 7, 8);
        $this->stride = intdiv($width + 8 * $maximumH - 1, 8 * $maximumH) * $horizontal;
        $paddedRows = intdiv($height + 8 * $maximumV - 1, 8 * $maximumV) * $vertical;
        $budget->reserve(8192);
        $this->approximation = array_fill(0, 64, -1);
        $this->coefficients = new CoefficientBuffer($this->stride * $paddedRows * 64, $budget);
    }

    public function offset(int $x, int $y): int
    {
        return ($y * $this->stride + $x) * 64;
    }
}
