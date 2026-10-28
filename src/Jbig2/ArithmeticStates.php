<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jbig2;

use PDFToolkit\Codecs\Arithmetic\ContextBuffer;
use PDFToolkit\Codecs\DecodeBudget;
use PDFToolkit\Codecs\MalformedImage;

/** One segment's statistics survive separately byte-framed refinement MQ substreams. */
final class ArithmeticStates
{
    /** @var array<string,ContextBuffer> */
    private array $contexts = [];

    public function context(string $name, int $size, DecodeBudget $budget): ContextBuffer
    {
        $this->contexts[$name] ??= new ContextBuffer($size, $budget);
        if ($this->contexts[$name]->size !== $size) {
            throw new MalformedImage('A JBIG2 context changed size within one decoding procedure.');
        }
        return $this->contexts[$name];
    }

    public function copyBitmaps(self $source, DecodeBudget $budget): void
    {
        foreach (['GB', 'GR'] as $name) {
            if (isset($source->contexts[$name])) {
                $original = $source->contexts[$name];
                $copy = new ContextBuffer($original->size, $budget);
                $budget->work($original->size);
                for ($index = 0; $index < $original->size; ++$index) {
                    $value = $original->get($index);
                    $copy->set($index, $value >> 1, $value & 1);
                }
                $this->contexts[$name] = $copy;
            }
        }
    }
}
