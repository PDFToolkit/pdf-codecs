<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Arithmetic;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/**
 * MQ decoding, ISO/IEC 15444-1 Annex C; also used by JBIG2.
 * Adapted from Mozilla PDF.js arithmetic_decoder.js, copyright 2012 Mozilla Foundation,
 * Apache-2.0, revision ce87167432819f85df49b6b16c7a78556e9a4ee0.
 * Bounds, explicit budgets and PHP 64-bit state are local adaptations.
 */
final class MqDecoder
{
    /** @var list<array{int, int, int, int}> Qe, next MPS, next LPS, switch MPS. */
    private const STATES = [
        [0x5601, 1, 1, 1],
        [0x3401, 2, 6, 0],
        [0x1801, 3, 9, 0],
        [0x0ac1, 4, 12, 0],
        [0x0521, 5, 29, 0],
        [0x0221, 38, 33, 0],
        [0x5601, 7, 6, 1],
        [0x5401, 8, 14, 0],
        [0x4801, 9, 14, 0],
        [0x3801, 10, 14, 0],
        [0x3001, 11, 17, 0],
        [0x2401, 12, 18, 0],
        [0x1c01, 13, 20, 0],
        [0x1601, 29, 21, 0],
        [0x5601, 15, 14, 1],
        [0x5401, 16, 14, 0],
        [0x5101, 17, 15, 0],
        [0x4801, 18, 16, 0],
        [0x3801, 19, 17, 0],
        [0x3401, 20, 18, 0],
        [0x3001, 21, 19, 0],
        [0x2801, 22, 19, 0],
        [0x2401, 23, 20, 0],
        [0x2201, 24, 21, 0],
        [0x1c01, 25, 22, 0],
        [0x1801, 26, 23, 0],
        [0x1601, 27, 24, 0],
        [0x1401, 28, 25, 0],
        [0x1201, 29, 26, 0],
        [0x1101, 30, 27, 0],
        [0x0ac1, 31, 28, 0],
        [0x09c1, 32, 29, 0],
        [0x08a1, 33, 30, 0],
        [0x0521, 34, 31, 0],
        [0x0441, 35, 32, 0],
        [0x02a1, 36, 33, 0],
        [0x0221, 37, 34, 0],
        [0x0141, 38, 35, 0],
        [0x0111, 39, 36, 0],
        [0x0085, 40, 37, 0],
        [0x0049, 41, 38, 0],
        [0x0025, 42, 39, 0],
        [0x0015, 43, 40, 0],
        [0x0009, 44, 41, 0],
        [0x0005, 45, 42, 0],
        [0x0001, 45, 43, 0],
        [0x5601, 46, 46, 0],
    ];
    private int $position;
    private int $high;
    private int $low = 0;
    private int $available = 0;
    private int $interval = 0x8000;

    public function __construct(private readonly string $bytes, int $start, private readonly int $end, private readonly DecodeBudget $budget)
    {
        if ($start < 0 || $end > strlen($bytes) || $start >= $end) {
            throw new MalformedImage('An MQ segment must have a nonempty bounded byte range.');
        }
        $this->position = $start;
        $this->high = ord($bytes[$start]);
        $this->byteIn();
        $this->high = (($this->high << 7) & 0xffff) | (($this->low >> 9) & 0x7f);
        $this->low = ($this->low << 7) & 0xffff;
        $this->available -= 7;
    }

    public function readBit(ContextBuffer $contexts, int $context): int
    {
        $this->budget->work();
        $packed = $contexts->get($context);
        $state = $packed >> 1;
        $mps = $packed & 1;
        [$qe, $nextMps, $nextLps, $switch] = self::STATES[$state];
        $interval = $this->interval - $qe;
        if ($this->high < $qe) {
            if ($interval < $qe) {
                $decision = $mps;
                $state = $nextMps;
            } else {
                $decision = $mps ^ 1;
                if ($switch === 1) {
                    $mps = $decision;
                }
                $state = $nextLps;
            }
            $interval = $qe;
        } else {
            $this->high -= $qe;
            if (($interval & 0x8000) !== 0) {
                $this->interval = $interval;
                return $mps;
            }
            if ($interval < $qe) {
                $decision = $mps ^ 1;
                if ($switch === 1) {
                    $mps = $decision;
                }
                $state = $nextLps;
            } else {
                $decision = $mps;
                $state = $nextMps;
            }
        }
        do {
            if ($this->available === 0) {
                $this->byteIn();
            }
            $interval <<= 1;
            $this->high = (($this->high << 1) & 0xffff) | (($this->low >> 15) & 1);
            $this->low = ($this->low << 1) & 0xffff;
            --$this->available;
        } while (($interval & 0x8000) === 0);
        $this->interval = $interval;
        $contexts->set($context, $state, $mps);
        return $decision;
    }

    private function byteIn(): void
    {
        $this->budget->work();
        $current = $this->position < $this->end ? ord($this->bytes[$this->position]) : 0xff;
        $next = $this->position + 1 < $this->end ? ord($this->bytes[$this->position + 1]) : 0xff;
        if ($current === 0xff) {
            if ($next > 0x8f) {
                // Marker/end padding is prescribed by BYTEIN and never reads beyond this segment.
                $this->low += 0xff00;
                $this->available = 8;
            } else {
                ++$this->position;
                $this->low += $next << 9;
                $this->available = 7;
            }
        } else {
            ++$this->position;
            $this->low += $next << 8;
            $this->available = 8;
        }
        if ($this->low > 0xffff) {
            $this->high += $this->low >> 16;
            $this->low &= 0xffff;
        }
    }
}
