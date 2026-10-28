<?php

declare(strict_types=1);

use PDFToolkit\Codecs\Codec;
use PDFToolkit\Codecs\ComponentPlane;
use PDFToolkit\Codecs\DecodeLimits;
use PDFToolkit\Codecs\DecodeRequest;
use PDFToolkit\Codecs\PhpDecoder;

require dirname(__DIR__) . '/vendor/autoload.php';

// This example application handles paths explicitly; the library accepts bytes only.
if ($argc < 3 || $argc > 4) {
    fwrite(STDERR, "Usage: php examples/decode.php DCTDecode|JPXDecode|JBIG2Decode image-file [jbig2-globals-file]\n");
    exit(2);
}

try {
    $codec = Codec::from($argv[1]);
    $limits = new DecodeLimits();
    $read = static function (string $path) use ($limits): string {
        $bytes = file_get_contents($path, length: $limits->maxInputBytes + 1);
        if ($bytes === false) {
            throw new RuntimeException('Cannot read the explicitly supplied input file.');
        }
        if (strlen($bytes) > $limits->maxInputBytes) {
            throw new LengthException('Input file exceeds the configured byte limit.');
        }
        return $bytes;
    };
    $result = (new PhpDecoder($limits))->decode(new DecodeRequest(
        $codec,
        $read($argv[2]),
        globals: isset($argv[3]) ? $read($argv[3]) : null,
    ));
    echo json_encode([
        'width' => $result->width,
        'height' => $result->height,
        'origin' => [$result->originX, $result->originY],
        'colourSpace' => $result->color->space,
        'iccSha256' => $result->color->iccProfile === null ? null : hash('sha256', $result->color->iccProfile),
        'components' => array_map(static fn (ComponentPlane $plane): array => [
            'width' => $plane->width,
            'height' => $plane->height,
            'precision' => $plane->precision,
            'signed' => $plane->signed,
            'origin' => [$plane->originX, $plane->originY],
            'separation' => [$plane->separationX, $plane->separationY],
            'alpha' => $plane->alpha->value,
            'bytes' => strlen($plane->bytes),
            'sha256' => hash('sha256', $plane->bytes),
            'firstSample' => $plane->sample(0, 0),
        ], $result->components),
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
