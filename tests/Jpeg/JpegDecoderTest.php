<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Tests\Jpeg;

use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\Jpeg\JpegDecoder;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JpegDecoderTest extends TestCase
{
    public function testEightBitExtendedAndProgressiveKnownCoefficients(): void
    {
        $factory = new FixtureFactory();
        foreach ([[0xc0, false], [0xc1, false], [0xc1, true], [0xc2, false], [0xc2, true]] as [$frame, $wide]) {
            foreach ([[17], [17, 201], [17, 128, 201], [17, 128, 201, 243]] as $values) {
                $image = (new JpegDecoder())->decode(new DecodeRequest(Codec::Jpeg, $factory->constant($values, frame: $frame, wideQuantizer: $wide), 0));
                self::assertSame([8, 8], [$image->width, $image->height]);
                foreach ($values as $index => $value) {
                    self::assertSame(str_repeat(chr($value), 64), $image->components[$index]->bytes);
                    self::assertSame(8, $image->components[$index]->precision);
                    self::assertSame($value, $image->components[$index]->sample(7, 7));
                }
            }
        }
    }

    public function testAdobePriorityPdfDefaultsAndPreservedBlack(): void
    {
        $factory = new FixtureFactory();
        $decoder = new JpegDecoder();
        foreach ([null, 0, 1] as $parameter) {
            $raw = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->constant([100, 150, 200], 0), $parameter));
            self::assertSame([100, 150, 200], array_map(static fn ($p) => $p->sample(0, 0), $raw->components));
            $rgb = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->constant([100, 150, 200], 1), $parameter));
            self::assertSame([201, 41, 139], array_map(static fn ($p) => $p->sample(0, 0), $rgb->components));
            self::assertSame('RGB', $rgb->color->space);
            $cmyk = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->constant([100, 150, 200, 17], 2), $parameter));
            self::assertSame([54, 214, 116, 17], array_map(static fn ($p) => $p->sample(0, 0), $cmyk->components));
            self::assertSame('CMYK', $cmyk->color->space);
        }
        $default = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->constant([100, 150, 200])));
        self::assertSame('RGB', $default->color->space);
        $four = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->constant([100, 150, 200, 17])));
        self::assertSame([100, 150, 200, 17], array_map(static fn ($p) => $p->sample(0, 0), $four->components));
        $explicit = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->constant([100, 150, 200, 17]), 1));
        self::assertSame([54, 214, 116, 17], array_map(static fn ($p) => $p->sample(0, 0), $explicit->components));
        foreach ([[17], [17, 201]] as $values) {
            $ignored = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->constant($values), 1));
            self::assertSame($values, array_map(static fn ($p) => $p->sample(0, 0), $ignored->components));
        }
    }

    public function testApplicationBytesAfterTheAdobeTransformDoNotChangeItsMeaning(): void
    {
        $factory = new FixtureFactory();
        $decoder = new JpegDecoder();
        // Twenty-four trailing bytes, as written after the transform by encoders that record progressive scan positions.
        $extension = "\3\0" . str_repeat("\0\0\x45\x4a", 5) . "\1\2";
        foreach ([[[100, 150, 200], 0], [[100, 150, 200], 1], [[100, 150, 200, 17], 0], [[100, 150, 200, 17], 2]] as [$values, $transform]) {
            $standard = $factory->constant($values, $transform);
            $extended = $factory->replaceSegment($standard, 0xee, $factory->adobe($transform, $extension));
            self::assertSame(strlen($standard) + 24, strlen($extended));
            // An opposite request parameter proves that the extended marker, not a default, selects the transform.
            foreach ([null, 0, 1] as $parameter) {
                $expected = $decoder->decode(new DecodeRequest(Codec::Jpeg, $standard, $parameter));
                $actual = $decoder->decode(new DecodeRequest(Codec::Jpeg, $extended, $parameter));
                self::assertSame($expected->color->space, $actual->color->space);
                self::assertSame(array_map(static fn ($p) => $p->bytes, $expected->components), array_map(static fn ($p) => $p->bytes, $actual->components));
            }
        }
        $rgb = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->replaceSegment($factory->constant([100, 150, 200], 0), 0xee, $factory->adobe(0, 'x')), 1));
        self::assertSame([100, 150, 200], array_map(static fn ($p) => $p->sample(0, 0), $rgb->components), 'One extra byte is enough to exercise the extension.');
    }

    public function testJfifAndComponentIdentifiersDoNotOverridePdfPolicy(): void
    {
        $factory = new FixtureFactory();
        $jpeg = $factory->beforeFrame($factory->constant([100, 150, 200], 0), $factory->segment(0xe0, "JFIF\0\1\1\0\0\1\0\1\0\0"));
        $image = (new JpegDecoder())->decode(new DecodeRequest(Codec::Jpeg, $jpeg, 1));
        self::assertSame([100, 150, 200], array_map(static fn ($p) => $p->sample(0, 0), $image->components));
        $jpeg = $factory->constant([100, 150, 200]);
        $jpeg = $factory->replaceSegment($jpeg, 0xc0, $factory->segment(0xc0, "\x08\0\x08\0\x08\3R\x11\0G\x11\0B\x11\0"));
        $jpeg = $factory->replaceSegment($jpeg, 0xda, $factory->segment(0xda, "\3R\0G\0B\0\0\x3f\0"));
        $image = (new JpegDecoder())->decode(new DecodeRequest(Codec::Jpeg, $jpeg));
        self::assertSame([201, 41, 139], array_map(static fn ($p) => $p->sample(0, 0), $image->components));
    }

    public function testIccChunksAreReassembledWithoutColourConversion(): void
    {
        $factory = new FixtureFactory();
        $jpeg = $factory->beforeFrame($factory->constant([71]), $factory->icc(2, 2, 'second') . $factory->icc(1, 2, 'first'));
        $image = (new JpegDecoder())->decode(new DecodeRequest(Codec::Jpeg, $jpeg));
        self::assertSame('firstsecond', $image->color->iccProfile);
        self::assertSame(str_repeat(chr(71), 64), $image->components[0]->bytes);
    }

    public function testLibjpegSequentialAndProgressiveSamplesMatchIncludingRefinementZrl(): void
    {
        $decoder = new JpegDecoder();
        foreach (['l-s0', 'rgb-s0', 'rgb-s1', 'rgb-s2', 'cmyk-s0'] as $profile) {
            [$mode, $sampling] = explode('-', $profile);
            $reference = null;
            foreach (['sequential', 'progressive'] as $process) {
                foreach ([0, 2] as $restart) {
                    $bytes = file_get_contents(__DIR__ . "/Fixtures/{$mode}-{$process}-{$sampling}-r{$restart}.jpg");
                    self::assertIsString($bytes);
                    $image = $decoder->decode(new DecodeRequest(Codec::Jpeg, $bytes));
                    $planes = array_map(static fn ($plane) => $plane->bytes, $image->components);
                    $reference ??= $planes;
                    self::assertSame($reference, $planes);
                    self::assertSame([37, 29], [$image->width, $image->height]);
                }
            }
        }
    }

    public function testFractionalSamplingAndQuantizerRedefinitionAcrossComponents(): void
    {
        $factory = new FixtureFactory();
        $decoder = new JpegDecoder();
        $image = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->fractionalSampling(), 0));
        self::assertSame(str_repeat(str_repeat(chr(20), 8) . str_repeat(chr(80), 8) . chr(140), 8), $image->components[0]->bytes);
        self::assertSame(str_repeat(str_repeat(chr(160), 12) . str_repeat(chr(220), 5), 8), $image->components[1]->bytes);
        $image = $decoder->decode(new DecodeRequest(Codec::Jpeg, $factory->separateQuantizers()));
        self::assertSame(str_repeat(chr(80), 64), $image->components[0]->bytes);
        self::assertSame(str_repeat(chr(64), 64), $image->components[1]->bytes);
    }

    public function testRestartMarkersConsumeTheSharedMarkerBudget(): void
    {
        $bytes = file_get_contents(__DIR__ . '/Fixtures/rgb-sequential-s0-r2.jpg');
        $this->expectException(ResourceLimit::class);
        (new JpegDecoder(new DecodeLimits(maxSegments: 12)))->decode(new DecodeRequest(Codec::Jpeg, $bytes));
    }

    #[DataProvider('limits')]
    public function testBudgetsAreEnforcedBeforeExcessiveWork(DecodeLimits $limits): void
    {
        $this->expectException(ResourceLimit::class);
        (new JpegDecoder($limits))->decode(new DecodeRequest(Codec::Jpeg, (new FixtureFactory())->constant([80, 120, 160])));
    }

    public static function limits(): iterable
    {
        yield 'input' => [new DecodeLimits(maxInputBytes: 16)];
        yield 'output' => [new DecodeLimits(maxOutputBytes: 191)];
        yield 'pixels' => [new DecodeLimits(maxPixels: 63)];
        yield 'dimension' => [new DecodeLimits(maxDimension: 7)];
        yield 'components' => [new DecodeLimits(maxComponents: 2)];
        yield 'memory' => [new DecodeLimits(maxMemoryBytes: 16000)];
        yield 'work' => [new DecodeLimits(maxWork: 300)];
        yield 'markers' => [new DecodeLimits(maxSegments: 3)];
    }

    public function testDecoderReuseResetsBudgets(): void
    {
        $factory = new FixtureFactory();
        $jpeg = $factory->constant([80]);
        $decoder = new JpegDecoder(new DecodeLimits(maxOutputBytes: 64));
        self::assertEquals($decoder->decode(new DecodeRequest(Codec::Jpeg, $jpeg)), $decoder->decode(new DecodeRequest(Codec::Jpeg, $jpeg)));
    }

    public function testMetadataBudgetAcrossSeparateSegments(): void
    {
        $factory = new FixtureFactory();
        $this->expectException(ResourceLimit::class);
        $jpeg = $factory->beforeFrame($factory->constant([80]), $factory->segment(0xfe, '123456') . $factory->segment(0xfe, '123456'));
        (new JpegDecoder(new DecodeLimits(maxMetadataBytes: 10)))->decode(new DecodeRequest(Codec::Jpeg, $jpeg));
    }

    #[DataProvider('malformed')]
    public function testMalformedInputIsRejected(string $bytes): void
    {
        $this->expectException(MalformedImage::class);
        (new JpegDecoder())->decode(new DecodeRequest(Codec::Jpeg, $bytes));
    }

    public static function malformed(): iterable
    {
        $f = new FixtureFactory();
        $jpeg = $f->constant([80]);
        yield 'no SOI' => ['not a jpeg'];
        yield 'missing EOI' => [substr($jpeg, 0, -2)];
        yield 'no frame' => ["\xff\xd8\xff\xd9"];
        yield 'short length' => ["\xff\xd8\xff\xdb\0\1"];
        yield 'quantizer absent' => [$f->replaceSegment($jpeg, 0xdb, '')];
        yield 'quantizer zero' => [$f->replaceSegment($jpeg, 0xdb, $f->segment(0xdb, "\0" . str_repeat("\0", 64)))];
        yield 'Huffman absent' => [$f->replaceSegment($jpeg, 0xc4, '')];
        yield 'Huffman all ones' => [$f->replaceSegment($jpeg, 0xc4, $f->segment(0xc4, "\0\2" . str_repeat("\0", 15) . "\0\1"))];
        yield 'scan unknown component' => [$f->replaceSegment($jpeg, 0xda, $f->segment(0xda, "\1\2\0\0\x3f\0"))];
        yield 'sequential spectral start' => [$f->replaceSegment($jpeg, 0xda, $f->segment(0xda, "\1\1\0\1\x3f\0"))];
        yield 'conflicting Adobe' => [$f->beforeFrame($f->constant([80, 120, 160], 0), $f->adobe(1))];
        yield 'inconsistent Adobe' => [$f->constant([80], 2)];
        yield 'Adobe without its transform byte' => [$f->replaceSegment($f->constant([80, 120, 160], 0), 0xee, $f->segment(0xee, "Adobe\0\x64\0\0\0\0"))];
        yield 'conflicting extended Adobe' => [$f->beforeFrame($f->constant([80, 120, 160], 0), $f->adobe(1, 'extension'))];
        yield 'missing ICC' => [$f->beforeFrame($jpeg, $f->icc(1, 2, 'one'))];
        yield 'duplicate ICC' => [$f->beforeFrame($jpeg, $f->icc(1, 2, 'one') . $f->icc(1, 2, 'two'))];
        $restart = file_get_contents(__DIR__ . '/Fixtures/rgb-progressive-s2-r2.jpg');
        yield 'restart out of sequence' => [str_replace("\xff\xd0", "\xff\xd3", $restart)];
        yield 'missing restart' => [str_replace("\xff\xd0", '', $restart)];
        $offset = strpos($jpeg, "\xff\xda");
        yield 'premature entropy marker' => [substr($jpeg, 0, $offset + 10) . "\xff\xd9"];
        yield 'entropy padding not ones' => [substr($jpeg, 0, -3) . "\0\xff\xd9"];
        $progressive = $f->constant([80], frame: 0xc2);
        yield 'progressive first refinement' => [$f->replaceSegment($progressive, 0xda, $f->segment(0xda, "\1\1\0\0\0\x10"))];
        yield 'progressive AC before DC' => [$f->replaceSegment($progressive, 0xda, $f->segment(0xda, "\1\1\0\1\x3f\0"))];
    }

    public function testUnsupportedPrecisionAndCodingAreDistinct(): void
    {
        $this->expectException(UnsupportedFeature::class);
        $f = new FixtureFactory();
        $jpeg = $f->replaceSegment($f->constant([80]), 0xc0, $f->segment(0xc1, "\x0c\0\x08\0\x08\1\1\x11\0"));
        (new JpegDecoder())->decode(new DecodeRequest(Codec::Jpeg, $jpeg));
    }
}
