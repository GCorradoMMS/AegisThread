<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * One derived chunk artifact in the artifacts view. The raw embedding
 * vector is deliberately NOT serialized (payload size, NF3 posture) — its
 * presence is observable through the dimension count.
 */
final readonly class ChunkArtifactView implements \JsonSerializable
{
    public function __construct(
        public readonly int $position,
        public readonly string $text,
        public readonly ?int $embeddingDimensions,
    ) {
    }

    /**
     * @return array{position: int, text: string, embeddingDimensions: int|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'position' => $this->position,
            'text' => $this->text,
            'embeddingDimensions' => $this->embeddingDimensions,
        ];
    }
}
