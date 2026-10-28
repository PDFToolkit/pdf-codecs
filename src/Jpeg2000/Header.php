<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final class Header
{
    public ?CodingStyle $coding = null;
    public ?Quantization $quantization = null;
    /** @var array<int,CodingStyle> */ public array $componentCoding = [];
    /** @var array<int,Quantization> */ public array $componentQuantization = [];
    /** @var array<int,int> */ public array $roi = [];
    /** @var list<array{int,int,int,int,int,int}> */ public array $progressions = [];
    public int $layers = 0;
    public int $progression = 0;
    public bool $mct = false;
    public bool $arrayMct = false;
    public ExtensionHeader $extension;
    public function __construct()
    {
        $this->extension = new ExtensionHeader();
    }
    public function __clone()
    {
        $this->extension = clone $this->extension;
    }
    public bool $sop = false;
    public bool $eph = false;
}
