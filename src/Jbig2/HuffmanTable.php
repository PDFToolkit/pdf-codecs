<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Annex B canonical codes, bounded without a recursive tree; PDF.js Apache-2.0 adaptation.
 */
final readonly class HuffmanTable
{
    /** @var array<int, array<int, array{int, int, bool, bool}>>
     */
    private array $codes;
    private int $maximum;
    public bool $hasOutOfBand;

    /**
     * @param list<array<int, int|string>> $lines [low,length,range,code,lower?] or [length,code] for OOB
     */
    public function __construct(array $lines, bool $explicit, DecodeBudget $budget)
    {
        $budget->reserve(count($lines) * 256);
        $histogram = [];
        $parsed = [];
        $maximum = 0;
        foreach ($lines as $line) {
            $oob = count($line) === 2;
            $length = $line[$oob ? 0 : 1];
            $range = $oob ? 0 : $line[2];
            if (!is_int($length) || !is_int($range) || $length < 0 || $length > 32 || $range < 0 || $range > 32) {
                throw new MalformedImage('Invalid JBIG2 Huffman prefix/range length.');
            }
            $maximum = max($maximum, $length);
            $histogram[$length] = ($histogram[$length] ?? 0) + 1;
            $parsed[] = [$length, $oob ? 0 : $line[0], $range, $line[$oob ? 1 : 3], ($line[4] ?? '') === 'lower', $oob];
        }
        $next = [];
        $first = 0;
        $histogram[0] = 0;
        for ($length = 1; $length <= $maximum; ++$length) {
            $first = ($first + ($histogram[$length - 1] ?? 0)) << 1;
            if ($first + ($histogram[$length] ?? 0) > (1 << $length)) {
                throw new MalformedImage('Oversubscribed JBIG2 Huffman table.');
            }
            $next[$length] = $first;
        }
        $codes = [];
        $hasOutOfBand = false;
        foreach ($parsed as [$length, $low, $range, $code, $lower, $oob]) {
            if ($length === 0) {
                continue;
            }
            $code = $explicit ? $code : $next[$length]++;
            if (!is_int($low) || !is_int($code) || $code < 0 || $code >= (1 << $length) || isset($codes[$length][$code])) {
                throw new MalformedImage('Invalid or duplicate JBIG2 Huffman code.');
            }
            for ($short = 1; $short < $length; ++$short) {
                if (isset($codes[$short][$code >> ($length - $short)])) {
                    throw new MalformedImage('JBIG2 Huffman code overlaps another prefix.');
                }
            }
            foreach ($codes as $long => $existing) {
                if ($long > $length) {
                    foreach ($existing as $prefix => $_) {
                        if (($prefix >> ($long - $length)) === $code) {
                            throw new MalformedImage('JBIG2 Huffman code overlaps another prefix.');
                        }
                    }
                }
            }
            $hasOutOfBand = $hasOutOfBand || $oob;
            $codes[$length][$code] = [$low, $range, $lower, $oob];
        }
        $this->codes = $codes;
        $this->maximum = $maximum;
        $this->hasOutOfBand = $hasOutOfBand;
    }

    public function decode(BitInput $input): ?int
    {
        $code = 0;
        for ($length = 1; $length <= $this->maximum; ++$length) {
            $code = ($code << 1) | $input->bit();
            if (isset($this->codes[$length][$code])) {
                [$low, $range, $lower, $oob] = $this->codes[$length][$code];
                if ($oob) {
                    return null;
                }
                $offset = $input->bits($range);
                return $low + ($lower ? -$offset : $offset);
            }
        }
        throw new MalformedImage('Invalid JBIG2 Huffman bit sequence.');
    }

    public function required(BitInput $input): int
    {
        return $this->decode($input) ?? throw new MalformedImage('Unexpected JBIG2 Huffman OOB value.');
    }
}
