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

final class Jpeg2000MetadataTest extends TestCase
{
    public function testEveryAlternativeAndTheChosenColourSpecificationArePreserved(): void
    {
        $image = self::decode('color-alternatives.jpx');
        self::assertSame('Lab', $image->color->space);
        self::assertSame(14, $image->color->enumeratedSpace);
        self::assertSame(0, $image->color->selectedSpecification);
        self::assertSame([100, 0, 170, 128, 200, 96, 0x443530], $image->color->parameters);
        self::assertCount(2, $image->color->specifications);
        self::assertSame([5, 1], array_map(static fn (ColorSpecification $s): int => $s->precedence, $image->color->specifications));
        self::assertSame([1, 2], array_map(static fn (ColorSpecification $s): int => $s->approximation, $image->color->specifications));
        self::assertSame(pack('N', 16), $image->color->specifications[1]->methodData);
    }

    public function testTheIccProfileIsRetainedByteForByte(): void
    {
        $color = self::decode('icc-gray.jp2')->color;
        self::assertSame('ICC', $color->space);
        self::assertSame(file_get_contents(__DIR__ . '/Fixtures/jpx-gray.icc'), $color->iccProfile);
        self::assertSame($color->iccProfile, $color->specifications[0]->methodData);
        self::assertSame(2, $color->specifications[0]->method);
    }

    public function testChannelReorderingRetainsOriginalIndicesAndAlphaAssociation(): void
    {
        $image = self::decode('channel-order.jp2');
        self::assertSame([2, 1, 0, 3], array_map(static fn (ChannelDefinition $d): int => $d->outputChannel, $image->channelDefinitions));
        self::assertSame([0, 1, 2, 3], array_map(static fn (ChannelDefinition $d): int => $d->channel, $image->channelDefinitions));
        self::assertSame([3, 2, 1, 0], array_map(static fn (ChannelDefinition $d): int => $d->association, $image->channelDefinitions));
        self::assertSame(AlphaType::Unassociated, $image->components[3]->alpha);
    }

    public function testInternalCrossReferenceAndOpacityRemainExplicit(): void
    {
        self::assertSame('Gray', self::decode('internal-cross-reference.jpx')->color->space);
        self::assertSame(AlphaType::Unassociated, self::decode('opacity-0.jpx')->components[3]->alpha);
        self::assertSame(AlphaType::Associated, self::decode('opacity-1.jpx')->components[3]->alpha);
        $key = self::decode('chroma-key.jpx');
        self::assertSame([1, 2, 3, 4], $key->chromaKey);
        self::assertSame([AlphaType::None, AlphaType::None, AlphaType::None, AlphaType::None], array_map(static fn (ComponentPlane $p): AlphaType => $p->alpha, $key->components));
    }

    private static function decode(string $name): DecodedImage
    {
        return (new Jpeg2000Decoder())->decode(new DecodeRequest(Codec::Jpeg2000, file_get_contents(__DIR__ . '/Fixtures/jpx/' . $name)));
    }
}
