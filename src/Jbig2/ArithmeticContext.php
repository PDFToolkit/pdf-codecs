<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\Arithmetic\MqDecoder;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Annex A integer/IAID procedures; adapted from PDF.js ce871674, Apache-2.0. */
final class ArithmeticContext
{
    private ?MqDecoder $decoder = null;
    private readonly ArithmeticStates $states;

    public function __construct(public readonly BitInput $input, private readonly DecodeBudget $budget, ?ArithmeticStates $states = null)
    {
        $this->states = $states ?? new ArithmeticStates();
    }

    public function bit(string $name, int $context, int $size = 65536): int
    {
        $this->decoder ??= new MqDecoder($this->input->bytes, $this->input->position, $this->input->end, $this->budget);
        return $this->decoder->readBit($this->states->context($name, $size, $this->budget), $context);
    }

    public function integer(string $procedure): ?int
    {
        $previous = 1;
        $sign = $this->integerBits($procedure, 1, $previous);
        $ranges = [[2, 0], [4, 4], [6, 20], [8, 84], [12, 340], [32, 4436]];
        $range = 0;
        while ($range < 5 && $this->integerBits($procedure, 1, $previous) !== 0) {
            ++$range;
        }
        [$bits, $offset] = $ranges[$range];
        $value = $this->integerBits($procedure, $bits, $previous) + $offset;
        if ($sign !== 0 && $value === 0) {
            return null;
        }
        $value = $sign ? -$value : $value;
        if ($value < -2147483648 || $value > 2147483647) {
            throw new MalformedImage('JBIG2 arithmetic integer exceeds its signed 32-bit range.');
        }
        return $value;
    }

    public function required(string $procedure): int
    {
        return $this->integer($procedure) ?? throw new MalformedImage('Unexpected JBIG2 arithmetic OOB value.');
    }

    public function identifier(int $length): int
    {
        if ($length < 0 || $length > 31) {
            throw new MalformedImage('Invalid JBIG2 symbol identifier length.');
        }
        $previous = 1;
        for ($index = 0; $index < $length; ++$index) {
            $previous = ($previous << 1) | $this->bit('IAID', $previous, 1 << $length);
        }
        return $previous - (1 << $length);
    }

    /** Copy only the retained bitmap states; integer contexts are segment-local. */
    public function useBitmapContexts(self $source): void
    {
        $this->states->copyBitmaps($source->states, $this->budget);
    }

    public function substream(BitInput $input): self
    {
        return new self($input, $this->budget, $this->states);
    }

    private function integerBits(string $procedure, int $length, int &$previous): int
    {
        $value = 0;
        for ($index = 0; $index < $length; ++$index) {
            $bit = $this->bit($procedure, $previous, 512);
            $previous = $previous < 256 ? ($previous << 1) | $bit : ((($previous << 1) | $bit) & 511) | 256;
            $value = ($value << 1) | $bit;
        }
        return $value;
    }
}
