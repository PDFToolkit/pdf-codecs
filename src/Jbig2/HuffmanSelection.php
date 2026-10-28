<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Standard/custom selection order, including Huffman-coded refinement substreams.
 */
final readonly class HuffmanSelection
{
    public function __construct(private DecodeBudget $budget, private StandardTables $standard)
    {
    }

    /**
     * @param list<HuffmanTable> $custom
     * @return array<string,HuffmanTable>
     */
    public function dictionary(int $flags, array $custom): array
    {
        $index = 0;
        $tables = [
            'DH' => $this->choose(($flags >> 2) & 3, [4, 5], $custom, $index),
            'DW' => $this->choose(($flags >> 4) & 3, [2, 3], $custom, $index),
            'BMSIZE' => ($flags & 64) ? $this->custom($custom, $index) : $this->standard->get(1),
            'AGGINST' => ($flags & 128) ? $this->custom($custom, $index) : $this->standard->get(1),
            'EX' => $this->standard->get(1),
        ];
        $this->validate($tables, 'DW', count($custom), $index);
        return $tables;
    }

    /**
     * @param list<HuffmanTable> $custom
     * @return array<string,HuffmanTable>
     */
    public function text(int $flags, bool $refinement, array $custom, BitInput $input, int $symbols): array
    {
        $tables = ['ID' => $this->identifiers($input, $symbols)];
        $index = 0;
        $tables['FS'] = $this->choose($flags & 3, [6, 7], $custom, $index);
        $tables['DS'] = $this->choose(($flags >> 2) & 3, [8, 9, 10], $custom, $index);
        $tables['DT'] = $this->choose(($flags >> 4) & 3, [11, 12, 13], $custom, $index);
        if ($refinement) {
            foreach (['RDW', 'RDH', 'RDX', 'RDY'] as $offset => $name) {
                $tables[$name] = $this->choose(($flags >> (6 + $offset * 2)) & 3, [14, 15], $custom, $index);
            }
            $tables['RSIZE'] = ($flags & 0x4000) ? $this->custom($custom, $index) : $this->standard->get(1);
        }
        $this->validate($tables, 'DS', count($custom), $index);
        return $tables;
    }

    /**
     * @return array<string,HuffmanTable>
     */
    public function aggregate(): array
    {
        return ['FS' => $this->standard->get(6), 'DS' => $this->standard->get(8), 'DT' => $this->standard->get(11),
            'RDW' => $this->standard->get(15), 'RDH' => $this->standard->get(15), 'RDX' => $this->standard->get(15), 'RDY' => $this->standard->get(15), 'RSIZE' => $this->standard->get(1)];
    }

    /** @param array<string,HuffmanTable> $tables */
    private function validate(array $tables, string $oob, int $count, int $used): void
    {
        if ($count !== $used) {
            throw new MalformedImage('The JBIG2 custom table reference count does not match its selectors.');
        }
        foreach ($tables as $name => $table) {
            if ($name !== 'ID' && $table->hasOutOfBand !== ($name === $oob)) {
                throw new MalformedImage('A JBIG2 Huffman table has incompatible OOB capability.');
            }
        }
    }

    public function customTable(BitInput $input): HuffmanTable
    {
        $flags = $input->unsigned(1);
        if (($flags & 0x80) !== 0) {
            throw new MalformedImage('Reserved JBIG2 custom table flag.');
        }
        $low = $input->signed(4);
        $high = $input->signed(4);
        if ($low >= $high) {
            throw new MalformedImage('Invalid JBIG2 custom Huffman range.');
        }
        $prefixBits = (($flags >> 1) & 7) + 1;
        $rangeBits = (($flags >> 4) & 7) + 1;
        $lines = [];
        for ($current = $low; $current < $high;) {
            $this->budget->reserve(128);
            $prefix = $input->bits($prefixBits);
            $range = $input->bits($rangeBits);
            if ($range > 32) {
                throw new MalformedImage('JBIG2 custom Huffman range exceeds 32 bits.');
            }
            $lines[] = [$current, $prefix, $range, 0];
            $current += 1 << $range;
        }
        $lines[] = [$low - 1, $input->bits($prefixBits), 32, 0, 'lower'];
        $lines[] = [$high, $input->bits($prefixBits), 32, 0];
        if (($flags & 1) !== 0) {
            $lines[] = [$input->bits($prefixBits), 0];
        }
        return new HuffmanTable($lines, false, $this->budget);
    }

    private function identifiers(BitInput $input, int $symbols): HuffmanTable
    {
        $this->budget->reserve($symbols * 128 + 35 * 128);
        $runs = [];
        for ($index = 0; $index < 35; ++$index) {
            $runs[] = [$index, $input->bits(4), 0, 0];
        }
        $table = new HuffmanTable($runs, false, $this->budget);
        $lines = [];
        while (count($lines) < $symbols) {
            $length = $table->required($input);
            $repeat = 1;
            if ($length >= 32) {
                if ($length === 32) {
                    if ($lines === []) {
                        throw new MalformedImage('A JBIG2 repeated ID code requires a predecessor.');
                    }
                    $repeat = $input->bits(2) + 3;
                    $length = $lines[count($lines) - 1][1];
                } elseif ($length === 33 || $length === 34) {
                    $repeat = $input->bits($length === 33 ? 3 : 7) + ($length === 33 ? 3 : 11);
                    $length = 0;
                } else {
                    throw new MalformedImage('Invalid JBIG2 symbol code run.');
                }
            }
            if ($repeat > $symbols - count($lines)) {
                throw new MalformedImage('JBIG2 symbol code run exceeds its declared table.');
            }
            for ($index = 0; $index < $repeat; ++$index) {
                $lines[] = [count($lines), $length, 0, 0];
            }
        }
        $input->align();
        return new HuffmanTable($lines, false, $this->budget);
    }

    /**
     * @param list<int> $numbers
     * @param list<HuffmanTable> $custom
     */
    private function choose(int $selector, array $numbers, array $custom, int &$index): HuffmanTable
    {
        if ($selector === 3) {
            return $this->custom($custom, $index);
        }
        return $this->standard->get($numbers[$selector] ?? throw new MalformedImage('Reserved JBIG2 Huffman selector.'));
    }

    /**
     * @param list<HuffmanTable> $custom
     */
    private function custom(array $custom, int &$index): HuffmanTable
    {
        return $custom[$index++] ?? throw new MalformedImage('A referred JBIG2 custom Huffman table is missing.');
    }
}
