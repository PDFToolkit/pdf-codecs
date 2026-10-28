<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;

/** Segment DAG, page composition and resource lifetimes; no cross-document mutable state.
 */
final class Jbig2Session
{
    private ?Bitmap $page = null;
    private ?int $pageNumber = null;
    private int $pageOperator = 0;
    private bool $override = false;
    private int $lastStripe = -1;
    private int $metadataBytes = 0;
    /** @var array<int, SymbolDictionary|HuffmanTable|PatternDictionary|RegionBitmap|null>
     */
    private array $results = [];
    /** @var array<int, Segment>
     */
    private array $headers = [];
    /** @var array<int, bool>
     */
    private array $retained = [];
    /** @var array<int, int>
     */
    private array $depths = [];
    private readonly GenericBitmapDecoder $generic;
    private readonly MmrBitmapDecoder $mmr;
    private readonly HuffmanSelection $selection;
    private readonly TextRegionDecoder $text;
    private readonly SymbolDictionaryDecoder $dictionaries;
    private readonly HalftoneDecoder $halftones;

    public function __construct(private readonly DecodeBudget $budget)
    {
        $standard = new StandardTables($budget);
        $this->generic = new GenericBitmapDecoder($budget);
        $this->mmr = new MmrBitmapDecoder($budget);
        $this->selection = new HuffmanSelection($budget, $standard);
        $this->text = new TextRegionDecoder($budget, $this->generic);
        $this->dictionaries = new SymbolDictionaryDecoder($budget, $this->generic, $this->mmr, $this->selection, $this->text, $standard);
        $this->halftones = new HalftoneDecoder($budget, $this->generic, $this->mmr);
    }

    /**
     * @param list<Segment> $segments
     */
    public function decode(array $segments): Bitmap
    {
        $this->budget->reserve(count($segments) * 192);
        usort($segments, static fn (Segment $a, Segment $b): int => $a->number <=> $b->number);
        foreach ($segments as $segment) {
            $this->budget->work();
            if (isset($this->headers[$segment->number])) {
                throw new MalformedImage('Duplicate JBIG2 segment number.');
            }
            $depth = 1;
            foreach ($segment->references as $reference) {
                $header = $this->headers[$reference] ?? throw new MalformedImage('Unknown JBIG2 segment reference.');
                if (!($this->retained[$reference] ?? false) || $header->page !== 0 && $header->page !== $segment->page) {
                    throw new MalformedImage('JBIG2 reference crosses a page or discarded lifetime.');
                }
                $depth = max($depth, 1 + $this->depths[$reference]);
            }
            if ($depth > $this->budget->limits->maxDepth) {
                throw new ResourceLimit('JBIG2 segment dependency depth exceeds its limit.');
            }
            if ($segment->page !== 0 && $this->pageNumber !== null && $segment->page !== $this->pageNumber) {
                throw new UnsupportedFeature('A decoded image request supports a single JBIG2 page.');
            }
            if ($segment->page !== 0 && $this->page === null && $segment->type !== 48) {
                throw new MalformedImage('The first associated JBIG2 segment must describe its page.');
            }
            $input = $segment->input;
            $result = match ($segment->type) {
                0 => $this->dictionaries->decode($input, $this->symbolReferences($segment), $this->tableReferences($segment)),
                16 => new PatternDictionary($this->halftones->patterns($input)),
                4, 6, 7, 20, 22, 23, 36, 38, 39, 40, 42, 43 => $this->region($segment),
                48 => $this->pageInformation($segment, $segments),
                49, 51 => $this->empty($input),
                50 => $this->stripe($input),
                52 => $this->profiles($input),
                53 => $this->selection->customTable($input),
                62 => $this->extension($input),
                default => throw new UnsupportedFeature('Unsupported JBIG2 segment.'),
            };
            $this->headers[$segment->number] = $segment;
            $this->results[$segment->number] = $result;
            $this->depths[$segment->number] = $depth;
            $this->retained[$segment->number] = $segment->retained[0];
            foreach ($segment->references as $index => $reference) {
                if (!$segment->retained[$index + 1]) {
                    $this->retained[$reference] = false;
                    unset($this->results[$reference]);
                }
            }
            if (!$segment->retained[0]) {
                unset($this->results[$segment->number]);
            }
        }
        return $this->page ?? throw new MalformedImage('JBIG2 input has no page information.');
    }

    /**
     * @param list<Segment> $segments
     */
    private function pageInformation(Segment $segment, array $segments): null
    {
        if ($this->page !== null || $segment->page === 0 || $segment->references !== []) {
            throw new MalformedImage('Invalid or duplicate JBIG2 page information.');
        }
        $input = $segment->input;
        $width = $input->unsigned(4);
        $height = $input->unsigned(4);
        $input->unsigned(4);
        $input->unsigned(4);
        $flags = $input->unsigned(1);
        $striping = $input->unsigned(2);
        if (($flags & 128) !== 0) {
            throw new UnsupportedFeature('Coloured T.88 pages do not represent PDF bilevel JBIG2 images.');
        }
        if (($striping & 0x8000) === 0 && $height === 0xffffffff) {
            throw new MalformedImage('Invalid JBIG2 page flags or unknown nonstriped height.');
        }
        if ($height === 0xffffffff) {
            $height = 0;
            foreach ($segments as $candidate) {
                if ($candidate->page === $segment->page && $candidate->type === 50) {
                    $stripe = new BitInput($candidate->input->bytes, $candidate->input->position, $candidate->input->end, $this->budget);
                    $height = max($height, $stripe->unsigned(4) + 1);
                }
            }
        }
        $this->budget->dimensions($width, $height, 1);
        $this->page = new Bitmap($width, $height, $this->budget, ($flags >> 2) & 1);
        $this->pageOperator = ($flags >> 3) & 3;
        $this->override = ($flags & 64) !== 0;
        $this->pageNumber = $segment->page;
        $this->empty($input);
        return null;
    }

    private function region(Segment $segment): RegionBitmap
    {
        $input = $segment->input;
        $info = new RegionInfo($input, $segment->actualRows);
        $bitmap = match ($segment->type) {
            4, 6, 7 => $this->textRegion($segment, $info, $input),
            20, 22, 23 => $this->halftones->region($info, $input, $this->patternReference($segment)->patterns),
            36, 38, 39 => $this->genericRegion($segment, $info, $input),
            40, 42, 43 => $this->refinementRegion($segment, $info, $input),
            default => throw new MalformedImage('Invalid JBIG2 region type.'),
        };
        if (!in_array($segment->type, [4, 20, 36, 40], true)) {
            if ($segment->page === 0 || $this->page === null) {
                throw new MalformedImage('An immediate JBIG2 region needs a page.');
            }
            $this->page->compose($bitmap, $info->x, $info->y, $this->override ? $info->operator : $this->pageOperator);
        }
        return new RegionBitmap($info, $bitmap);
    }

    private function genericRegion(Segment $segment, RegionInfo $info, BitInput $input): Bitmap
    {
        if ($segment->references !== []) {
            throw new MalformedImage('A JBIG2 generic region cannot refer to resources.');
        }
        $flags = $input->unsigned(1);
        $mmr = ($flags & 1) !== 0;
        $template = ($flags >> 1) & 3;
        $extended = ($flags & 16) !== 0;
        if (($flags & 0xe0) !== 0 || $mmr && ($flags & 0x1e) !== 0 || $extended && $template !== 0) {
            throw new MalformedImage('Invalid JBIG2 generic coding flags.');
        }
        if ($mmr) {
            return $this->mmr->decode($input, $info->width, $info->height, $segment->actualRows !== null);
        }
        $adaptive = $this->points($input, $template === 0 ? ($extended ? 12 : 4) : 1);
        return $this->generic->decode($info->width, $info->height, $template, ($flags & 8) !== 0, $adaptive, new ArithmeticContext($input, $this->budget), extended: $extended);
    }

    private function refinementRegion(Segment $segment, RegionInfo $info, BitInput $input): Bitmap
    {
        $flags = $input->unsigned(1);
        if (($flags & 0xfc) !== 0 || count($segment->references) > 1) {
            throw new MalformedImage('Invalid JBIG2 refinement region parameters.');
        }
        $adaptive = $this->points($input, ($flags & 1) === 0 ? 2 : 0);
        if ($segment->references === []) {
            if ($info->operator !== 4 || $this->page === null) {
                throw new MalformedImage('Page-based JBIG2 refinement requires REPLACE and a page buffer.');
            }
            $reference = new Bitmap($info->width, $info->height, $this->budget);
            $this->budget->work($info->width * $info->height);
            for ($y = 0; $y < $info->height; ++$y) {
                for ($x = 0; $x < $info->width; ++$x) {
                    $reference->set($x, $y, $this->page->get($info->x + $x, $info->y + $y));
                }
            }
        } else {
            $result = $this->results[$segment->references[0]] ?? null;
            if (!$result instanceof RegionBitmap || $result->info != $info) {
                throw new MalformedImage('JBIG2 refinement must match its referred region geometry/operator.');
            }
            $reference = $result->bitmap;
        }
        return $this->generic->refine($info->width, $info->height, $flags & 1, $reference, 0, 0, ($flags & 2) !== 0, $adaptive, new ArithmeticContext($input, $this->budget));
    }

    private function textRegion(Segment $segment, RegionInfo $info, BitInput $input): Bitmap
    {
        $flags = $input->unsigned(2);
        $huffman = ($flags & 1) !== 0;
        $refinement = ($flags & 2) !== 0;
        $refinementTemplate = ($flags >> 15) & 1;
        $huffmanFlags = $huffman ? $input->unsigned(2) : 0;
        if (($huffmanFlags & 0x8000) !== 0 || !$refinement && ($huffmanFlags & 0x7fc0) !== 0) {
            throw new MalformedImage('Invalid JBIG2 text Huffman flags.');
        }
        $adaptive = $this->points($input, $refinement && $refinementTemplate === 0 ? 2 : 0);
        $instances = $input->unsigned(4);
        $this->budget->work($instances);
        $offset = ($flags >> 10) & 31;
        $parameters = new TextParameters(
            $huffman,
            $refinement,
            $instances,
            ($flags >> 2) & 3,
            ($flags >> 4) & 3,
            ($flags & 64) !== 0,
            ($flags >> 7) & 3,
            ($flags >> 9) & 1,
            $offset >= 16 ? $offset - 32 : $offset,
            $refinementTemplate,
            $adaptive,
            $huffmanFlags
        );
        $symbols = [];
        foreach ($this->symbolReferences($segment) as $dictionary) {
            $this->budget->reserve(count($dictionary->symbols) * 32);
            foreach ($dictionary->symbols as $symbol) {
                $symbols[] = $symbol;
            }
        }
        $length = 0;
        for ($value = max(0, count($symbols) - 1); $value > 0; $value >>= 1) {
            ++$length;
        }
        $tables = $huffman ? $this->selection->text($huffmanFlags, $refinement, $this->tableReferences($segment), $input, count($symbols)) : [];
        return $this->text->decode($info->width, $info->height, $parameters, $symbols, $length, new ArithmeticContext($input, $this->budget), $input, $tables);
    }

    /**
     * @return list<SymbolDictionary>
     */
    private function symbolReferences(Segment $segment): array
    {
        $output = [];
        foreach ($segment->references as $reference) {
            $result = $this->results[$reference] ?? null;
            if ($result instanceof SymbolDictionary) {
                $output[] = $result;
            } elseif (!$result instanceof HuffmanTable) {
                throw new MalformedImage('JBIG2 text/dictionaries may refer only to symbol dictionaries and tables.');
            }
        }
        return $output;
    }

    /**
     * @return list<HuffmanTable>
     */
    private function tableReferences(Segment $segment): array
    {
        $output = [];
        foreach ($segment->references as $reference) {
            $result = $this->results[$reference] ?? null;
            if ($result instanceof HuffmanTable) {
                $output[] = $result;
            }
        }
        return $output;
    }

    private function patternReference(Segment $segment): PatternDictionary
    {
        $result = count($segment->references) === 1 ? ($this->results[$segment->references[0]] ?? null) : null;
        return $result instanceof PatternDictionary ? $result : throw new MalformedImage('A JBIG2 halftone needs exactly one pattern dictionary.');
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

    private function empty(BitInput $input): null
    {
        if ($input->remaining() !== 0) {
            throw new MalformedImage('Unexpected JBIG2 control-segment payload.');
        }
        return null;
    }

    private function stripe(BitInput $input): null
    {
        $line = $input->unsigned(4);
        if ($this->page === null || $line < $this->lastStripe || $line >= $this->page->height) {
            throw new MalformedImage('Invalid JBIG2 stripe boundary.');
        }
        $this->lastStripe = $line;
        return $this->empty($input);
    }

    private function profiles(BitInput $input): null
    {
        $this->metadata($input->end - $input->position);
        $count = $input->unsigned(4);
        if ($count > intdiv($input->end - $input->position, 4)) {
            throw new MalformedImage('Truncated JBIG2 profile list.');
        }
        for ($index = 0; $index < $count; ++$index) {
            $input->unsigned(4);
        }
        return $this->empty($input);
    }

    private function metadata(int $bytes): void
    {
        if ($bytes > $this->budget->limits->maxMetadataBytes - $this->metadataBytes) {
            throw new ResourceLimit('JBIG2 metadata exceeds its cumulative byte budget.');
        }
        $this->metadataBytes += $bytes;
        $this->budget->work($bytes);
    }

    private function extension(BitInput $input): null
    {
        $this->metadata($input->end - $input->position);
        $type = $input->unsigned(4);
        if (($type & 0x80000000) !== 0) {
            throw new UnsupportedFeature('Unknown necessary JBIG2 extension.');
        }
        $input->position = $input->end;
        return null;
    }
}
