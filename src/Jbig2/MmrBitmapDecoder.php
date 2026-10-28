<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** T.88 6.2.6: bounded T.6 rows, prohibited extensions, optional/required EOFB. */
final readonly class MmrBitmapDecoder
{
    public function __construct(private DecodeBudget $budget)
    {
    }

    public function decode(BitInput $input, int $width, int $height, bool $endOfBlock): Bitmap
    {
        $bitmap = new Bitmap($width, $height, $this->budget);
        $bits = new MmrBits($input);
        $this->budget->reserve(32768); // Bounded decoded Huffman lookup tables.
        $reader = new MmrRowReader($this->budget->limits);
        $reference = new MmrRow($width);
        for ($y = 0; $y < $height; ++$y) {
            $row = $reader->read($bits, $width, $reference, $this->budget);
            $this->budget->reserve(intdiv($width + 7, 8));
            $bytes = $row->bytes(true);
            $this->budget->work($width);
            for ($x = 0; $x < $width; ++$x) {
                $bitmap->set($x, $y, (ord($bytes[intdiv($x, 8)]) >> (7 - ($x & 7))) & 1);
            }
            $reference = $row;
        }
        if ($bits->peek(24) === 0x001001) {
            $bits->read(24);
        } elseif ($endOfBlock) {
            throw new MalformedImage('JBIG2 MMR bit-plane is missing its required EOFB.');
        }
        // Unlike the standalone PDF fax filter, T.88 permits skipping these bits.
        $input->align();
        return $bitmap;
    }
}
