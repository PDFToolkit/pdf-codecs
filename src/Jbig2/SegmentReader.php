<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;
use PDFToolkit\Codecs\ResourceLimit;
use PDFToolkit\Codecs\UnsupportedFeature;

/** T.88 7.2 and Annex D: sequential, random access and PDF embedded organizations.
 */
final class SegmentReader
{
    private int $count = 0;

    public function __construct(private readonly DecodeBudget $budget)
    {
    }

    /**
     * @return list<Segment>
     */
    public function read(string $bytes, bool $globals = false): array
    {
        $input = new BitInput($bytes, 0, strlen($bytes), $this->budget);
        $random = false;
        if (str_starts_with($bytes, "\x97JB2\r\n\x1a\n")) {
            if ($globals) {
                throw new MalformedImage('JBIG2 globals must use embedded organization.');
            }
            $input->position = 8;
            $flags = $input->unsigned(1);
            if (($flags & 0xf8) !== 0) {
                throw new UnsupportedFeature('Unsupported JBIG2 file-header extension flags.');
            }
            $random = ($flags & 1) === 0;
            if (($flags & 2) === 0 && $input->unsigned(4) !== 1) {
                throw new UnsupportedFeature('An image decoding request requires exactly one JBIG2 page.');
            }
        }
        $headers = [];
        $segments = [];
        while ($input->remaining() > 0) {
            if (++$this->count > $this->budget->limits->maxSegments) {
                throw new ResourceLimit('JBIG2 segment count exceeds its configured limit.');
            }
            $this->budget->reserve(256);
            $number = $input->unsigned(4);
            $flags = $input->unsigned(1);
            $type = $flags & 63;
            if (!in_array($type, [0, 4, 6, 7, 16, 20, 22, 23, 36, 38, 39, 40, 42, 43, 48, 49, 50, 51, 52, 53, 62], true)) {
                throw new UnsupportedFeature('Unsupported JBIG2 segment type ' . $type . '.');
            }
            $countFlags = $input->unsigned(1);
            $count = $countFlags >> 5;
            $retained = [];
            if ($count === 7) {
                $count = (($countFlags & 31) << 24) | $input->unsigned(3);
                if ($count > $this->budget->limits->maxSegments) {
                    throw new ResourceLimit('JBIG2 reference count exceeds its configured limit.');
                }
                $this->budget->reserve(($count + 1) * 32);
                for ($index = 0; $index <= $count;) {
                    $value = $input->unsigned(1);
                    for ($bit = 0; $bit < 8 && $index <= $count; ++$bit, ++$index) {
                        $retained[] = (($value >> $bit) & 1) !== 0;
                    }
                    if (($value >> $bit) !== 0) {
                        throw new MalformedImage('Unused JBIG2 retention flags must be zero.');
                    }
                }
            } elseif ($count <= 4) {
                for ($index = 0; $index <= $count; ++$index) {
                    $retained[] = (($countFlags >> $index) & 1) !== 0;
                }
                if (($countFlags & 31) >> ($count + 1) !== 0) {
                    throw new MalformedImage('Unused JBIG2 retention flags must be zero.');
                }
            } else {
                throw new MalformedImage('Reserved JBIG2 reference count.');
            }
            $this->budget->reserve($count * 32);
            $references = [];
            for ($index = 0; $index < $count; ++$index) {
                $reference = $input->unsigned($number <= 256 ? 1 : ($number <= 65536 ? 2 : 4));
                if ($reference >= $number) {
                    throw new MalformedImage('JBIG2 segments may refer only to preceding segment numbers.');
                }
                $references[] = $reference;
            }
            $page = $input->unsigned(($flags & 64) !== 0 ? 4 : 1);
            if ($globals && $page !== 0) {
                throw new MalformedImage('A JBIG2 global segment must have page association zero.');
            }
            $length = $input->unsigned(4);
            $header = [$number, $type, $page, $references, $retained, ($flags & 128) !== 0, $length];
            if ($random) {
                $headers[] = $header;
            } else {
                $segments[] = $this->body($header, $input);
            }
            if ($type === 51) {
                break;
            }
        }
        foreach ($headers as $header) {
            $segments[] = $this->body($header, $input);
        }
        if ($input->remaining() !== 0) {
            throw new MalformedImage('Unconsumed bytes after JBIG2 segment organization.');
        }
        return $segments;
    }

    /**
     * @param array{int,int,int,list<int>,list<bool>,bool,int} $header
     */
    private function body(array $header, BitInput $input): Segment
    {
        [$number, $type, $page, $references, $retained, $deferred, $length] = $header;
        $actualRows = null;
        if ($length === 0xffffffff) {
            if ($type !== 38 || $input->end - $input->position < 18) {
                throw new MalformedImage('Only an immediate generic region may have unknown length.');
            }
            $start = $input->position;
            $flags = ord($input->bytes[$start + 17]);
            $mmr = ($flags & 1) !== 0;
            $template = ($flags >> 1) & 3;
            $adaptiveBytes = $mmr ? 0 : ($template === 0 ? (($flags & 16) !== 0 ? 24 : 8) : 2);
            $search = $start + 18 + $adaptiveBytes;
            if ($search > $input->end) {
                throw new MalformedImage('Truncated unknown-length JBIG2 adaptive header.');
            }
            $this->budget->work($input->end - $search);
            $marker = strpos($input->bytes, $mmr ? "\0\0" : "\xff\xac", $search);
            if ($marker === false || $marker + 6 > $input->end) {
                throw new MalformedImage('JBIG2 unknown-length region has no bounded end marker.');
            }
            $rows = new BitInput($input->bytes, $marker + 2, $marker + 6, $this->budget);
            $actualRows = $rows->unsigned(4);
            $length = $marker + 6 - $start;
        }
        return new Segment($number, $type, $page, $references, $retained, $deferred, $input->bounded($length), $actualRows);
    }
}
