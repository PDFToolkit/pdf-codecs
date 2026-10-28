<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

use PDFToolkit\Codecs\ColorSpecification;

final class ContainerMetadata
{
    /** @var ?array{int,int,int,int} */ public ?array $image = null;
    public ?string $depths = null;
    /** @var list<ColorSpecification> */ public array $colors = [];
    /** @var list<array{int,int,int}> */ public array $mapping = [];
    /** @var list<array{int,int,int}> */ public array $channels = [];
    /** @var list<list<int>> */ public array $palette = [];
    /** @var list<array{int,bool}> */ public array $paletteDepths = [];
    public ?string $opacity = null;
}
