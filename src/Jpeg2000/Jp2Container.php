<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\AlphaType;
use PDFToolkit\Codecs\ChannelDefinition;
use PDFToolkit\Codecs\ColorInformation;
use PDFToolkit\Codecs\ColorSpecification;
use PDFToolkit\Codecs\ComponentPlane;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\DecodedImage;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;

/** JP2 and the first JPX compositing layer, with in-memory fragment resolution only. */
final class Jp2Container
{
    private Boxes $boxes;
    private ContainerMetadata $metadata;
    private bool $jpx = false;
    private bool $header = false;
    private ?string $codestream = null;
    private bool $firstStreamHeader = false;
    private bool $firstLayerHeader = false;
    public function __construct(private readonly string $bytes, private readonly DecodeBudget $budget)
    {
        $this->boxes = new Boxes($budget);
        $this->metadata = new ContainerMetadata();
    }
    public function decode(): DecodedImage
    {
        $input = new Input($this->bytes);
        $signature = $this->boxes->next($input, 0);
        if ($signature->type !== "jP  " || $signature->contents->take(4) !== "\r\n\x87\n") {
            throw new MalformedImage('Invalid JPEG 2000 file signature.');
        }
        $signature->contents->done();
        $type = $this->boxes->next($input, 0);
        if ($type->type !== 'ftyp') {
            throw new MalformedImage('Missing JPEG 2000 file type.');
        }
        $brand = $type->contents->take(4);
        $type->contents->u32();
        $compatible = [];
        while ($type->contents->remaining() > 0) {
            $compatible[] = $type->contents->take(4);
        }
        $this->jpx = $brand === 'jpx ';
        if (!in_array('jp2 ', $compatible, true) && !in_array('jpxb', $compatible, true)) {
            throw new UnsupportedFeature('The JPEG 2000 file does not declare JP2 or JPX baseline compatibility.');
        }
        if ($this->jpx) {
            $requirements = $this->boxes->next($input, 0);
            if ($requirements->type !== 'rreq') {
                throw new MalformedImage('JPX reader requirements must follow the file type.');
            }
            $this->requirements($requirements->contents);
        }
        while ($input->remaining() > 0) {
            $box = $this->boxes->next($input, 0);
            $s = $box->contents;
            switch ($box->type) {
                case 'jp2h':if ($this->header || $this->codestream !== null || $this->firstLayerHeader || $this->firstStreamHeader) {
                    throw new MalformedImage('Invalid JP2 header placement.');
                }
                    $this->header = true;
                    $this->children($s, 1);
                    break;
                case 'jpch':if (!$this->header) {
                    throw new MalformedImage('Codestream header precedes the JP2 header.');
                }
                    if (!$this->firstStreamHeader) {
                        $this->overrides($s, false);
                        $this->firstStreamHeader = true;
                    }
                    break;
                case 'jplh':if (!$this->header) {
                    throw new MalformedImage('Layer header precedes the JP2 header.');
                }
                    if (!$this->firstLayerHeader) {
                        $this->overrides($s, true);
                        $this->firstLayerHeader = true;
                    }
                    break;
                case 'jp2c':if (!$this->header) {
                    throw new MalformedImage('Codestream precedes the JP2 header.');
                }
                    if ($this->codestream === null) {
                        $this->budget->reserve($s->remaining());
                        $this->codestream = $s->take($s->remaining());
                    }
                    break;
                case 'ftbl':if (!$this->header) {
                    throw new MalformedImage('Fragment table precedes the JP2 header.');
                }
                    if ($this->codestream === null) {
                        $fragment = $this->boxes->next($s, 1);
                        if ($fragment->type !== 'flst') {
                            throw new MalformedImage('Missing fragment list.');
                        }
                        $this->codestream = $this->fragments($fragment->contents);
                        $s->done();
                    }
                    break;
                case 'mdat':break;
                case 'cref':$this->reference($s, 1);
                    break;
                case 'rreq':case 'jP  ':case 'ftyp':throw new MalformedImage('Repeated JPEG 2000 file signature or type.');
                default:$this->boxes->metadata($s->remaining());
                    break;
            }
        }
        if ($this->codestream === null || $this->metadata->image === null) {
            throw new MalformedImage('Missing JPEG 2000 image header or codestream.');
        }
        $image = (new Codestream($this->budget))->decode($this->codestream);
        return $this->map($image);
    }
    /** Header boxes replace individual inherited fields, independently of physical order. */
    private function overrides(Input $input, bool $layer): void
    {
        $inherited = $this->metadata;
        $specific = new ContainerMetadata();
        $this->metadata = $specific;
        $this->children($input, 1);
        $this->metadata = $inherited;
        if ($layer) {
            if ($specific->colors !== []) {
                $inherited->colors = $specific->colors;
            }
            if ($specific->opacity !== null) {
                if ($specific->channels !== []) {
                    throw new MalformedImage('A layer cannot contain both opacity and channel definitions.');
                }
                $inherited->opacity = $specific->opacity;
                $inherited->channels = [];
            } elseif ($specific->channels !== []) {
                $inherited->channels = $specific->channels;
            }
        } else {
            $inherited->image = $specific->image ?? $inherited->image;
            $inherited->depths = $specific->depths ?? $inherited->depths;
            if ($specific->palette !== []) {
                $inherited->palette = $specific->palette;
                $inherited->paletteDepths = $specific->paletteDepths;
            }
            if ($specific->mapping !== []) {
                $inherited->mapping = $specific->mapping;
            }
        }
    }
    private function requirements(Input $s): void
    {
        $this->boxes->metadata($s->remaining());
        $maskBytes = $s->u8();
        if (!in_array($maskBytes, [1, 2, 4, 8], true)) {
            throw new MalformedImage('Invalid JPX reader-requirements mask length.');
        }
        $s->skip(2 * $maskBytes);
        $standard = $s->u16();
        $s->skip($standard * (2 + $maskBytes));
        $vendor = $s->u16();
        $s->skip($vendor * (16 + $maskBytes));
        $s->done();
    }
    private function children(Input $input, int $depth): void
    {
        while ($input->remaining() > 0) {
            $box = $this->boxes->next($input, $depth);
            $this->field($box->type, $box->contents, $depth);
        }
    }
    private function field(string $type, Input $s, int $depth): void
    {
        if ($type === 'cgrp') {
            $this->metadata->colors = [];
            $this->children($s, $depth + 1);
            return;
        }
        if ($type === 'res ') {
            $this->children($s, $depth + 1);
            return;
        }
        if ($type === 'cref') {
            $this->reference($s, $depth + 1);
            return;
        }
        $this->boxes->metadata($s->remaining());
        switch ($type) {
            case 'ihdr':$height = $s->u32();
                $width = $s->u32();
                $components = $s->u16();
                $depth = $s->u8();
                $compression = $s->u8();
                $unknown = $s->u8();
                $ipr = $s->u8();
                $this->budget->dimensions($width, $height, $components);
                if ($compression !== 7) {
                    throw new UnsupportedFeature('The JPX codestream does not use JPEG 2000 compression.');
                }
                if ($unknown > 1 || $ipr > 1 || ($depth !== 255 && ($depth & 127) > 37)) {
                    throw new MalformedImage('Invalid JP2 image header.');
                }
                $this->metadata->image = [$width,$height,$components,$depth];
                break;
            case 'bpcc':$this->metadata->depths = $s->take($s->remaining());
                break;
            case 'colr':$this->color($s);
                break;
            case 'pclr':$this->palette($s);
                break;
            case 'cmap':if ($this->metadata->mapping !== []) {
                throw new MalformedImage('Repeated component mapping.');
            }
                while ($s->remaining() > 0) {
                    if (count($this->metadata->mapping) >= $this->budget->limits->maxComponents) {
                        throw new ResourceLimit('Mapped channel budget exhausted.');
                    }
                    $this->budget->reserve(128);
                    $this->metadata->mapping[] = [$s->u16(),$s->u8(),$s->u8()];
                }
                break;
            case 'cdef':if ($this->metadata->channels !== []) {
                throw new MalformedImage('Repeated channel definitions.');
            }
                $count = $s->u16();
                if ($count === 0) {
                    throw new MalformedImage('Empty channel definition box.');
                }
                $this->budget->reserve($count * 192);
                for ($i = 0;$i < $count;++$i) {
                    $this->metadata->channels[] = [$s->u16(),$s->u16(),$s->u16()];
                }
                break;
            case 'opct':if ($this->metadata->opacity !== null) {
                throw new MalformedImage('Repeated opacity box.');
            }
                $this->metadata->opacity = $s->take($s->remaining());
                break;
            case 'creg':$dx = $s->u16();
                $dy = $s->u16();
                $stream = $s->u16();
                $sx = $s->u8();
                $sy = $s->u8();
                $ox = $s->u8();
                $oy = $s->u8();
                if ($dx === 0 || $dy === 0 || $sx === 0 || $sy === 0) {
                    throw new MalformedImage('Invalid zero registration interval.');
                }
                if ($stream !== 0 || $dx !== $sx || $dy !== $sy || $ox !== 0 || $oy !== 0) {
                    throw new UnsupportedFeature('JPX layer registration requires a composition engine.');
                }
                break;
            default:$s->skip($s->remaining());
                break;
        }
        $s->done();
    }
    private function color(Input $s): void
    {
        $method = $s->u8();
        $precedence = $s->u8();
        if ($precedence >= 128) {
            $precedence -= 256;
        }
        $approx = $s->u8();
        $data = $s->take($s->remaining());
        $input = new Input($data);
        $enum = null;
        $icc = null;
        $parameters = [];
        if ($method === 1) {
            $enum = $input->u32();
            if ($input->remaining() > 0) {
                $expected = match($enum) {
                    14 => 28,19 => 24,default => 0
                }
                ;
                if ($input->remaining() !== $expected) {
                    throw new MalformedImage('Invalid enumerated colour parameters.');
                }
                while ($input->remaining() > 0) {
                    $parameters[] = $input->u32();
                }
            }
        } elseif ($method === 2 || $method === 3) {
            if (strlen($data) < 128 || substr($data, 36, 4) !== 'acsp' || (new Input($data))->u32() !== strlen($data)) {
                throw new MalformedImage('Invalid embedded ICC profile.');
            }
            $icc = $data;
        } elseif ($method === 4 && strlen($data) < 16) {
            throw new MalformedImage('Truncated vendor colour identifier.');
        }
        if (($this->jpx && ($approx < 1 || $approx > 4)) || (!$this->jpx && ($approx !== 0 || $precedence !== 0))) {
            throw new MalformedImage('Invalid colour specification precedence or approximation.');
        }
        if ($data === '') {
            throw new MalformedImage('Empty colour specification.');
        }
        $this->metadata->colors[] = new ColorSpecification($method, $precedence, $approx, $data, $enum, $icc, $parameters);
    }
    private function palette(Input $s): void
    {
        if ($this->metadata->palette !== []) {
            throw new MalformedImage('Repeated palette.');
        }
        $entries = $s->u16();
        $columns = $s->u8();
        if ($entries === 0 || $columns === 0 || $columns > $this->budget->limits->maxComponents) {
            throw new MalformedImage('Invalid palette dimensions.');
        }
        $this->budget->reserve($entries * $columns * 32);
        for ($c = 0;$c < $columns;++$c) {
            $v = $s->u8();
            $precision = ($v & 127) + 1;
            if ($precision > 38) {
                throw new MalformedImage('Invalid palette precision.');
            }
            $this->metadata->paletteDepths[] = [$precision,($v & 128) !== 0];
        }
        for ($i = 0;$i < $entries;++$i) {
            $row = [];
            foreach ($this->metadata->paletteDepths as [$bits,$signed]) {
                $value = 0;
                for ($b = 0;$b < intdiv($bits + 7, 8);++$b) {
                    $value = ($value << 8) | $s->u8();
                }
                $mask = (1 << $bits) - 1;
                $value &= $mask;
                if ($signed && ($value & (1 << ($bits - 1))) !== 0) {
                    $value -= 1 << $bits;
                }
                $row[] = $value;
            }
            $this->metadata->palette[] = $row;
        }
    }
    private function fragments(Input $s): string
    {
        $count = $s->u16();
        if ($count === 0) {
            throw new MalformedImage('Empty fragment list.');
        }
        $chunks = [];
        $previous = 0;
        for ($i = 0;$i < $count;++$i) {
            $high = $s->u32();
            $offset = $s->u32();
            $length = $s->u32();
            $reference = $s->u16();
            if ($reference !== 0) {
                throw new UnsupportedFeature('External JPX fragments require an explicit source capability.');
            }
            if ($high !== 0 || $offset < $previous || $offset < 12 || $offset > strlen($this->bytes) || $length > strlen($this->bytes) - $offset) {
                throw new MalformedImage('Invalid internal JPX fragment boundary or order.');
            }
            $this->budget->reserve($length * 2);
            $chunks[] = substr($this->bytes, $offset, $length);
            $previous = $offset + $length;
        }
        $s->done();
        return implode('', $chunks);
    }
    private function reference(Input $s, int $depth): void
    {
        $type = $s->take(4);
        if (in_array($type, ['cref','jp2c','ftbl','jP  ','ftyp'], true)) {
            throw new MalformedImage('Invalid cross-reference target type.');
        }
        $box = $this->boxes->next($s, $depth);
        if ($box->type !== 'flst') {
            throw new MalformedImage('Missing cross-reference fragment list.');
        }
        $data = $this->fragments($box->contents);
        $s->done();
        $contents = new Input($data);
        if (in_array($type, ['jp2h','jpch','jplh'], true)) {
            $this->children($contents, $depth + 1);
        } else {
            $this->field($type, $contents, $depth + 1);
        }
    }
    private function map(DecodedImage $image): DecodedImage
    {
        [$width,$height,$count,$depth] = $this->metadata->image ?? throw new MalformedImage('Missing image header.');
        if ($image->width !== $width || $image->height !== $height || count($image->components) !== $count) {
            throw new MalformedImage('Image header disagrees with codestream dimensions.');
        }
        if ($depth === 255 && strlen($this->metadata->depths ?? '') !== $count) {
            throw new MalformedImage('Invalid per-component depth box.');
        }
        foreach ($image->components as $i => $p) {
            $expected = $depth === 255 ? ord(($this->metadata->depths ?? '')[$i]) : $depth;
            if (($expected & 127) + 1 !== $p->precision || (($expected & 128) !== 0) !== $p->signed) {
                throw new MalformedImage('Image header disagrees with codestream precision.');
            }
        }
        $planes = $image->components;
        if ($this->metadata->mapping !== []) {
            $planes = [];
            foreach ($this->metadata->mapping as [$component,$type,$column]) {
                $source = $image->components[$component] ?? throw new MalformedImage('Invalid mapped component.');
                if ($type === 0) {
                    if ($column !== 0) {
                        throw new MalformedImage('A direct component mapping requires column zero.');
                    }
                    $planes[] = $source;
                } elseif ($type === 1) {
                    [$bits,$signed] = $this->metadata->paletteDepths[$column] ?? throw new MalformedImage('Invalid palette column.');
                    $this->budget->reserve($source->width * $source->height * 32);
                    $values = [];
                    for ($y = 0;$y < $source->height;++$y) {
                        for ($x = 0;$x < $source->width;++$x) {
                            $this->budget->work();
                            $index = max(0, min(count($this->metadata->palette) - 1, $source->sample($x, $y)));
                            $values[] = $this->metadata->palette[$index][$column] - ($signed ? 0 : 1 << ($bits - 1));
                        }
                    }
                    $definition = new Component($bits, $signed, $source->separationX, $source->separationY, new Rect($source->originX, $source->originY, $source->originX + $source->width, $source->originY + $source->height));
                    $planes[] = (new PlaneWriter($this->budget))->write($definition, $values);
                } else {
                    throw new MalformedImage('Reserved component mapping type.');
                }
            }
        } elseif ($this->metadata->palette !== []) {
            throw new MalformedImage('Palette without component mapping.');
        }
        $this->budget->dimensions($width, $height, count($planes));
        $definitions = $this->metadata->channels;
        $chromaKey = [];
        if ($this->metadata->opacity !== null) {
            if ($definitions !== []) {
                throw new MalformedImage('Opacity and channel-definition boxes conflict.');
            }
            $op = new Input($this->metadata->opacity);
            $type = $op->u8();
            if ($type < 2) {
                for ($i = 0;$i < count($planes) - 1;++$i) {
                    $definitions[] = [$i,0,$i + 1];
                }
                $definitions[] = [count($planes) - 1,$type + 1,0];
            } elseif ($type === 2) {
                $n = $op->u8();
                if ($n !== count($planes)) {
                    throw new MalformedImage('Chroma-key channel count disagrees.');
                }
                foreach ($planes as $p) {
                    $value = 0;
                    for ($i = 0; $i < intdiv($p->precision + 7, 8); ++$i) {
                        $value = ($value << 8) | $op->u8();
                    }
                    $value &= (1 << $p->precision) - 1;
                    if ($p->signed && ($value & (1 << ($p->precision - 1))) !== 0) {
                        $value -= 1 << $p->precision;
                    }
                    $chromaKey[] = $value;
                }
            } else {
                throw new MalformedImage('Reserved opacity type.');
            }
            $op->done();
        }
        $order = range(0, count($planes) - 1);
        $associations = [];
        $alpha = [];
        foreach ($definitions as [$c,$type,$association]) {
            if (!isset($planes[$c]) || !in_array($type, [0,1,2,65535], true)) {
                throw new MalformedImage('Invalid channel definition.');
            }
            if ($type === 0 && $association > 0 && $association !== 65535) {
                if (isset($associations[$association]) && $associations[$association] !== $c) {
                    throw new MalformedImage('Conflicting colour channel associations.');
                }
                $associations[$association] = $c;
            } elseif ($type === 1 || $type === 2) {
                $new = $type === 1 ? AlphaType::Unassociated : AlphaType::Associated;
                if (isset($alpha[$c]) && $alpha[$c] !== $new) {
                    throw new MalformedImage('Conflicting alpha channel types.');
                }
                $alpha[$c] = $new;
            }
        }
        if ($associations !== []) {
            ksort($associations);
            $order = array_values(array_unique([...array_values($associations),...$order]));
        }
        $output = [];
        $mapping = [];
        foreach ($order as $out => $original) {
            $p = $planes[$original];
            $mapping[$original] = $out;
            $output[] = new ComponentPlane($p->width, $p->height, $p->precision, $p->signed, $p->bytes, $p->separationX, $p->separationY, $p->originX, $p->originY, $alpha[$original] ?? AlphaType::None);
        }
        $channels = [];
        foreach ($definitions as [$c,$type,$association]) {
            $channels[] = new ChannelDefinition($c, $type, $association, $mapping[$c]);
        }
        $colors = $this->metadata->colors;
        $supported = [];
        foreach ($colors as $i => $c) {
            if ($c->method === 1 || $c->iccProfile !== null) {
                $supported[] = $i;
            }
        }
        usort($supported, static fn (int $a, int $b): int => [-$colors[$a]->precedence,$colors[$a]->approximation,$a] <=> [-$colors[$b]->precedence,$colors[$b]->approximation,$b]);
        $selected = $supported[0] ?? null;
        $spec = $selected === null ? null : $colors[$selected];
        $space = $spec?->iccProfile !== null ? 'ICC' : match($spec?->enumeratedSpace) {
            0,15,17 => 'Gray',16,20,21 => 'RGB',12 => 'CMYK',1,3,4,9,18,22,23,24 => 'YCbCr',14 => 'Lab',default => 'Unknown'
        }
        ;
        $color = new ColorInformation($space, $spec?->enumeratedSpace, $spec?->iccProfile, $spec->parameters ?? [], $colors, $selected);
        try {
            return new DecodedImage($image->width, $image->height, $output, $color, $image->originX, $image->originY, $channels, $chromaKey);
        } catch (\InvalidArgumentException $error) {
            throw new MalformedImage($error->getMessage(), previous: $error);
        }
    }
}
