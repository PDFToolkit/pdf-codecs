<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;

/** T.800 B.3–B.7: geometry is retained in the reference grid, including odd origins. */
final readonly class TileGeometry
{
    public function __construct(private DecodeBudget $budget)
    {
    }
    /** @param list<Component> $definitions */
    public function initialize(Tile $tile, array $definitions): void
    {
        foreach ($definitions as $c => $definition) {
            $coding = $tile->header->componentCoding[$c] ?? $tile->header->coding;
            $q = $tile->header->componentQuantization[$c] ?? $tile->header->quantization;
            if ($coding === null || $q === null) {
                throw new MalformedImage('Missing JPEG 2000 coding or quantization default.');
            }
            if ($coding->levels > $this->budget->limits->maxDepth) {
                throw new ResourceLimit('Wavelet decomposition exceeds its depth budget.');
            }
            $b = $tile->bounds;
            $bounds = new Rect(Rect::ceil($b->x0, $definition->dx), Rect::ceil($b->y0, $definition->dy), Rect::ceil($b->x1, $definition->dx), Rect::ceil($b->y1, $definition->dy));
            $tc = new TileComponent($definition, $bounds, $coding, $q, $tile->header->roi[$c] ?? 0);
            $tile->components[] = $tc;
            $bandIndex = 0;
            for ($r = 0;$r <= $coding->levels;++$r) {
                $scale = 1 << ($coding->levels - $r);
                $rb = $bounds->reduce($scale);
                [$px,$py] = $coding->precincts[$r];
                $pw = 1 << $px;
                $ph = 1 << $py;
                $firstX = intdiv($rb->x0, $pw);
                $firstY = intdiv($rb->y0, $ph);
                $columns = $rb->width === 0 ? 0 : Rect::ceil($rb->x1, $pw) - $firstX;
                $rows = $rb->height === 0 ? 0 : Rect::ceil($rb->y1, $ph) - $firstY;
                $res = new Resolution($rb, $r, $pw, $ph, $columns, $rows, $firstX, $firstY);
                $tc->resolutions[] = $res;
                foreach ($r === 0 ? ['LL'] : ['HL','LH','HH'] as $kind) {
                    $hx = $kind === 'HL' || $kind === 'HH';
                    $hy = $kind === 'LH' || $kind === 'HH';
                    $bscale = $r === 0 ? $scale : $scale * 2;
                    $bb = $r === 0 ? $rb : new Rect(Rect::ceil($bounds->x0 - ($hx ? $scale : 0), $bscale), Rect::ceil($bounds->y0 - ($hy ? $scale : 0), $bscale), Rect::ceil($bounds->x1 - ($hx ? $scale : 0), $bscale), Rect::ceil($bounds->y1 - ($hy ? $scale : 0), $bscale));
                    [$mb,$step] = $q->band($bandIndex++, $r, $definition->precision, (int)$hx + (int)$hy, $coding);
                    if ($mb < 0 || $mb > 37) {
                        throw new MalformedImage('Invalid magnitude bit-plane count.');
                    }
                    $band = new Subband($bb, $kind, $mb, $step, $tc->roi);
                    $res->bands[] = $band;
                    $spw = $r === 0 ? $pw : intdiv($pw, 2);
                    $sph = $r === 0 ? $ph : intdiv($ph, 2);
                    $cw = 1 << min($coding->blockX, $px - ($r > 0 ? 1 : 0));
                    $ch = 1 << min($coding->blockY, $py - ($r > 0 ? 1 : 0));
                    if ($bb->width === 0 || $bb->height === 0) {
                        continue;
                    }
                    for ($by = intdiv($bb->y0, $ch);$by < Rect::ceil($bb->y1, $ch);++$by) {
                        for ($bx = intdiv($bb->x0, $cw);$bx < Rect::ceil($bb->x1, $cw);++$bx) {
                            $this->budget->work();
                            $this->budget->reserve(512);
                            $cb = new Rect(max($bb->x0, $bx * $cw), max($bb->y0, $by * $ch), min($bb->x1, ($bx + 1) * $cw), min($bb->y1, ($by + 1) * $ch));
                            $pcx = intdiv($cb->x0, $spw) - $firstX;
                            $pcy = intdiv($cb->y0, $sph) - $firstY;
                            $index = $pcy * $columns + $pcx;
                            if ($pcx < 0 || $pcx >= $columns || $pcy < 0 || $pcy >= $rows) {
                                throw new MalformedImage('Invalid precinct geometry.');
                            }
                            $group = $band->precincts[$index] ??= new PrecinctBand();
                            $group->blocks[] = new Codeblock($cb, $bx, $by, $coding);
                        }
                    }
                    foreach ($band->precincts as $group) {
                        $group->finish($this->budget);
                    }
                }
            }
        }
        $tile->initialized = true;
        $this->packets($tile);
    }
    public function packets(Tile $tile): void
    {
        $all = [];
        foreach ($tile->components as $c => $tc) {
            foreach ($tc->resolutions as $res) {
                $scale = 1 << ($tc->coding->levels - $res->number);
                for ($p = 0;$p < $res->columns * $res->rows;++$p) {
                    $x = max($tile->bounds->x0, ($res->firstX + $p % $res->columns) * $res->precinctX * $scale * $tc->definition->dx);
                    $y = max($tile->bounds->y0, ($res->firstY + intdiv($p, $res->columns)) * $res->precinctY * $scale * $tc->definition->dy);
                    for ($l = 0;$l < $tile->header->layers;++$l) {
                        if (count($all) >= $this->budget->limits->maxSegments) {
                            throw new ResourceLimit('JPEG 2000 packet budget exhausted.');
                        }
                        $this->budget->reserve(256);
                        $all[] = new Packet($l, $c, $res, $p, $x, $y);
                    }
                }
            }
        }
        $volumes = $tile->header->progressions;
        if ($volumes === []) {
            $volumes = [[0,0,$tile->header->layers,33,count($tile->components),$tile->header->progression]];
        }
        $this->budget->reserve(count($all) * 192);
        $packets = [];
        $seen = $tile->emitted;
        foreach ($volumes as [$r0,$c0,$l1,$r1,$c1,$order]) {
            if ($l1 > $tile->header->layers) {
                throw new MalformedImage('Progression exceeds the final layer count.');
            }
            $part = [];
            foreach ($all as $p) {
                $this->budget->work();
                if ($p->layer < $l1 && $p->component >= $c0 && $p->component < $c1 && $p->resolution->number >= $r0 && $p->resolution->number < $r1 && !isset($seen[$p->key()])) {
                    $part[] = $p;
                    $seen[$p->key()] = true;
                }
            }
            $this->budget->work(count($part) * max(1, (int)ceil(log(max(1, count($part)), 2))));
            usort($part, static fn (Packet $a, Packet $b): int => $a->order($order) <=> $b->order($order));
            array_push($packets, ...$part);
        }
        $tile->packets = $packets;
        $tile->nextPacket = 0;
    }
}
