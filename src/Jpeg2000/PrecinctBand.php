<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;

final class PrecinctBand
{
    /** @var list<Codeblock> */ public array $blocks = [];
    public TagTree $inclusion;
    public TagTree $zeroPlanes;
    public int $x0 = PHP_INT_MAX;
    public int $y0 = PHP_INT_MAX;
    public function finish(DecodeBudget $budget): void
    {
        $x1 = 0;
        $y1 = 0;
        foreach ($this->blocks as $b) {
            $this->x0 = min($this->x0, $b->column);
            $this->y0 = min($this->y0, $b->row);
            $x1 = max($x1, $b->column + 1);
            $y1 = max($y1, $b->row + 1);
        }
        $this->inclusion = new TagTree($x1 - $this->x0, $y1 - $this->y0, $budget);
        $this->zeroPlanes = new TagTree($x1 - $this->x0, $y1 - $this->y0, $budget);
    }
}
