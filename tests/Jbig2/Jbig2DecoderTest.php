<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Tests\Jbig2;

use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\Jbig2\BitInput;
use PDFToolkit\Codecs\Jbig2\HuffmanSelection;
use PDFToolkit\Codecs\Jbig2\HuffmanTable;
use PDFToolkit\Codecs\Jbig2\Jbig2Decoder;
use PDFToolkit\Codecs\Jbig2\StandardTables;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Jbig2DecoderTest extends TestCase
{
    #[DataProvider('fixtures')]
    public function testIndependentEncodedFixtures(array $case): void
    {
        $factory = new FixtureFactory();
        $bytes = $factory->fixture($case['file']);
        self::assertSame($case['sha256'], hash('sha256', $bytes));
        $globals = isset($case['globals']) ? $factory->fixture($case['globals']) : null;
        $image = (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $bytes, globals: $globals));
        self::assertSame([$case['width'], $case['height']], [$image->width, $image->height]);
        self::assertCount(1, $image->components);
        self::assertSame('Gray', $image->color->space);
        self::assertSame(1, $image->components[0]->precision);
        self::assertFalse($image->components[0]->signed);
        self::assertSame($case['samplesSha256'], hash('sha256', $image->components[0]->bytes));
        if (isset($case['samples'])) {
            self::assertSame($case['samples'], bin2hex($image->components[0]->bytes));
        }
    }

    public static function fixtures(): iterable
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    public function testRandomAccessAndSequentialFileOrganizations(): void
    {
        $factory = new FixtureFactory();
        $bytes = $factory->fixture('generic-t0-tp0.jb2');
        $segments = $factory->segments($bytes);
        $expected = (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $bytes))->components[0]->bytes;
        $eof = $factory->segment(4, 51, page: 0);
        foreach (["\x97JB2\r\n\x1a\n\1" . pack('N', 1) . $bytes . $eof,
            "\x97JB2\r\n\x1a\n\0" . pack('N', 1) . implode('', array_column($segments, 'header')) . $eof . implode('', array_column($segments, 'body'))] as $organized) {
            self::assertSame($expected, (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $organized))->components[0]->bytes);
        }
    }

    public function testUnknownLengthRegionAndStripedPage(): void
    {
        $factory = new FixtureFactory();
        $bytes = $factory->fixture('generic-t0-tp0.jb2');
        $segments = $factory->segments($bytes);
        $body = $segments[1]['body'];
        self::assertSame("\xff\xac", substr($body, -2));
        $region = $factory->segment(2, 38, $body . pack('N', 11));
        $region = substr_replace($region, "\xff\xff\xff\xff", 7, 4);
        $striped = $factory->segment(1, 48, $factory->page(height: 0xffffffff, striping: 0x8000)) . $region . $factory->segment(3, 50, pack('N', 10)) . $factory->segment(4, 49);
        self::assertSame(
            (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $bytes))->components[0]->bytes,
            (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $striped))->components[0]->bytes
        );
    }

    public function testMmrEndMarkerAndUnknownLengthAreBounded(): void
    {
        $f = new FixtureFactory();
        $header = pack('NNNNCC', 8, 1, 0, 0, 0, 1);
        // One vertical-0 white row, EOFB, then ignored one-bit alignment padding.
        $encoded = "\x80\x08\x00\x80\x7f";
        $known = $f->segment(1, 48, $f->page(8, 1)) . $f->segment(2, 39, $header . $encoded);
        self::assertSame("\xff", (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $known))->components[0]->bytes);
        $region = $f->segment(2, 38, $header . $encoded . "\0\0" . pack('N', 1));
        $region = substr_replace($region, "\xff\xff\xff\xff", 7, 4);
        self::assertSame("\xff", (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $f->segment(1, 48, $f->page(8, 1)) . $region))->components[0]->bytes);
    }

    public function testMmrUncompressedExtensionIsProhibitedByT88(): void
    {
        $f = new FixtureFactory();
        $this->expectException(MalformedImage::class);
        (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $f->segment(1, 48, $f->page(8, 1)) . $f->segment(2, 39, pack('NNNNCC', 8, 1, 0, 0, 0, 1) . "\x03\xc0")));
    }

    public function testExtendedReferenceCountsAndAttachedExtensions(): void
    {
        $factory = new FixtureFactory();
        $bytes = '';
        for ($number = 1; $number <= 7; ++$number) {
            $bytes .= $factory->segment($number, 62, pack('N', 7), page: 0);
        }
        $bytes .= $factory->segment(8, 62, pack('N', 7), page: 0, references: [1, 2, 3, 4, 5, 6, 7]);
        $bytes .= $factory->segment(9, 48, $factory->page(1, 1));
        self::assertSame("\x80", (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $bytes))->components[0]->bytes);
        $deferred = $factory->segment(1, 62, pack('N', 7), page: 0, deferred: true)
            . $factory->segment(2, 62, pack('N', 7), page: 0, references: [1])
            . $factory->segment(3, 48, $factory->page(1, 1));
        self::assertSame("\x80", (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $deferred))->components[0]->bytes);
    }

    #[DataProvider('limits')]
    public function testRequestScopedLimitsAreEnforced(DecodeLimits $limits): void
    {
        $this->expectException(ResourceLimit::class);
        $factory = new FixtureFactory();
        (new Jbig2Decoder($limits))->decode(new DecodeRequest(Codec::Jbig2, $factory->fixture('annex-h-globals3.jb2'), globals: $factory->fixture('annex-h-globals3.globals')));
    }

    public static function limits(): iterable
    {
        yield [new DecodeLimits(maxInputBytes: 100)];
        yield [new DecodeLimits(maxOutputBytes: 1)];
        yield [new DecodeLimits(maxPixels: 1)];
        yield [new DecodeLimits(maxWork: 10)];
        yield [new DecodeLimits(maxMemoryBytes: 100)];
        yield [new DecodeLimits(maxDepth: 1)];
        yield [new DecodeLimits(maxSegments: 1)];
    }

    public function testGlobalBytesShareTheInputBudget(): void
    {
        $factory = new FixtureFactory();
        $local = $factory->fixture('annex-h-globals1.jb2');
        $global = $factory->fixture('annex-h-globals1.globals');
        $this->expectException(ResourceLimit::class);
        (new Jbig2Decoder(new DecodeLimits(maxInputBytes: strlen($local) + strlen($global) - 1)))->decode(new DecodeRequest(Codec::Jbig2, $local, globals: $global));
    }

    public function testNoStateLeaksBetweenCalls(): void
    {
        $factory = new FixtureFactory();
        $decoder = new Jbig2Decoder();
        $request = new DecodeRequest(Codec::Jbig2, $factory->fixture('retained-bitmap-contexts.jb2'));
        $first = $decoder->decode($request)->components[0]->bytes;
        $decoder->decode(new DecodeRequest(Codec::Jbig2, $factory->fixture('annex-h-page1.jb2')));
        self::assertSame($first, $decoder->decode($request)->components[0]->bytes);
    }

    #[DataProvider('malformed')]
    public function testMalformedFramingIsRejected(string $bytes): void
    {
        $this->expectException(MalformedImage::class);
        (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $bytes));
    }

    public static function malformed(): iterable
    {
        $f = new FixtureFactory();
        $page = $f->segment(1, 48, $f->page());
        yield 'duplicate' => [$page . $page];
        yield 'unknown reference' => [$page . $f->segment(3, 62, pack('N', 1), references: [2])];
        yield 'future reference' => [$page . $f->segment(3, 62, pack('N', 1), references: [4])];
        yield 'discarded reference' => [$page . $f->segment(2, 62, pack('N', 1), retained: false) . $f->segment(3, 62, pack('N', 1), references: [2])];
        yield 'bad stripe' => [$page . $f->segment(2, 50, pack('N', 20))];
        yield 'control payload' => [$page . $f->segment(2, 49, 'x')];
        yield 'unknown height unstriped' => [$f->segment(1, 48, $f->page(height: 0xffffffff))];
        $fixture = $f->fixture('generic-t0-tp0.jb2');
        for ($length = 1; $length < 30; ++$length) {
            yield 'truncated-' . $length => [substr($fixture, 0, $length)];
        }
        yield 'bad generic flags' => [$page . $f->segment(2, 39, pack('NNNNCC', 1, 1, 0, 0, 0, 0xe0))];
        yield 'missing EOB in MMR plane' => [$page . $f->segment(2, 38, pack('NNNNCC', 1, 1, 0, 0, 0, 1) . "\0")];
    }

    public function testMetadataBudgetIsCumulativeAcrossGlobalSegments(): void
    {
        $f = new FixtureFactory();
        $globals = $f->segment(1, 62, pack('N', 7) . 'abcd', page: 0) . $f->segment(2, 62, pack('N', 7) . 'abcd', page: 0);
        $this->expectException(ResourceLimit::class);
        (new Jbig2Decoder(new DecodeLimits(maxMetadataBytes: 12)))->decode(new DecodeRequest(Codec::Jbig2, $f->segment(3, 48, $f->page(1, 1)), globals: $globals));
    }

    public function testUnknownNecessaryExtensionIsUnsupported(): void
    {
        $f = new FixtureFactory();
        $this->expectException(UnsupportedFeature::class);
        (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, $f->segment(1, 62, pack('N', 0x80000001), page: 0)));
    }

    public function testCustomHuffmanCapabilitiesAndUnusedReferencesAreValidated(): void
    {
        $budget = new DecodeBudget();
        $selection = new HuffmanSelection($budget, new StandardTables($budget));
        $this->expectException(MalformedImage::class);
        $selection->dictionary(1, [new HuffmanTable([[0, 1, 0, 0]], false, $budget)]);
    }

    public function testCustomWidthTableRequiresOutOfBand(): void
    {
        $budget = new DecodeBudget();
        $this->expectException(MalformedImage::class);
        (new HuffmanSelection($budget, new StandardTables($budget)))->dictionary(1 | 48, [new HuffmanTable([[0, 1, 0, 0]], false, $budget)]);
    }

    public function testOverlappingHuffmanPrefixesAreRejectedInEitherOrder(): void
    {
        $this->expectException(MalformedImage::class);
        new HuffmanTable([[0, 2, 0, 0], [1, 1, 0, 0]], true, new DecodeBudget());
    }

    public function testBoundedBitCursorCannotEscapeSubstream(): void
    {
        $input = new BitInput('abc', 1, 2, new DecodeBudget());
        $this->expectException(MalformedImage::class);
        $input->restore(0, 0);
    }
}
