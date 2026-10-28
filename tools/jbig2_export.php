<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\Jbig2\Jbig2Decoder;

$cases = json_decode(file_get_contents(dirname(__DIR__) . '/tests/Jbig2/Fixtures/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$output = [];
foreach ($cases['cases'] as $case) {
    try {
        $directory = dirname(__DIR__) . '/tests/Jbig2/Fixtures/';
        $image = (new Jbig2Decoder())->decode(new DecodeRequest(Codec::Jbig2, file_get_contents($directory . $case['file']), globals: isset($case['globals']) ? file_get_contents($directory . $case['globals']) : null));
        $output[$case['name']] = ['width' => $image->width, 'height' => $image->height, 'samplesSha256' => hash('sha256', $image->components[0]->bytes), 'samples' => bin2hex($image->components[0]->bytes)];
    } catch (Throwable $error) {
        $output[$case['name']] = ['error' => $error->getMessage(), 'exception' => $error::class];
    }
}
echo json_encode($output, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
