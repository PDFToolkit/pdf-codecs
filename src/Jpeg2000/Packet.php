<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs\Jpeg2000;

final readonly class Packet
{
    public function __construct(public int $layer, public int $component, public Resolution $resolution, public int $precinct, public int $x, public int $y)
    {
    }
    public function key(): string
    {
        return $this->layer.':'.$this->component.':'.$this->resolution->number.':'.$this->precinct;
    }
    /** @return list<int> */
    public function order(int $progression): array
    {
        return match($progression) {
            0 => [$this->layer,$this->resolution->number,$this->component,$this->precinct],1 => [$this->resolution->number,$this->layer,$this->component,$this->precinct],2 => [$this->resolution->number,$this->y,$this->x,$this->component,$this->layer],3 => [$this->y,$this->x,$this->component,$this->resolution->number,$this->layer],4 => [$this->component,$this->y,$this->x,$this->resolution->number,$this->layer],default => throw new \InvalidArgumentException('Unknown packet progression.')
        }
        ;
    }
}
