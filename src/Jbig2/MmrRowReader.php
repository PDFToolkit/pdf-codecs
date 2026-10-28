<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\DecodeBudget;

/** Adapted from PDFToolkit Reader CCITT, Copyright PDFToolkit contributors, MIT.
 * T.4/T.6 Huffman, pass, horizontal and vertical scanline decoding.
 */
final class MmrRowReader
{
    private int $transitions = 0;

    public function __construct(private readonly \PDFToolkit\Codecs\DecodeLimits $limits, private readonly MmrCodes $codes = new MmrCodes())
    {
    }

    public function transitions(): int
    {
        return $this->transitions;
    }

    public function read(MmrBits $bits, int $columns, MmrRow $reference, DecodeBudget $budget): MmrRow
    {
        $position = 0;
        $white = true;
        $initial = true;
        $referenceIndex = 0;
        $changes = [];
        while ($position < $columns) {
            while (isset($reference->changes[$referenceIndex]) && ($reference->changes[$referenceIndex] < $position || !$initial && $reference->changes[$referenceIndex] === $position)) {
                ++$referenceIndex;
            }
            $bIndex = $referenceIndex + ($referenceIndex % 2 === ($white ? 0 : 1) ? 0 : 1);
            $b1 = $reference->changes[$bIndex] ?? $columns;
            $b2 = $reference->changes[$bIndex + 1] ?? $columns;
            $mode = $this->mode($bits);
            if ($mode === 'pass') {
                if ($b2 <= $position) {
                    throw new MalformedImage('JBIG2 MMR pass mode must advance its coding position.');
                }
                $position = $b2;
            } elseif ($mode === 'horizontal') {
                $position += $this->run($bits, $white, $columns - $position);
                $this->change($changes, $position, $budget);
                $position += $this->run($bits, !$white, $columns - $position);
                $this->change($changes, $position, $budget);
            } else {
                $next = $b1 + $mode;
                if ($next < $position || $next > $columns) {
                    throw new MalformedImage('JBIG2 MMR vertical mode lies outside its coding row.');
                }
                $position = $next;
                $this->change($changes, $position, $budget);
                $white = !$white;
            }
            $initial = false;
        }
        return new MmrRow($columns, $changes);
    }

    private function run(MmrBits $bits, bool $white, int $maximum): int
    {
        $table = $white ? $this->codes->white : $this->codes->black;
        $length = 0;
        do {
            $code = 'b';
            $run = null;
            for ($width = 1; $width <= 13; ++$width) {
                $code .= (string) $bits->read();
                if (isset($table[$code])) {
                    $run = $table[$code];
                    break;
                }
            }
            if ($run === null) {
                throw new MalformedImage('JBIG2 MMR contains an invalid Huffman run code.');
            }
            if ($run > $maximum - $length) {
                throw new MalformedImage('JBIG2 MMR run lengths exceed the declared Columns.');
            }
            $length += $run;
        } while ($run >= 64);
        return $length;
    }

    /**
     * @return int|'pass'|'horizontal'
     */
    private function mode(MmrBits $bits): int|string
    {
        $codes = ['1' => 0, '011' => 1, '010' => -1, '000011' => 2, '000010' => -2, '0000011' => 3, '0000010' => -3, '0001' => 'pass', '001' => 'horizontal'];
        $code = '';
        for ($width = 1; $width <= 7; ++$width) {
            $code .= (string) $bits->read();
            if (isset($codes[$code])) {
                return $codes[$code];
            }
        }
        if ($code === '0000001') {
            throw new MalformedImage('T.88 section 6.2.6 prohibits T.6 extension modes in JBIG2 MMR.');
        }
        throw new MalformedImage('JBIG2 MMR contains an invalid two-dimensional mode.');
    }

    /**
     * @param list<int> $changes
     */
    private function change(array &$changes, int $position, DecodeBudget $budget): void
    {
        $last = array_key_last($changes);
        if ($last !== null && $changes[$last] === $position) {
            array_pop($changes);
            return;
        }
        if (count($changes) >= $this->limits->maxWork) {
            throw new MalformedImage('JBIG2 MMR exceeds its scanline transition budget.');
        }
        $budget->reserve(32);
        ++$this->transitions;
        $changes[] = $position;
    }
}
