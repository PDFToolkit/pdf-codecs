<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** Canonical codes from ITU T.81 Annex C; no recursively allocated tree. @internal */
final readonly class HuffmanTable
{
    /** @var array<int, int> */
    private array $symbols;

    /**
     * @param list<int> $lengths
     * @param list<int> $values
     */
    public function __construct(array $lengths, array $values, DecodeBudget $budget)
    {
        $budget->reserve(4096 + count($values) * 128);
        $code = $index = 0;
        $symbols = [];
        foreach ($lengths as $i => $count) {
            $bits = $i + 1;
            if ($code + $count >= (1 << $bits) && $count > 0) {
                throw new MalformedImage('Oversubscribed JPEG Huffman table or reserved all-ones code.');
            }
            for ($j = 0; $j < $count; ++$j) {
                $symbols[(1 << $bits) | $code++] = $values[$index++];
            }
            $code <<= 1;
        }
        if ($index === 0 || $index !== count($values)) {
            throw new MalformedImage('Empty or inconsistent JPEG Huffman table.');
        }
        $this->symbols = $symbols;
    }

    public function decode(EntropyBits $bits): int
    {
        $code = 1;
        for ($length = 1; $length <= 16; ++$length) {
            $code = ($code << 1) | $bits->bit();
            if (isset($this->symbols[$code])) {
                return $this->symbols[$code];
            }
        }
        throw new MalformedImage('Invalid JPEG Huffman code.');
    }
}
