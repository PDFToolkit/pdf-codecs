<?php

declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\Jpeg2000\Jpeg2000Decoder;

final readonly class JpxExport
{
    public function run(string $input): void
    {
        $bytes = file_get_contents($input);
        if ($bytes === false) {
            throw new RuntimeException('Cannot read input.');
        }
        $image = (new Jpeg2000Decoder())->decode(new DecodeRequest(Codec::Jpeg2000, $bytes));
        $planes = [];
        foreach ($image->components as $plane) {
            $samples = [];
            for ($y = 0;$y < $plane->height;++$y) {
                for ($x = 0;$x < $plane->width;++$x) {
                    $samples[] = $plane->sample($x, $y);
                }
            }
            $planes[] = ['width' => $plane->width,'height' => $plane->height,'precision' => $plane->precision,'signed' => $plane->signed,'dx' => $plane->separationX,'dy' => $plane->separationY,'x0' => $plane->originX,'y0' => $plane->originY,'alpha' => $plane->alpha->value,'samples' => $samples];
        }
        echo json_encode(['width' => $image->width,'height' => $image->height,'x0' => $image->originX,'y0' => $image->originY,'color' => ['space' => $image->color->space,'enumeratedSpace' => $image->color->enumeratedSpace,'parameters' => $image->color->parameters,'iccSha256' => $image->color->iccProfile === null ? null : hash('sha256', $image->color->iccProfile),'selectedSpecification' => $image->color->selectedSpecification,'specifications' => array_map(static fn ($c) => ['method' => $c->method,'precedence' => $c->precedence,'approximation' => $c->approximation,'sha256' => hash('sha256', $c->methodData)], $image->color->specifications)],'chromaKey' => $image->chromaKey,'channelDefinitions' => $image->channelDefinitions,'components' => $planes], JSON_THROW_ON_ERROR)."\n";
    }
}
(new JpxExport())->run($argv[1] ?? throw new InvalidArgumentException('Input path required.'));
