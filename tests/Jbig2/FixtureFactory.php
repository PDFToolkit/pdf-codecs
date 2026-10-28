<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Tests\Jbig2;

/** Test framing encoder; it never calls the decoder under test. */
final readonly class FixtureFactory
{
    public function segment(int $number, int $type, string $data = '', int $page = 1, array $references = [], bool $retained = true, bool $deferred = false): string
    {
        $count = count($references);
        $flags = $type | ($page > 255 ? 64 : 0) | ($deferred ? 128 : 0);
        $keep = (1 << ($count + 1)) - 1 - ($retained ? 0 : 1);
        $header = pack('NCC', $number, $flags, $count < 5 ? ($count << 5) | $keep : 0xe0);
        if ($count >= 5) {
            $header .= substr(pack('N', $count), 1) . chr($keep);
        }
        foreach ($references as $reference) {
            $header .= $number <= 256 ? chr($reference) : ($number <= 65536 ? pack('n', $reference) : pack('N', $reference));
        }
        return $header . ($page <= 255 ? chr($page) : pack('N', $page)) . pack('N', strlen($data)) . $data;
    }

    public function page(int $width = 19, int $height = 11, int $flags = 64, int $striping = 0): string
    {
        return pack('NNNNCn', $width, $height, 0, 0, $flags, $striping);
    }

    /** @return list<array{number:int,type:int,page:int,header:string,body:string}> */
    public function segments(string $bytes): array
    {
        $segments = [];
        for ($offset = 0; $offset < strlen($bytes);) {
            $start = $offset;
            $number = unpack('N', substr($bytes, $offset, 4))[1];
            $flags = ord($bytes[$offset + 4]);
            $count = ord($bytes[$offset + 5]) >> 5;
            $offset += 6 + $count * ($number <= 256 ? 1 : ($number <= 65536 ? 2 : 4));
            $pageSize = ($flags & 64) !== 0 ? 4 : 1;
            $page = $pageSize === 1 ? ord($bytes[$offset]) : unpack('N', substr($bytes, $offset, 4))[1];
            $offset += $pageSize;
            $length = unpack('N', substr($bytes, $offset, 4))[1];
            $offset += 4;
            $segments[] = ['number' => $number, 'type' => $flags & 63, 'page' => $page, 'header' => substr($bytes, $start, $offset - $start), 'body' => substr($bytes, $offset, $length)];
            $offset += $length;
        }
        return $segments;
    }

    public function fixture(string $name): string
    {
        return file_get_contents(__DIR__ . '/Fixtures/' . $name);
    }
}
