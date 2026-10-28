<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Tests;

use PDFToolkit\Codecs\AlphaType;
use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\ComponentPlane;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\DecodedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecodedContractTest extends TestCase
{
    #[DataProvider('sampleCases')]
    public function testSamplesPreservePrecisionSignAndRowPadding(int $width, int $height, int $precision, bool $signed, string $hex, array $samples): void
    {
        $plane = new ComponentPlane($width, $height, $precision, $signed, hex2bin($hex));
        foreach ($samples as $index => $value) {
            self::assertSame($value, $plane->sample($index % $width, intdiv($index, $width)));
        }
    }

    public static function sampleCases(): iterable
    {
        yield 'row padding is not sample data' => [3, 2, 2, false, '1b93', [0, 1, 2, 2, 1, 0]];
        yield 'signed one bit' => [2, 1, 1, true, '40', [0, -1]];
        yield 'signed sixteen bits' => [4, 1, 16, true, '00007fff8000ffff', [0, 32767, -32768, -1]];
        yield 'unsigned thirty-eight bits' => [2, 1, 38, false, 'fffffffffc0000000010', [274877906943, 1]];
        yield 'signed thirty-eight bits' => [2, 1, 38, true, '8000000003fffffffff0', [-137438953472, -1]];
    }

    public function testAlphaAndSamplingGeometryAreRetained(): void
    {
        $plane = new ComponentPlane(1, 1, 16, false, "\x00\x01", 2, 3, 4, 5, AlphaType::Associated);
        $image = new DecodedImage(2, 3, [$plane], originX: 4, originY: 5);
        self::assertSame($plane, $image->components[0]);
        self::assertSame(1, $plane->sample(0, 0));
        self::assertSame(AlphaType::Associated, $plane->alpha);
        self::assertSame([2, 3, 4, 5], [$plane->separationX, $plane->separationY, $plane->originX, $plane->originY]);
    }

    public function testComponentRejectsTruncatedRows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ComponentPlane(9, 1, 1, false, "\xff");
    }

    public function testOutOfRangeSampleIsExplicit(): void
    {
        $this->expectException(\OutOfBoundsException::class);
        (new ComponentPlane(1, 1, 8, false, "\x00"))->sample(0, 1);
    }

    #[DataProvider('budgetCases')]
    public function testCumulativeBudgetsCannotBeResetOrOverflowed(string $method, int $limit, int $first, int $second): void
    {
        $limits = match ($method) {
            'work' => new DecodeLimits(maxWork: $limit),
            'reserve' => new DecodeLimits(maxMemoryBytes: $limit),
            'output' => new DecodeLimits(maxOutputBytes: $limit),
        };
        $budget = new DecodeBudget($limits);
        $budget->$method($first);
        $this->expectException(ResourceLimit::class);
        $budget->$method($second);
    }

    public static function budgetCases(): iterable
    {
        foreach (['work', 'reserve', 'output'] as $method) {
            yield $method . ' accumulated' => [$method, 10, 6, 5];
            yield $method . ' overflow' => [$method, PHP_INT_MAX, 1, PHP_INT_MAX];
            yield $method . ' negative' => [$method, 10, 0, -1];
        }
    }

    public function testGlobalsShareInputBudget(): void
    {
        $this->expectException(ResourceLimit::class);
        (new DecodeBudget(new DecodeLimits(maxInputBytes: 5)))->input(new DecodeRequest(Codec::Jbig2, 'abc', globals: 'def'));
    }

    public function testPixelBudgetUsesOverflowSafeArithmetic(): void
    {
        $this->expectException(ResourceLimit::class);
        (new DecodeBudget(new DecodeLimits(maxDimension: PHP_INT_MAX)))->dimensions(PHP_INT_MAX, PHP_INT_MAX, 1);
    }
}
