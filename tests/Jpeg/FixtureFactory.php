<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Tests\Jpeg;

/** Minimal known-coefficient JPEG author; independent of decoder internals. */
final class FixtureFactory
{
    public function segment(int $marker, string $body): string
    {
        return "\xff" . chr($marker) . pack('n', strlen($body) + 2) . $body;
    }

    /** @param non-empty-list<int> $values */
    public function constant(array $values, ?int $adobe = null, int $frame = 0xc0, bool $wideQuantizer = false): string
    {
        $bytes = "\xff\xd8";
        if ($adobe !== null) {
            $bytes .= $this->adobe($adobe);
        }
        $bytes .= $this->segment(0xdb, ($wideQuantizer ? "\x10" : "\0") . str_repeat($wideQuantizer ? "\0\1" : "\1", 64));
        $header = "\x08\0\x08\0\x08" . chr(count($values));
        foreach ($values as $id => $value) {
            $header .= chr($id + 1) . "\x11\0";
        }
        $bytes .= $this->segment($frame, $header);
        $dc = "\0\0\0\0\x0c" . str_repeat("\0", 12);
        for ($i = 0; $i < 12; ++$i) {
            $dc .= chr($i);
        }
        $ac = "\x10\x01" . str_repeat("\0", 15) . "\0";
        $bytes .= $this->segment(0xc4, $dc . $ac);
        $scan = chr(count($values));
        $bits = '';
        foreach ($values as $id => $value) {
            $scan .= chr($id + 1) . "\0";
            $coefficient = ($value - 128) * 8;
            $size = $coefficient === 0 ? 0 : strlen(decbin(abs($coefficient)));
            $bits .= str_pad(decbin($size), 4, '0', STR_PAD_LEFT);
            if ($size > 0) {
                $bits .= str_pad(decbin($coefficient < 0 ? $coefficient + (1 << $size) - 1 : $coefficient), $size, '0', STR_PAD_LEFT);
            }
            if ($frame !== 0xc2) {
                $bits .= '0';
            }
        }
        $bytes .= $this->segment(0xda, $scan . ($frame === 0xc2 ? "\0\0\0" : "\0\x3f\0"));
        $bits = str_pad($bits, intdiv(strlen($bits) + 7, 8) * 8, '1');
        foreach (str_split($bits, 8) as $byte) {
            $value = bindec($byte);
            $bytes .= chr($value) . ($value === 255 ? "\0" : '');
        }
        return $bytes . "\xff\xd9";
    }

    /** A legal 3:2 sampling ratio exercises fractional component expansion. */
    public function fractionalSampling(): string
    {
        $base = $this->constant([20, 160]);
        $header = $this->segment(0xc0, "\x08\0\x08\0\x11\2\1\x31\0\2\x21\0");
        $base = $this->replaceSegment($base, 0xc0, $header);
        $offset = strpos($base, "\xff\xda");
        $bits = '';
        foreach ([[20, 80, 140], [160, 220]] as $blocks) {
            $previous = 0;
            foreach ($blocks as $value) {
                $coefficient = ($value - 128) * 8;
                $bits .= $this->dcBits($coefficient - $previous) . '0';
                $previous = $coefficient;
            }
        }
        return substr($base, 0, $offset) . $this->segment(0xda, "\2\1\0\2\0\0\x3f\0") . $this->entropy($bits) . "\xff\xd9";
    }

    public function separateQuantizers(): string
    {
        $base = $this->constant([80, 96]);
        $offset = strpos($base, "\xff\xda");
        return substr($base, 0, $offset)
            . $this->segment(0xda, "\1\1\0\0\x3f\0") . $this->entropy($this->dcBits((80 - 128) * 8) . '0')
            . $this->segment(0xdb, "\0" . str_repeat("\2", 64))
            . $this->segment(0xda, "\1\2\0\0\x3f\0") . $this->entropy($this->dcBits((96 - 128) * 8) . '0') . "\xff\xd9";
    }

    private function dcBits(int $coefficient): string
    {
        $size = $coefficient === 0 ? 0 : strlen(decbin(abs($coefficient)));
        $bits = str_pad(decbin($size), 4, '0', STR_PAD_LEFT);
        if ($size > 0) {
            $bits .= str_pad(decbin($coefficient < 0 ? $coefficient + (1 << $size) - 1 : $coefficient), $size, '0', STR_PAD_LEFT);
        }
        return $bits;
    }

    private function entropy(string $bits): string
    {
        $bits = str_pad($bits, intdiv(strlen($bits) + 7, 8) * 8, '1');
        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            $value = bindec($byte);
            $bytes .= chr($value) . ($value === 255 ? "\0" : '');
        }
        return $bytes;
    }

    /** $extension holds application bytes that some encoders append after the transform. */
    public function adobe(int $transform, string $extension = ''): string
    {
        return $this->segment(0xee, 'Adobe' . "\0\x64\0\0\0\0" . chr($transform) . $extension);
    }

    public function icc(int $sequence, int $count, string $bytes): string
    {
        return $this->segment(0xe2, "ICC_PROFILE\0" . chr($sequence) . chr($count) . $bytes);
    }

    public function beforeFrame(string $jpeg, string $segment): string
    {
        return substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);
    }

    public function replaceSegment(string $jpeg, int $marker, string $replacement): string
    {
        $offset = strpos($jpeg, "\xff" . chr($marker));
        if ($offset === false) {
            throw new \LogicException('Fixture marker not found.');
        }
        $length = ord($jpeg[$offset + 2]) * 256 + ord($jpeg[$offset + 3]);
        return substr($jpeg, 0, $offset) . $replacement . substr($jpeg, $offset + 2 + $length);
    }
}
