<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\ColorInformation;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\DecodedImage;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;

/** One codestream owns its headers, tile parts, packet state and output buffers. */
final class Codestream
{
    private Header $main;
    /** @var list<Component> */ private array $components = [];
    /** @var array<int,Tile> */ private array $tiles = [];
    /** @var array<int,string> */ private array $ppm = [];
    /** @var list<string> */ private array $packedHeaders = [];
    private bool $packedPrepared = false;
    private int $packedIndex = 0;
    private Rect $bounds;
    private int $tileX = 0;
    private int $tileY = 0;
    private int $tileWidth = 0;
    private int $tileHeight = 0;
    private int $columns = 0;
    private int $rows = 0;
    private int $markers = 0;
    private int $capabilities = 0;
    public function __construct(private readonly DecodeBudget $budget)
    {
        $this->main = new Header();
    }
    public function decode(string $bytes, ColorInformation $color = new ColorInformation()): DecodedImage
    {
        $input = new Input($bytes);
        if ($input->u16() !== 0xff4f) {
            throw new MalformedImage('Missing JPEG 2000 SOC marker.');
        }
        $finished = false;
        while ($input->remaining() > 0) {
            $this->marker();
            $position = $input->position;
            $marker = $input->u16();
            $this->markerCode($marker);
            if ($marker >= 0xff30 && $marker <= 0xff3f) {
                continue;
            }
            if ($marker === 0xffd9) {
                $finished = true;
                break;
            }
            if ($marker === 0xff90) {
                $this->tilePart($input, $position);
                continue;
            }
            if ($this->tiles !== []) {
                throw new MalformedImage('Main-header marker after a tile part.');
            }
            $length = $input->u16();
            if ($length < 2) {
                throw new MalformedImage('Invalid marker length.');
            }
            $segment = $input->view($length - 2);
            if ($marker === 0xff51) {
                $this->size($segment);
            } elseif ($marker === 0xff60) {
                $this->packed($segment, $this->ppm);
            } else {
                $this->header($marker, $segment, $this->main, false);
            }
            $segment->done();
        }
        if (!$finished || $this->components === [] || count($this->tiles) !== $this->columns * $this->rows) {
            throw new MalformedImage('Incomplete JPEG 2000 codestream.');
        }
        $input->done();
        if ($this->packedPrepared && $this->packedIndex !== count($this->packedHeaders)) {
            throw new MalformedImage('Unused packed packet headers.');
        }
        $planes = [];
        $samples = [];
        $outputDefinitions = [];
        $wavelet = new Wavelet($this->budget);
        foreach ($this->tiles as $tile) {
            if ($tile->declaredParts !== 0 && $tile->nextPart !== $tile->declaredParts) {
                throw new MalformedImage('Missing declared tile parts.');
            }
            if (($this->capabilities & 256) !== 0 && $tile->header->extension->depths === []) {
                throw new MalformedImage('Missing component bit-depth definition.');
            }
            $decoded = [];
            foreach ($tile->components as $c => $component) {
                $decoded[$c] = $wavelet->decode($component);
            }
            if ($tile->header->mct) {
                $this->transform($tile, $decoded);
            }
            $output = (new ComponentTransform($this->budget))->apply($tile, $decoded);
            if ($outputDefinitions === []) {
                foreach ($output->definitions as $c => $definition) {
                    $b = new Rect(Rect::ceil($this->bounds->x0, $definition->dx), Rect::ceil($this->bounds->y0, $definition->dy), Rect::ceil($this->bounds->x1, $definition->dx), Rect::ceil($this->bounds->y1, $definition->dy));
                    $outputDefinitions[] = new Component($definition->precision, $definition->signed, $definition->dx, $definition->dy, $b);
                    $count = $b->width * $b->height;
                    $this->budget->reserve($count * 32);
                    $samples[$c] = array_fill(0, $count, 0);
                }
            }
            if (count($output->definitions) !== count($outputDefinitions)) {
                throw new MalformedImage('Reconstructed component count changes between tiles.');
            }
            foreach ($output->definitions as $c => $definition) {
                $target = $outputDefinitions[$c];
                if ($target->precision !== $definition->precision || $target->signed !== $definition->signed || $target->dx !== $definition->dx || $target->dy !== $definition->dy) {
                    throw new MalformedImage('Reconstructed component format changes between tiles.');
                }
                $b = $definition->bounds;
                $full = $target->bounds;
                $i = 0;
                for ($y = $b->y0;$y < $b->y1;++$y) {
                    for ($x = $b->x0;$x < $b->x1;++$x) {
                        $samples[$c][($y - $full->y0) * $full->width + $x - $full->x0] = $output->samples[$c][$i++];
                    }
                }
            }
        }
        foreach ($outputDefinitions as $c => $definition) {
            $planes[] = (new PlaneWriter($this->budget))->write($definition, $samples[$c], false);
        }
        if ($planes === []) {
            throw new MalformedImage('The codestream has no component planes.');
        }
        return new DecodedImage($this->bounds->width, $this->bounds->height, $planes, $color, $this->bounds->x0, $this->bounds->y0);
    }
    private function markerCode(int $marker): void
    {
        if ($marker < 0xff01 || $marker > 0xfffe) {
            throw new MalformedImage('Invalid JPEG 2000 marker code.');
        }
    }
    private function marker(): void
    {
        $this->budget->work();
        if (++$this->markers > $this->budget->limits->maxSegments) {
            throw new ResourceLimit('JPEG 2000 marker budget exhausted.');
        }
    }
    private function size(Input $s): void
    {
        if ($this->components !== []) {
            throw new MalformedImage('Repeated SIZ marker.');
        }
        $capabilities = $s->u16();
        $this->capabilities = $capabilities;
        if (($capabilities & 0xc000) !== 0 && ($capabilities & ~0x830c) !== 0) {
            throw new UnsupportedFeature('This codestream uses JPEG 2000 extension capabilities.');
        }
        $x1 = $s->u32();
        $y1 = $s->u32();
        $x0 = $s->u32();
        $y0 = $s->u32();
        $this->tileWidth = $s->u32();
        $this->tileHeight = $s->u32();
        $this->tileX = $s->u32();
        $this->tileY = $s->u32();
        $count = $s->u16();
        if ($x1 <= $x0 || $y1 <= $y0 || $this->tileWidth === 0 || $this->tileHeight === 0 || $this->tileX > $x0 || $this->tileY > $y0 || $this->tileX + $this->tileWidth <= $x0 || $this->tileY + $this->tileHeight <= $y0) {
            throw new MalformedImage('Invalid image or tile grid.');
        }
        $this->budget->dimensions($x1 - $x0, $y1 - $y0, $count);
        $this->bounds = new Rect($x0, $y0, $x1, $y1);
        $this->columns = Rect::ceil($x1 - $this->tileX, $this->tileWidth);
        $this->rows = Rect::ceil($y1 - $this->tileY, $this->tileHeight);
        if ($this->columns > $this->budget->limits->maxTiles || $this->rows > intdiv($this->budget->limits->maxTiles, $this->columns)) {
            throw new ResourceLimit('JPEG 2000 tile budget exhausted.');
        }
        for ($c = 0;$c < $count;++$c) {
            $v = $s->u8();
            $precision = ($v & 127) + 1;
            $dx = $s->u8();
            $dy = $s->u8();
            if ($precision > 38 || $dx === 0 || $dy === 0) {
                throw new MalformedImage('Invalid component precision or sampling.');
            }
            $bounds = new Rect(Rect::ceil($x0, $dx), Rect::ceil($y0, $dy), Rect::ceil($x1, $dx), Rect::ceil($y1, $dy));
            $this->budget->dimensions($bounds->width, $bounds->height, 1);
            $this->components[] = new Component($precision, ($v & 128) !== 0, $dx, $dy, $bounds);
        }
    }
    private function componentIndex(Input $s): int
    {
        $c = count($this->components) < 257 ? $s->u8() : $s->u16();
        if ($c >= count($this->components)) {
            throw new MalformedImage('Invalid component index.');
        }
        return $c;
    }
    private function header(int $marker, Input $s, Header $h, bool $tile): void
    {
        if ($this->components === []) {
            throw new MalformedImage('SIZ must precede coding parameters.');
        }
        switch ($marker) {
            case 0xff52:$flags = $s->u8();
                if (($flags & ~7) !== 0) {
                    throw new MalformedImage('Reserved coding flags.');
                }
                $h->progression = $s->u8();
                $h->layers = $s->u16();
                $mct = $s->u8();
                if ($h->progression > 4 || $h->layers === 0 || ($mct > 1 && ($mct !== 2 || ($this->capabilities & 256) === 0))) {
                    throw new MalformedImage('Invalid progression, layers or component transform.');
                }
                $h->mct = $mct === 1;
                $h->arrayMct = $mct === 2;
                $h->sop = ($flags & 2) !== 0;
                $h->eph = ($flags & 4) !== 0;
                $h->coding = CodingStyle::read($s, $flags);
                break;
            case 0xff53:$c = $this->componentIndex($s);
                $flags = $s->u8();
                if (($flags & ~1) !== 0) {
                    throw new MalformedImage('Reserved component coding flags.');
                }
                $h->componentCoding[$c] = CodingStyle::read($s, $flags);
                break;
            case 0xff5c:$h->quantization = Quantization::read($s);
                break;
            case 0xff5d:$c = $this->componentIndex($s);
                $h->componentQuantization[$c] = Quantization::read($s);
                break;
            case 0xff5e:$c = $this->componentIndex($s);
                if ($s->u8() !== 0) {
                    throw new MalformedImage('Reserved ROI style.');
                }
                $h->roi[$c] = $s->u8();
                break;
            case 0xff5f:while ($s->remaining() > 0) {
                $r0 = $s->u8();
                $c0 = $this->componentIndex($s);
                $l1 = $s->u16();
                $r1 = $s->u8();
                $c1 = count($this->components) < 257 ? $s->u8() : $s->u16();
                if ($c1 === 0 && count($this->components) === 256) {
                    $c1 = 256;
                }
                $order = $s->u8();
                if ($r0 >= $r1 || $r1 > 33 || $c0 >= $c1 || $c1 > count($this->components) || $l1 === 0 || $order > 4) {
                    throw new MalformedImage('Invalid progression volume.');
                }
                $h->progressions[] = [$r0,$c0,$l1,$r1,$c1,$order];
            }
                break;
            case 0xff74:case 0xff75:case 0xff76:case 0xff77:case 0xff78:
                $required = $marker === 0xff76 ? 512 : 256;
                if (($this->capabilities & $required) === 0) {
                    throw new MalformedImage('Extension marker without its SIZ capability.');
                }
                $h->extension->read($marker, $s, $this->budget, $tile);
                break;
            case 0xff55:case 0xff57:case 0xff58:case 0xff64:$s->skip($s->remaining());
                break;
            case 0xff4f:case 0xff51:case 0xff60:case 0xff61:case 0xff90:case 0xff91:case 0xff92:case 0xff93:case 0xffd9:
                throw new MalformedImage('JPEG 2000 marker is not allowed in this header.');
            default:
                // T.800 A.1 requires length-delimited unknown segments to be discarded.
                $s->skip($s->remaining());
        }
    }
    /** @param array<int,string> $parts */
    private function packed(Input $s, array &$parts): void
    {
        $index = $s->u8();
        if (isset($parts[$index])) {
            throw new MalformedImage('Repeated packed-header index.');
        }
        $this->budget->reserve($s->remaining());
        $parts[$index] = $s->take($s->remaining());
    }
    /** @param array<int,string> $parts */
    private function join(array $parts): string
    {
        ksort($parts);
        if (array_keys($parts) !== range(0, count($parts) - 1)) {
            throw new MalformedImage('Missing packed-header segment.');
        }
        $size = array_sum(array_map(strlen(...), $parts));
        $this->budget->reserve($size);
        return implode('', $parts);
    }
    private function preparePacked(): void
    {
        if ($this->packedPrepared) {
            return;
        }
        $this->packedPrepared = true;
        if ($this->ppm === []) {
            return;
        }
        $s = new Input($this->join($this->ppm));
        while ($s->remaining() > 0) {
            $length = $s->u32();
            $this->budget->reserve($length);
            $this->packedHeaders[] = $s->take($length);
        }
    }
    private function tilePart(Input $input, int $start): void
    {
        if ($this->components === [] || $this->main->coding === null || $this->main->quantization === null) {
            throw new MalformedImage('Incomplete main header.');
        }
        if ($input->u16() !== 10) {
            throw new MalformedImage('Invalid SOT length.');
        }
        $index = $input->u16();
        $length = $input->u32();
        $part = $input->u8();
        $count = $input->u8();
        if ($index >= $this->columns * $this->rows || ($length !== 0 && $length < 14)) {
            throw new MalformedImage('Invalid tile part.');
        }
        $end = $length === 0 ? $input->end - 2 : $start + $length;
        if ($end > $input->end || $end < $input->position) {
            throw new MalformedImage('Invalid tile-part boundary.');
        }
        if (!isset($this->tiles[$index])) {
            $x = $this->tileX + ($index % $this->columns) * $this->tileWidth;
            $y = $this->tileY + intdiv($index, $this->columns) * $this->tileHeight;
            $this->tiles[$index] = new Tile(new Rect(max($x, $this->bounds->x0), max($y, $this->bounds->y0), min($x + $this->tileWidth, $this->bounds->x1), min($y + $this->tileHeight, $this->bounds->y1)), clone $this->main);
        }
        $tile = $this->tiles[$index];
        if ($part !== $tile->nextPart || ($count !== 0 && ($part >= $count || ($tile->declaredParts !== 0 && $tile->declaredParts !== $count)))) {
            throw new MalformedImage('Inconsistent tile-part sequence.');
        }
        $tile->nextPart++;
        if ($count !== 0) {
            $tile->declaredParts = $count;
        }
        $ppt = [];
        $seenPoc = false;
        $updated = false;
        $tileCoding = false;
        $tileQuantization = false;
        $tileNonlinear = false;
        $inheritedNonlinear = $tile->header->extension->nonlinear;
        $inheritedCoding = $tile->header->componentCoding;
        $inheritedQuantization = $tile->header->componentQuantization;
        if ($part === 0) {
            $tile->header->componentCoding = [];
            $tile->header->componentQuantization = [];
            $tile->header->extension->nonlinear = [];
        }
        while (true) {
            $this->marker();
            $marker = $input->u16();
            $this->markerCode($marker);
            if ($marker >= 0xff30 && $marker <= 0xff3f) {
                continue;
            }
            if ($marker === 0xff93) {
                break;
            }
            $size = $input->u16();
            if ($size < 2 || $input->position + $size - 2 > $end) {
                throw new MalformedImage('Invalid tile header boundary.');
            }
            $s = $input->view($size - 2);
            if ($marker === 0xff61) {
                $this->packed($s, $ppt);
            } else {
                if ($part !== 0 && in_array($marker, [0xff52,0xff53,0xff5c,0xff5d,0xff5e,0xff74,0xff75,0xff76,0xff77,0xff78], true)) {
                    throw new MalformedImage('Coding parameters changed after the first tile part.');
                }
                if ($marker === 0xff5f) {
                    if (!$seenPoc && $part === 0) {
                        $tile->header->progressions = [];
                    }
                    $seenPoc = true;
                    $updated = true;
                }
                $tileCoding = $tileCoding || $marker === 0xff52;
                $tileQuantization = $tileQuantization || $marker === 0xff5c;
                $tileNonlinear = $tileNonlinear || ($marker === 0xff76 && substr($s->bytes, $s->position, 2) === "\xff\xff");
                $this->header($marker, $s, $tile->header, true);
            }
            $s->done();
        }
        if ($part === 0) {
            if (!$tileNonlinear) {
                $tile->header->extension->nonlinear += $inheritedNonlinear;
            }
            if (!$tileCoding) {
                $tile->header->componentCoding += $inheritedCoding;
            }
            if (!$tileQuantization) {
                $tile->header->componentQuantization += $inheritedQuantization;
            }
        }
        $geometry = new TileGeometry($this->budget);
        if (!$tile->initialized) {
            $geometry->initialize($tile, $this->components);
        } elseif ($updated) {
            $geometry->packets($tile);
        }
        $this->preparePacked();
        $header = null;
        if ($this->ppm !== []) {
            if ($ppt !== []) {
                throw new MalformedImage('PPM and PPT cannot both provide packet headers.');
            }
            $header = new Input($this->packedHeaders[$this->packedIndex++] ?? throw new MalformedImage('Missing packed tile-part header.'));
        } elseif ($ppt !== []) {
            $header = new Input($this->join($ppt));
        }
        $body = $input->view($end - $input->position);
        (new PacketReader($this->budget))->read($tile, $body, $header);
    }
    /** @param array<int,array<int,int|float>> $samples */
    private function transform(Tile $tile, array &$samples): void
    {
        if (count($tile->components) < 3) {
            throw new MalformedImage('A component transform requires three components.');
        }
        $base = $tile->components[0];
        foreach (array_slice($tile->components, 1, 2) as $c) {
            if ($c->bounds != $base->bounds || $c->definition->precision !== $base->definition->precision || $c->coding->reversible !== $base->coding->reversible) {
                throw new MalformedImage('Component transform inputs have incompatible geometry or precision.');
            }
        }
        foreach ($samples[0] as $i => $y) {
            $this->budget->work();
            $u = $samples[1][$i];
            $v = $samples[2][$i];
            if ($base->coding->reversible) {
                $g = (int)$y - (((int)$u + (int)$v) >> 2);
                $samples[0][$i] = $g + $v;
                $samples[1][$i] = $g;
                $samples[2][$i] = $g + $u;
            } else {
                $samples[0][$i] = $y + 1.402 * $v;
                $samples[1][$i] = $y - 0.34413 * $u - 0.71414 * $v;
                $samples[2][$i] = $y + 1.772 * $u;
            }
        }
    }
}
