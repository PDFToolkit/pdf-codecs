<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Tests;

use PDFToolkit\Codecs\AlphaType;
use PDFToolkit\Codecs\ChannelDefinition;
use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\ColorInformation;
use PDFToolkit\Codecs\ColorSpecification;
use PDFToolkit\Codecs\ComponentPlane;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\DecodedImage;
use PDFToolkit\Codecs\Jpeg2000\Jpeg2000Decoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ColorMetadataContractTest extends TestCase
{
    #[DataProvider('invalidContracts')]
    public function testImpossiblePublicMetadataContractsAreRejected(\Closure $construct): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $construct();
    }

    public static function invalidContracts(): iterable
    {
        $spec = new ColorSpecification(1, 0, 0, pack('N', 16), 16);
        $plane = new ComponentPlane(1, 1, 8, false, "\x00");
        yield 'untyped colour alternatives' => [static fn () => new ColorInformation(specifications: [new \stdClass()])];
        yield 'sparse alternatives' => [static fn () => new ColorInformation(specifications: [2 => $spec])];
        yield 'selected index negative' => [static fn () => new ColorInformation(specifications: [$spec], selectedSpecification: -1)];
        yield 'selected index outside' => [static fn () => new ColorInformation(specifications: [$spec], selectedSpecification: 1)];
        yield 'selected enum disagrees' => [static fn () => new ColorInformation(enumeratedSpace: 17, specifications: [$spec], selectedSpecification: 0)];
        yield 'nonfinite parameter' => [static fn () => new ColorInformation(parameters: [INF])];
        yield 'nonnumeric parameter' => [static fn () => new ColorInformation(parameters: ['1'])];
        yield 'enum payload disagrees' => [static fn () => new ColorSpecification(1, 0, 0, pack('N', 16), 17)];
        yield 'ICC payload disagrees' => [static fn () => new ColorSpecification(2, 0, 0, 'profile', iccProfile: 'other')];
        yield 'precedence outside signed byte' => [static fn () => new ColorSpecification(1, 128, 0, pack('N', 16), 16)];
        yield 'reserved channel type' => [static fn () => new ChannelDefinition(0, 3, 0, 0)];
        yield 'negative channel' => [static fn () => new ChannelDefinition(-1, 0, 1, 0)];
        yield 'untyped channel list' => [static fn () => new DecodedImage(1, 1, [$plane], channelDefinitions: [new \stdClass()])];
        yield 'channel outside image' => [static fn () => new DecodedImage(1, 1, [$plane], channelDefinitions: [new ChannelDefinition(1, 0, 1, 0)])];
        yield 'association outside image' => [static fn () => new DecodedImage(1, 1, [$plane], channelDefinitions: [new ChannelDefinition(0, 0, 2, 0)])];
        yield 'output channel outside image' => [static fn () => new DecodedImage(1, 1, [$plane], channelDefinitions: [new ChannelDefinition(0, 0, 1, 1)])];
        yield 'alpha disagrees' => [static fn () => new DecodedImage(1, 1, [$plane], channelDefinitions: [new ChannelDefinition(0, 1, 0, 0)])];
        yield 'chroma key count' => [static fn () => new DecodedImage(1, 1, [$plane], chromaKey: [0, 1])];
        yield 'chroma key precision' => [static fn () => new DecodedImage(1, 1, [$plane], chromaKey: [256])];
        yield 'chroma key type' => [static fn () => new DecodedImage(1, 1, [$plane], chromaKey: [0.0])];
    }

}
