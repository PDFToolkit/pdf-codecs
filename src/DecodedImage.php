<?php

declare(strict_types=1);

namespace PDFToolkit\Codecs;

/** Component planes preserve precision, sampling geometry, colour metadata and alpha association. */
final readonly class DecodedImage
{
    /** @param non-empty-list<ComponentPlane> $components
     * @param list<ChannelDefinition> $channelDefinitions
     * @param list<int> $chromaKey Native chroma-key samples, retained without applying transparency.
     */
    public function __construct(public int $width, public int $height, public array $components, public ColorInformation $color = new ColorInformation(), public int $originX = 0, public int $originY = 0, public array $channelDefinitions = [], public array $chromaKey = [])
    {
        if ($width < 1 || $height < 1 || $originX < 0 || $originY < 0 || !array_is_list($components) || $components === []) {
            throw new \InvalidArgumentException('A decoded image requires a geometry and ordered components.');
        }
        foreach ($components as $component) {
            if (!$component instanceof ComponentPlane) {
                throw new \InvalidArgumentException('Decoded components must be explicit component planes.');
            }
        }
        if (!array_is_list($channelDefinitions)) {
            throw new \InvalidArgumentException('Channel definitions must be an ordered list.');
        }
        if (!array_is_list($chromaKey) || ($chromaKey !== [] && count($chromaKey) !== count($components))) {
            throw new \InvalidArgumentException('Chroma-key metadata must describe every component.');
        }
        foreach ($chromaKey as $i => $value) {
            $plane = $components[$i];
            $minimum = $plane->signed ? -(1 << ($plane->precision - 1)) : 0;
            $maximum = $plane->signed ? (1 << ($plane->precision - 1)) - 1 : (1 << $plane->precision) - 1;
            if (!is_int($value) || $value < $minimum || $value > $maximum) {
                throw new \InvalidArgumentException('Chroma-key sample exceeds its component precision.');
            }
        }
        $mapping = [];
        $reverse = [];
        foreach ($channelDefinitions as $definition) {
            if (!$definition instanceof ChannelDefinition || $definition->channel >= count($components) || $definition->outputChannel >= count($components) || ($definition->association !== 65535 && $definition->association > count($components))) {
                throw new \InvalidArgumentException('Channel definition refers outside the decoded image.');
            }
            if ((isset($mapping[$definition->channel]) && $mapping[$definition->channel] !== $definition->outputChannel) || (isset($reverse[$definition->outputChannel]) && $reverse[$definition->outputChannel] !== $definition->channel)) {
                throw new \InvalidArgumentException('Channel definitions require a consistent output mapping.');
            }
            $mapping[$definition->channel] = $definition->outputChannel;
            $reverse[$definition->outputChannel] = $definition->channel;
            $expectedAlpha = match ($definition->type) {
                0 => AlphaType::None, 1 => AlphaType::Unassociated, 2 => AlphaType::Associated, default => null
            };
            if ($expectedAlpha !== null && $components[$definition->outputChannel]->alpha !== $expectedAlpha) {
                throw new \InvalidArgumentException('Channel definition disagrees with the component alpha type.');
            }
        }
    }
}
