<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Tests;

use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\DecodedImage;
use PDFToolkit\Codecs\Jpeg2000\Jpeg2000Decoder;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Jpeg2000DecoderTest extends TestCase
{
    #[DataProvider('fixtures')]
    public function testNativeSamplesAndGeometryAgainstRetainedIndependentEvidence(array $case): void
    {
        $bytes = self::bytes($case['file']);
        $golden = self::bytes($case['expected']);
        self::assertSame($case['sha256'], hash('sha256', $bytes));
        self::assertSame($case['expectedSha256'], hash('sha256', $golden));
        $expected = json_decode($golden, true, flags: JSON_THROW_ON_ERROR);
        $image = self::decode($bytes);
        self::assertSame([$expected['width'], $expected['height']], [$image->width, $image->height]);
        self::assertSame([$expected['x0'] ?? 0, $expected['y0'] ?? 0], [$image->originX, $image->originY]);
        self::assertCount(count($expected['components']), $image->components);
        foreach ($expected['components'] as $i => $e) {
            $p = $image->components[$i];
            self::assertSame([$e['width'], $e['height'], $e['precision'], $e['signed'], $e['dx'], $e['dy'], $e['x0'], $e['y0'], $e['alpha'] ?? 'none'], [$p->width, $p->height, $p->precision, $p->signed, $p->separationX, $p->separationY, $p->originX, $p->originY, $p->alpha->value]);
            $samples = [];
            for ($y = 0; $y < $p->height; ++$y) {
                for ($x = 0; $x < $p->width; ++$x) {
                    $samples[] = $p->sample($x, $y);
                }
            }
            if ($case['tolerance'] === 0) {
                self::assertSame($e['samples'], $samples);
            } else {
                $errors = array_map(static fn (int $a, int $b): int => abs($a - $b), $e['samples'], $samples);
                self::assertLessThanOrEqual($case['tolerance'], max($errors));
            }
        }
    }

    public static function fixtures(): iterable
    {
        foreach (json_decode(self::bytes('manifest.json'), true, flags: JSON_THROW_ON_ERROR)['cases'] as $case) {
            yield $case['file'] => [$case];
        }
    }

    public function testOneDecoderCanBeReusedWithoutLeakingPreviousHeadersOrBudgets(): void
    {
        $decoder = new Jpeg2000Decoder();
        foreach (['palette.jp2', 'precision-8-signed-1.jp2', 'alpha-2.jp2', 'precision-8-signed-1.jp2'] as $name) {
            $decoded = $decoder->decode(new DecodeRequest(Codec::Jpeg2000, self::bytes($name)));
            self::assertEquals(self::decode(self::bytes($name)), $decoded);
        }
    }

    #[DataProvider('budgets')]
    public function testEachExplicitBudgetRejectsTheRequest(DecodeLimits $limits, string $file): void
    {
        $this->expectException(ResourceLimit::class);
        (new Jpeg2000Decoder($limits))->decode(new DecodeRequest(Codec::Jpeg2000, self::bytes($file)));
    }

    public static function budgets(): iterable
    {
        foreach ([new DecodeLimits(maxInputBytes: 1), new DecodeLimits(maxOutputBytes: 1), new DecodeLimits(maxPixels: 1), new DecodeLimits(maxDimension: 1), new DecodeLimits(maxWork: 10), new DecodeLimits(maxMemoryBytes: 1), new DecodeLimits(maxSegments: 1), new DecodeLimits(maxMetadataBytes: 1)] as $limits) {
            yield [$limits, 'precision-8-signed-0.jp2'];
        }
        yield [new DecodeLimits(maxComponents: 1), 'four-components.j2k'];
        yield [new DecodeLimits(maxTiles: 1), 'progression-0.j2k'];
        yield [new DecodeLimits(maxDepth: 1), 'four-components.j2k'];
    }

    #[DataProvider('malformed')]
    public function testMalformedStreamsFailWithoutReturningPartialPlanes(string $bytes): void
    {
        $this->expectException(MalformedImage::class);
        self::decode($bytes);
    }

    public static function malformed(): iterable
    {
        $raw = self::bytes('four-components.j2k');
        yield 'missing EOC' => [substr($raw, 0, -2)];
        yield 'trailing bytes' => [$raw . 'x'];
        yield 'truncated SIZ' => [substr($raw, 0, 20)];
        $bad = $raw;
        $bad[42] = chr(38);
        yield 'precision 39' => [$bad];
        $bad = $raw;
        $bad[43] = chr(0);
        yield 'zero sampling' => [$bad];
        $bad = $raw;
        $at = strpos($bad, "\xff\x90");
        $bad = substr_replace($bad, pack('N', 0xffffffff), $at + 6, 4);
        yield 'tile past input' => [$bad];
        $bad = $raw;
        $at = strpos($bad, "\xff\x90");
        $bad[$at + 10] = chr(1);
        yield 'first tile part has index one' => [$bad];
        $jp2 = self::bytes('precision-8-signed-0.jp2');
        yield 'truncated box' => [substr($jp2, 0, 10)];
        yield 'invalid box length' => [pack('N', 7) . substr($jp2, 4)];
        $at = strpos($jp2, 'ihdr');
        $bad = substr_replace($jp2, pack('N', 999), $at + 8, 4);
        yield 'container dimensions disagree' => [$bad];
        $bad = self::bytes('packed-ppt.j2k');
        $at = strpos($bad, "\xff\x61");
        $bad[$at + 4] = chr(1);
        yield 'missing packed header segment' => [$bad];
        $bad = self::bytes('alpha-1.jp2');
        $at = strpos($bad, 'cdef');
        $bad = substr_replace($bad, pack('n', 10), $at + 6, 2);
        yield 'channel outside image' => [$bad];
        $bad = self::bytes('color-alternatives.jpx');
        $at = strpos($bad, 'rreq');
        $bad[$at + 4] = chr(0);
        yield 'invalid reader requirements mask' => [$bad];
        $bad = self::bytes('color-alternatives.jpx');
        $at = strpos($bad, 'rreq') - 4;
        $size = unpack('N', substr($bad, $at, 4))[1];
        $bad = substr_replace($bad, '', $at, $size);
        yield 'missing JPX reader requirements' => [$bad];
        $bad = self::bytes('nonlinearity-gamma.j2k');
        $at = strpos($bad, "\xff\x76");
        $bad = substr_replace($bad, pack('n', 1), $at + 4, 2);
        yield 'nonlinearity outside reconstructed components' => [$bad];
        $bad = self::bytes('matrix-baseline.j2k');
        $at = strpos($bad, "\xff\x78");
        $bad = substr_replace($bad, pack('n', 0x8004), $at + 4, 2);
        yield 'matrix does not produce declared component count' => [$bad];
    }

    public function testExternalFragmentsAreRejectedWithoutAnySourceCapability(): void
    {
        $bytes = self::bytes('internal-fragments.jpx');
        $at = strpos($bytes, 'flst');
        $bytes = substr_replace($bytes, pack('n', 1), $at + 18, 2);
        $this->expectException(UnsupportedFeature::class);
        self::decode($bytes);
    }

    public function testContainerNestingIsBounded(): void
    {
        $bytes = self::bytes('precision-8-signed-0.jp2');
        $at = strpos($bytes, 'jp2h') - 4;
        $length = unpack('N', substr($bytes, $at, 4))[1];
        $res = pack('N', 16) . 'res ' . pack('N', 8) . 'res ';
        $bytes = substr_replace($bytes, pack('N', $length + strlen($res)) . substr($bytes, $at + 4, $length - 4) . $res, $at, $length);
        $this->expectException(ResourceLimit::class);
        (new Jpeg2000Decoder(new DecodeLimits(maxDepth: 1)))->decode(new DecodeRequest(Codec::Jpeg2000, $bytes));
    }

    private static function bytes(string $name): string
    {
        return file_get_contents(__DIR__ . '/Fixtures/jpx/' . $name);
    }

    private static function decode(string $bytes): DecodedImage
    {
        return (new Jpeg2000Decoder())->decode(new DecodeRequest(Codec::Jpeg2000, $bytes));
    }
}
