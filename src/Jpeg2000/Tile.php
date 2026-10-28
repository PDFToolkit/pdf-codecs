<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final class Tile
{
    /** @var list<TileComponent> */ public array $components = [];
    /** @var list<Packet> */ public array $packets = [];
    /** @var array<string,true> */ public array $emitted = [];
    public int $nextPacket = 0;
    public int $nextPart = 0;
    public int $declaredParts = 0;
    public bool $initialized = false;
    public function __construct(public readonly Rect $bounds, public Header $header)
    {
    }
}
