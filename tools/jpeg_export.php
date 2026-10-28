<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\Jpeg\JpegSession;
use PDFToolkit\Codecs\Jpeg\JpegDecoder;

$decoder = new JpegDecoder();
$manifest = json_decode(file_get_contents(dirname(__DIR__) . '/tests/Jpeg/Fixtures/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$results = [];
foreach ($manifest['cases'] as $case) {
    try {
        $session = new JpegSession(new DecodeRequest(Codec::Jpeg, file_get_contents(dirname(__DIR__) . '/tests/Jpeg/Fixtures/' . $case['path']), $case['colorTransform'] ?? null), new DecodeLimits());
        $image = $session->decode();
        $coefficients = [];
        foreach ((new ReflectionProperty(JpegSession::class, 'components'))->getValue($session) as $component) {
            $values = [];
            for ($y = 0; $y < $component->blocksY; ++$y) {
                for ($x = 0; $x < $component->blocksX; ++$x) {
                    for ($k = 0; $k < 64; ++$k) {
                        $values[] = $component->coefficients->get($component->offset($x, $y) + $k);
                    }
                }
            }
            $coefficients[] = $values;
        }
        $results[] = ['id' => $case['id'], 'width' => $image->width, 'height' => $image->height, 'space' => $image->color->space,
            'coefficients' => $coefficients, 'planes' => array_map(static fn ($plane) => base64_encode($plane->bytes), $image->components)];
    } catch (Throwable $exception) {
        $results[] = ['id' => $case['id'], 'error' => $exception::class . ': ' . $exception->getMessage()];
    }
}
echo json_encode($results, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
