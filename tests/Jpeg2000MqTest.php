<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Tests;

use PDFToolkit\Codecs\Arithmetic\ContextBuffer;
use PDFToolkit\Codecs\Arithmetic\MqDecoder;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PHPUnit\Framework\TestCase;

final class Jpeg2000MqTest extends TestCase
{
    public function testDecisionBitsAndContextTransitionsMatchTheAttributedReference(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__ . '/Fixtures/mq-reference.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            $bytes = hex2bin($case['bytes']);
            $budget = new DecodeBudget();
            $contexts = new ContextBuffer(64, $budget);
            $decoder = new MqDecoder($bytes, 0, strlen($bytes), $budget);
            $bits = '';
            foreach ($case['positions'] as $context) {
                $bits .= $decoder->readBit($contexts, $context);
            }
            self::assertSame($case['bits'], $bits);
            self::assertSame($case['states'], array_map($contexts->get(...), range(0, 63)));
        }
    }

    public function testBytesAfterTheDeclaredEndNeverAffectDecisions(): void
    {
        $outputs = [];
        foreach (["\x12\xff\x00", "\x12\xff\xac"] as $bytes) {
            $budget = new DecodeBudget();
            $decoder = new MqDecoder($bytes, 0, 2, $budget);
            $contexts = new ContextBuffer(1, $budget);
            $bits = '';
            for ($i = 0; $i < 100; ++$i) {
                $bits .= $decoder->readBit($contexts, 0);
            }
            $outputs[] = $bits;
        }
        self::assertSame($outputs[0], $outputs[1]);
    }

    public function testContextStateAndIndexAreBounded(): void
    {
        $contexts = new ContextBuffer(2, new DecodeBudget());
        $contexts->set(1, 46, 1);
        self::assertSame(93, $contexts->get(1));
        $contexts->reset();
        self::assertSame(0, $contexts->get(1));
        $this->expectException(MalformedImage::class);
        $contexts->set(2, 0, 0);
    }

    public function testVirtualMarkerPaddingStillConsumesTheExplicitWorkBudget(): void
    {
        $budget = new DecodeBudget(new DecodeLimits(maxWork: 5));
        $contexts = new ContextBuffer(1, $budget);
        $decoder = new MqDecoder("\xff\xac", 0, 2, $budget);
        $this->expectException(ResourceLimit::class);
        for ($i = 0; $i < 6; ++$i) {
            $decoder->readBit($contexts, 0);
        }
    }

    public function testContextAllocationIsCheckedBeforeItIsMade(): void
    {
        $this->expectException(ResourceLimit::class);
        new ContextBuffer(2, new DecodeBudget(new DecodeLimits(maxMemoryBytes: 1)));
    }
}
