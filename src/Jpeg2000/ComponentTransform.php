<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;

/** T.801 J.3.1.1.1 and Annex K; returns native sample values, before final clipping. */
final readonly class ComponentTransform
{
    public function __construct(private DecodeBudget $budget)
    {
    }
    /** @param array<int,array<int,int|float>> $samples */
    public function apply(Tile $tile, array $samples): TileOutput
    {
        $extension = $tile->header->extension;
        $definitions = [];
        foreach ($tile->components as $tc) {
            $d = $tc->definition;
            $definitions[] = new Component($d->precision, $d->signed, $d->dx, $d->dy, $tc->bounds);
        }
        if ($tile->header->arrayMct && $extension->order !== []) {
            $id = $extension->order[0];
            $series = $extension->collections[$id] ?? throw new MalformedImage('Missing component transform collection.');
            $s = $series->input();
            $collections = $s->u16();
            if ($collections !== 1) {
                throw new UnsupportedFeature('JPX baseline requires a single transform collection.');
            }
            $type = $s->u8();
            if ($type !== 1) {
                throw new UnsupportedFeature('JPX baseline requires array decorrelation.');
            }
            $inputs = $this->indices($s);
            $outputs = $this->indices($s);
            $flags = ($s->u8() << 16) | $s->u16();
            if (($flags & 0xff0000) !== 0) {
                throw new UnsupportedFeature('JPX baseline requires irreversible decorrelation.');
            }
            $s->done();
            $matrixIndex = $flags & 255;
            $offsetIndex = ($flags >> 8) & 255;
            $matrix = $matrixIndex === 0 ? null : $extension->array($matrixIndex, 1, count($inputs) * count($outputs), $this->budget);
            $offsets = $offsetIndex === 0 ? array_fill(0, count($outputs), 0) : $extension->array($offsetIndex, 2, count($outputs), $this->budget);
            $base = $definitions[$inputs[0]] ?? throw new MalformedImage('Missing transform input.');
            foreach ($inputs as $i) {
                $d = $definitions[$i] ?? throw new MalformedImage('Missing transform input.');
                if ($d->bounds != $base->bounds || $d->dx !== $base->dx || $d->dy !== $base->dy) {
                    throw new MalformedImage('Transform input sampling grids disagree.');
                }
            }
            $result = [];
            $outDefinitions = [];
            $n = $base->bounds->width * $base->bounds->height;
            foreach ($outputs as $row => $out) {
                if (isset($result[$out])) {
                    throw new MalformedImage('Repeated transform output.');
                }
                $depth = $extension->depths[$out] ?? throw new MalformedImage('Missing reconstructed component depth.');
                $this->budget->reserve($n * 32);
                $values = [];
                for ($i = 0;$i < $n;++$i) {
                    $value = (float)$offsets[$row];
                    foreach ($inputs as $column => $source) {
                        $this->budget->work();
                        $coefficient = $matrix === null ? ($row === $column ? 1 : 0) : $matrix[$row * count($inputs) + $column];
                        $value += $coefficient * $samples[$source][$i];
                    }
                    if (!is_finite($value)) {
                        throw new MalformedImage('Non-finite component transform output.');
                    }
                    $values[] = $value;
                }
                $result[$out] = $values;
                $outDefinitions[$out] = new Component(($depth & 127) + 1, ($depth & 128) !== 0, $base->dx, $base->dy, $base->bounds);
            }
            ksort($result);
            ksort($outDefinitions);
            if (array_keys($result) !== range(0, count($extension->depths) - 1)) {
                throw new MalformedImage('Transform does not produce every reconstructed component.');
            }
            $samples = $result;
            $definitions = array_values($outDefinitions);
        } else {
            if ($extension->depths !== [] && count($extension->depths) !== count($definitions)) {
                throw new MalformedImage('Reconstructed component count requires a component transform.');
            }
            foreach ($definitions as $c => $d) {
                $depth = $extension->depths[$c] ?? ($d->precision - 1 | ($d->signed ? 128 : 0));
                $definitions[$c] = new Component(($depth & 127) + 1, ($depth & 128) !== 0, $d->dx, $d->dy, $d->bounds);
                $offset = $d->signed ? 0 : 1 << ($d->precision - 1);
                $this->budget->reserve(count($samples[$c]) * 32);
                foreach ($samples[$c] as $i => $value) {
                    $samples[$c][$i] = $value + $offset;
                }
            }
        }
        foreach ($extension->nonlinear as $c => $nonlinearity) {
            if (!isset($definitions[$c])) {
                throw new MalformedImage('Non-linearity refers to a missing reconstructed component.');
            }
        }
        foreach ($definitions as $c => $definition) {
            $nlt = $extension->nonlinear[$c] ?? $extension->defaultNonlinear;
            if ($nlt === null || $nlt->type === 0) {
                continue;
            }
            $this->budget->reserve(count($samples[$c]) * 32);
            $values = [];
            foreach ($samples[$c] as $v) {
                $this->budget->work();
                $values[] = $nlt->apply($v, $definition);
            }
            $samples[$c] = $values;
            $definitions[$c] = new Component(($nlt->depth & 127) + 1, ($nlt->depth & 128) !== 0, $definition->dx, $definition->dy, $definition->bounds);
        }
        return new TileOutput($definitions, $samples);
    }
    /** @return non-empty-list<int> */
    private function indices(Input $s): array
    {
        $descriptor = $s->u16();
        $count = $descriptor & 32767;
        if ($count === 0) {
            throw new MalformedImage('Empty component collection.');
        }
        if ($count > $this->budget->limits->maxComponents) {
            throw new ResourceLimit('Transform component budget exhausted.');
        }
        $indices = [];
        for ($i = 0;$i < $count;++$i) {
            $index = ($descriptor & 32768) !== 0 ? $s->u16() : $s->u8();
            if ($index >= $this->budget->limits->maxComponents) {
                throw new ResourceLimit('Transform component index exceeds its budget.');
            }
            $indices[] = $index;
        }
        return $indices;
    }
}
