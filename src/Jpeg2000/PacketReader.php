<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

final readonly class PacketReader
{
    public function __construct(private DecodeBudget $budget)
    {
    }
    public function read(Tile $tile, Input $body, ?Input $headers = null): void
    {
        $packetCount = 0;
        while (($headers ?? $body)->remaining() > 0) {
            $this->budget->work();
            $packet = $tile->packets[$tile->nextPacket++] ?? throw new MalformedImage('More packets than the declared progression.');
            if ($tile->header->sop && $body->remaining() >= 2 && substr($body->bytes, $body->position, 2) === "\xff\x91") {
                if ($body->u16() !== 0xff91 || $body->u16() !== 4 || $body->u16() !== ($packetCount & 65535)) {
                    throw new MalformedImage('Invalid SOP marker or packet sequence.');
                }
            }
            ++$packetCount;
            $bits = new PacketBits($headers ?? $body, $this->budget);
            $contributions = [];
            if ($bits->bit() !== 0) {
                foreach ($packet->resolution->bands as $band) {
                    $group = $band->precincts[$packet->precinct] ?? null;
                    if ($group === null) {
                        continue;
                    }
                    foreach ($group->blocks as $block) {
                        $included = $block->included ? $bits->bit() === 1 : $group->inclusion->below($block->column - $group->x0, $block->row - $group->y0, $packet->layer + 1, $bits);
                        if (!$included) {
                            continue;
                        }
                        if (!$block->included) {
                            $block->zeroPlanes = $group->zeroPlanes->value($block->column - $group->x0, $block->row - $group->y0, $bits, $band->magnitudeBits + $band->roi);
                            $block->included = true;
                        }
                        $passes = $bits->passes();
                        if ($block->passes + $passes > 3 * ($band->magnitudeBits + $band->roi - $block->zeroPlanes) - 2) {
                            throw new MalformedImage('Too many coding passes for the code-block precision.');
                        }
                        while ($bits->bit() !== 0) {
                            if (++$block->lblock > 31) {
                                throw new MalformedImage('Excessive codeword length exponent.');
                            }
                        }
                        $left = $passes;
                        while ($left > 0) {
                            $start = $block->passes;
                            $count = 1;
                            while ($count < $left && !$block->coding->terminated($start + $count - 1)) {
                                ++$count;
                            }
                            $length = $bits->read($block->lblock + (int)floor(log($count, 2)));
                            $last = $block->segments === [] ? null : $block->segments[array_key_last($block->segments)];
                            if ($last === null || $block->coding->terminated($start - 1)) {
                                $this->budget->reserve(128);
                                $last = new Codeword($start, $block->coding->raw($start));
                                $block->segments[] = $last;
                            }
                            $last->passes += $count;
                            $contributions[] = [$last,$length];
                            $block->passes += $count;
                            $left -= $count;
                        }
                    }
                }
            }
            $bits->align();
            if ($tile->header->eph && ($headers ?? $body)->u16() !== 0xff92) {
                throw new MalformedImage('Missing EPH marker.');
            }
            foreach ($contributions as [$segment,$length]) {
                $this->budget->reserve(strlen($segment->bytes) + $length);
                $chunk = $body->take($length);
                if ($chunk !== '' && $chunk[strlen($chunk) - 1] === "\xff") {
                    throw new MalformedImage('A packet codeword contribution must not end with FF.');
                }
                $segment->bytes .= $chunk;
            }
            $tile->emitted[$packet->key()] = true;
        }
        $body->done();
    }
}
