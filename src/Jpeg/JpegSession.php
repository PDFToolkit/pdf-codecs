<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\ColorInformation;
use PDFToolkit\Codecs\ComponentPlane;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\DecodedImage;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;

/** Marker parsing and one bounded image's state. @internal */
final class JpegSession
{
    private readonly JpegInput $input;
    private readonly DecodeBudget $budget;
    private int $width = 0;
    private int $height = 0;
    private int $maximumH = 1;
    private int $maximumV = 1;
    private bool $progressive = false;
    private bool $baseline = false;
    private int $restartInterval = 0;
    private readonly MarkerBudget $markers;
    private int $metadataBytes = 0;
    private ?int $adobeTransform = null;
    /** @var list<JpegComponent> */
    private array $components = [];
    /** @var array<int, list<int>> */
    private array $quantization = [];
    /** @var array<int, int> */
    private array $quantizationPrecision = [];
    /** @var array<int, HuffmanTable> */
    private array $huffman = [];
    /** @var array<int, string> */
    private array $icc = [];
    private ?int $iccCount = null;

    public function __construct(private readonly DecodeRequest $request, DecodeLimits $limits)
    {
        $this->budget = new DecodeBudget($limits);
        $this->budget->input($request);
        $this->budget->reserve(8192);
        $this->input = new JpegInput($request->bytes, $this->budget);
        $this->markers = new MarkerBudget($this->budget);
        $this->markers->consume();
    }

    public function decode(): DecodedImage
    {
        if ($this->input->word() !== 0xffd8) {
            throw new MalformedImage('JPEG input must start with SOI.');
        }
        while (true) {
            $this->markers->consume();
            $this->budget->work();
            $marker = $this->input->marker();
            if ($marker === 0xd9) {
                if ($this->components === []) {
                    throw new MalformedImage('JPEG has no frame.');
                }
                foreach ($this->components as $component) {
                    if ($component->approximation[0] < 0) {
                        throw new MalformedImage('JPEG component has no initial DC scan.');
                    }
                }
                return $this->image();
            }
            if ($marker === 0xd8 || ($marker >= 0xd0 && $marker <= 0xd7)) {
                throw new MalformedImage('Unexpected standalone JPEG marker.');
            }
            if ($marker === 0x01 || $marker === 0xcc || $marker === 0xdc || $marker === 0xde || $marker === 0xdf
                || ($marker >= 0xc0 && $marker <= 0xcf && !in_array($marker, [0xc0, 0xc1, 0xc2, 0xc4], true))) {
                throw new UnsupportedFeature('JPEG arithmetic, lossless, hierarchical or DNL processes are outside PDF eight-bit DCT decoding.');
            }
            $end = $this->input->segmentEnd();
            if (in_array($marker, [0xc0, 0xc1, 0xc2], true)) {
                $this->frame($marker, $end);
            } elseif ($marker === 0xdb) {
                $this->quantizers($end);
            } elseif ($marker === 0xc4) {
                $this->huffmanTables($end);
            } elseif ($marker === 0xdd) {
                $this->restartInterval = $this->input->word();
            } elseif ($marker === 0xda) {
                $this->scan($end);
                continue;
            } elseif (($marker >= 0xe0 && $marker <= 0xef) || $marker === 0xfe) {
                $this->metadata($marker, $end);
            } else {
                throw new UnsupportedFeature(sprintf('Unsupported JPEG marker FF%02X.', $marker));
            }
            $this->input->finish($end);
        }
    }

    private function frame(int $marker, int $end): void
    {
        if ($this->components !== []) {
            throw new UnsupportedFeature('Multiple JPEG frames are not supported by PDF DCTDecode.');
        }
        $precision = $this->input->byte();
        $this->height = $this->input->word();
        $this->width = $this->input->word();
        $count = $this->input->byte();
        if ($precision !== 8) {
            throw new UnsupportedFeature('PDF DCTDecode requires eight-bit JPEG samples.');
        }
        if ($this->height === 0) {
            throw new UnsupportedFeature('DNL-dependent JPEG height is outside the PDF DCT profile.');
        }
        if ($this->width === 0 || $count < 1 || $count > 4 || $end - $this->input->position !== $count * 3) {
            throw new MalformedImage('Invalid PDF JPEG frame geometry or component count.');
        }
        $this->budget->dimensions($this->width, $this->height, $count);
        $this->budget->output($this->width * $this->height * $count);
        $this->progressive = $marker === 0xc2;
        $this->baseline = $marker === 0xc0;
        $definitions = [];
        for ($i = 0; $i < $count; ++$i) {
            $id = $this->input->byte();
            $sampling = $this->input->byte();
            $h = $sampling >> 4;
            $v = $sampling & 15;
            $q = $this->input->byte();
            if (isset($definitions[$id]) || $h < 1 || $h > 4 || $v < 1 || $v > 4 || $q > 3) {
                throw new MalformedImage('Invalid JPEG component identifier, sampling factor or quantizer.');
            }
            $definitions[$id] = [$h, $v, $q];
            $this->maximumH = max($this->maximumH, $h);
            $this->maximumV = max($this->maximumV, $v);
        }
        foreach ($definitions as $id => [$h, $v, $q]) {
            $this->components[] = new JpegComponent($id, $h, $v, $q, $this->width, $this->height, $this->maximumH, $this->maximumV, $this->budget);
        }
    }

    private function quantizers(int $end): void
    {
        if ($this->input->position === $end) {
            throw new MalformedImage('Empty JPEG quantization segment.');
        }
        while ($this->input->position < $end) {
            $selector = $this->input->byte();
            $precision = $selector >> 4;
            $id = $selector & 15;
            if ($precision > 1 || $id > 3 || $end - $this->input->position < 64 * ($precision + 1)) {
                throw new MalformedImage('Invalid JPEG quantization table.');
            }
            $this->budget->reserve(8192);
            $this->budget->work(64);
            $table = array_fill(0, 64, 0);
            for ($i = 0; $i < 64; ++$i) {
                $value = $precision === 0 ? $this->input->byte() : $this->input->word();
                if ($value === 0) {
                    throw new MalformedImage('JPEG quantization values cannot be zero.');
                }
                $table[JpegScan::ZIGZAG[$i]] = $value;
            }
            $this->quantization[$id] = $table;
            $this->quantizationPrecision[$id] = $precision;
        }
    }

    private function huffmanTables(int $end): void
    {
        if ($this->input->position === $end) {
            throw new MalformedImage('Empty JPEG Huffman segment.');
        }
        while ($this->input->position < $end) {
            if ($end - $this->input->position < 17) {
                throw new MalformedImage('Truncated JPEG Huffman definition.');
            }
            $selector = $this->input->byte();
            if (($selector >> 4) > 1 || ($selector & 15) > 3) {
                throw new MalformedImage('Invalid JPEG Huffman selector.');
            }
            $lengths = $values = [];
            $count = 0;
            for ($i = 0; $i < 16; ++$i) {
                $lengths[] = $length = $this->input->byte();
                $count += $length;
            }
            if ($count > 256 || $count > $end - $this->input->position) {
                throw new MalformedImage('Invalid JPEG Huffman symbol count.');
            }
            $this->budget->reserve(4096 + $count * 64);
            $this->budget->work($count);
            for ($i = 0; $i < $count; ++$i) {
                $values[] = $this->input->byte();
            }
            $this->huffman[$selector] = new HuffmanTable($lengths, $values, $this->budget);
        }
    }

    private function scan(int $end): void
    {
        $count = $this->input->byte();
        if ($count < 1 || $count > count($this->components) || $end - $this->input->position !== $count * 2 + 3) {
            throw new MalformedImage('Invalid JPEG scan component count or length.');
        }
        $this->budget->reserve(4096 + $count * 512);
        $selected = [];
        $seen = [];
        $blocks = 0;
        for ($i = 0; $i < $count; ++$i) {
            $id = $this->input->byte();
            $selector = $this->input->byte();
            if (isset($seen[$id]) || ($selector >> 4) > ($this->baseline ? 1 : 3) || ($selector & 15) > ($this->baseline ? 1 : 3)) {
                throw new MalformedImage('Invalid or duplicate JPEG scan component selector.');
            }
            $component = $this->component($id);
            $seen[$id] = true;
            $selected[] = $component;
            $blocks += $component->horizontal * $component->vertical;
            $component->dc = $this->huffman[$selector >> 4] ?? null;
            $component->ac = $this->huffman[0x10 | ($selector & 15)] ?? null;
            if (!isset($this->quantization[$component->quantizationId])) {
                throw new MalformedImage('JPEG scan references an undefined quantization table.');
            }
            if ($this->baseline && $this->quantizationPrecision[$component->quantizationId] !== 0) {
                throw new MalformedImage('Baseline JPEG requires eight-bit quantization tables.');
            }
            $component->quantization ??= $this->quantization[$component->quantizationId];
        }
        if ($count > 1 && $blocks > 10) {
            throw new MalformedImage('Interleaved JPEG scan has more than ten blocks per MCU.');
        }
        $start = $this->input->byte();
        $finish = $this->input->byte();
        $approximation = $this->input->byte();
        $previous = $approximation >> 4;
        $successive = $approximation & 15;
        $this->input->finish($end);
        if (!$this->progressive) {
            if ($start !== 0 || $finish !== 63 || $approximation !== 0) {
                throw new MalformedImage('Invalid sequential JPEG scan parameters.');
            }
        } elseif ($start > $finish || $finish > 63 || ($start === 0 && $finish !== 0)
            || ($start > 0 && $count !== 1) || $previous > 13 || $successive > 13 || ($previous > 0 && $previous !== $successive + 1)) {
            throw new MalformedImage('Invalid progressive JPEG scan parameters.');
        }
        foreach ($selected as $component) {
            if ($start > 0 && $component->approximation[0] < 0) {
                throw new MalformedImage('JPEG AC scan precedes the initial DC scan.');
            }
            for ($coefficient = $start; $coefficient <= $finish; ++$coefficient) {
                $expected = $previous === 0 ? -1 : $previous;
                if ($component->approximation[$coefficient] !== $expected) {
                    throw new MalformedImage('Duplicate or out-of-order JPEG coefficient scan.');
                }
                $component->approximation[$coefficient] = $successive;
            }
        }
        (new JpegScan($this->input, $this->budget, $this->markers, $this->progressive, $start, $finish, $previous, $successive))->decode(
            $selected,
            intdiv($this->width + 8 * $this->maximumH - 1, 8 * $this->maximumH),
            intdiv($this->height + 8 * $this->maximumV - 1, 8 * $this->maximumV),
            $this->restartInterval,
        );
    }

    private function component(int $id): JpegComponent
    {
        foreach ($this->components as $component) {
            if ($component->id === $id) {
                return $component;
            }
        }
        throw new MalformedImage('JPEG scan references an unknown component.');
    }

    private function metadata(int $marker, int $end): void
    {
        $length = $end - $this->input->position;
        if ($length > $this->budget->limits->maxMetadataBytes - $this->metadataBytes) {
            throw new ResourceLimit('JPEG metadata exceeds its cumulative byte budget.');
        }
        $this->metadataBytes += $length;
        $this->budget->reserve($length + 512);
        $this->budget->work($length);
        $bytes = $this->input->take($length);
        if ($marker === 0xee && str_starts_with($bytes, 'Adobe')) {
            // Encoders append application bytes after the transform; only a segment too short to hold it is invalid.
            if ($length < 12) {
                throw new MalformedImage('Invalid Adobe JPEG marker length.');
            }
            $transform = ord($bytes[11]);
            if ($transform > 2 || ($this->adobeTransform !== null && $this->adobeTransform !== $transform)) {
                throw new MalformedImage('Invalid or conflicting Adobe JPEG colour transform.');
            }
            $this->adobeTransform = $transform;
        }
        if ($marker === 0xe2 && str_starts_with($bytes, "ICC_PROFILE\0")) {
            if ($length < 14) {
                throw new MalformedImage('Truncated JPEG ICC chunk.');
            }
            $index = ord($bytes[12]);
            $count = ord($bytes[13]);
            if ($index === 0 || $index > $count || isset($this->icc[$index]) || ($this->iccCount !== null && $count !== $this->iccCount)) {
                throw new MalformedImage('Invalid, duplicate or inconsistent JPEG ICC chunk.');
            }
            $this->iccCount = $count;
            $this->budget->reserve($length - 14);
            $this->icc[$index] = substr($bytes, 14);
        }
    }

    private function image(): DecodedImage
    {
        $count = count($this->components);
        if (($this->adobeTransform === 1 && $count !== 3) || ($this->adobeTransform === 2 && $count !== 4)) {
            throw new MalformedImage('Adobe transform is inconsistent with the JPEG component count.');
        }
        $transform = $this->adobeTransform === null ? ($this->request->colorTransform ?? ($count === 3 ? 1 : 0)) : ($this->adobeTransform === 0 ? 0 : 1);
        $idct = new InverseTransform($this->budget);
        /** @var list<string> $planes */
        $planes = [];
        foreach ($this->components as $component) {
            $samples = $idct->samples($component);
            $this->budget->reserve($this->width * $this->height);
            $this->budget->work($this->width * $this->height);
            $plane = str_repeat("\0", $this->width * $this->height);
            for ($y = 0; $y < $this->height; ++$y) {
                $sourceY = intdiv($y * $component->vertical, $this->maximumV);
                for ($x = 0; $x < $this->width; ++$x) {
                    $plane[$y * $this->width + $x] = $samples[$sourceY * $component->width + intdiv($x * $component->horizontal, $this->maximumH)];
                }
            }
            $planes[] = $plane;
        }
        $space = $count === 1 ? 'Gray' : 'Unknown';
        if ($transform === 1 && ($count === 3 || $count === 4)) {
            $this->budget->work($this->width * $this->height * 3);
            // Mutating these component strings can separate copy-on-write storage.
            $this->budget->reserve($this->width * $this->height * 3);
            $first = $planes[0];
            $second = $planes[1] ?? throw new MalformedImage('Missing chroma component.');
            $third = $planes[2] ?? throw new MalformedImage('Missing chroma component.');
            for ($i = 0, $length = $this->width * $this->height; $i < $length; ++$i) {
                $y = ord($first[$i]);
                $cb = ord($second[$i]) - 128;
                $cr = ord($third[$i]) - 128;
                $r = $this->clamp($y + 1.402 * $cr);
                $g = $this->clamp($y - 0.344136286 * $cb - 0.714136286 * $cr);
                $b = $this->clamp($y + 1.772 * $cb);
                $first[$i] = chr($count === 4 ? 255 - $r : $r);
                $second[$i] = chr($count === 4 ? 255 - $g : $g);
                $third[$i] = chr($count === 4 ? 255 - $b : $b);
            }
            $planes[0] = $first;
            $planes[1] = $second;
            $planes[2] = $third;
            $space = $count === 3 ? 'RGB' : 'CMYK';
        }
        $components = [];
        foreach ($planes as $plane) {
            $components[] = new ComponentPlane($this->width, $this->height, 8, false, $plane);
        }
        $profile = null;
        if ($this->iccCount !== null) {
            if (count($this->icc) !== $this->iccCount) {
                throw new MalformedImage('JPEG ICC profile has missing chunks.');
            }
            ksort($this->icc);
            $this->budget->reserve(array_sum(array_map(strlen(...), $this->icc)));
            $profile = implode('', $this->icc);
        }
        if ($components === []) {
            throw new MalformedImage('JPEG image has no components.');
        }
        return new DecodedImage($this->width, $this->height, $components, new ColorInformation($space, iccProfile: $profile));
    }

    private function clamp(float $value): int
    {
        return max(0, min(255, (int) floor($value + 0.5)));
    }
}
