<?php

declare(strict_types=1);

namespace AegisThread\Application\Configuration;

/**
 * Ingestion section of the configuration report (NF4, R7): the
 * operator-visible ingestion configuration as data.
 *
 * Fields are nullable by the degrade-to-data discipline: a setting that
 * cannot be resolved is report DATA (null), never an endpoint outage.
 */
final readonly class IngestionSection implements \JsonSerializable
{
    public function __construct(
        public readonly ?int $maxDocumentBytes,
        public readonly ?int $embeddingDimension,
        public readonly ?RetrySubSection $retry,
        public readonly ?TransportSubSection $transport,
    ) {
    }

    /**
     * @return array{
     *     maxDocumentBytes: int|null,
     *     embeddingDimension: int|null,
     *     retry: RetrySubSection|null,
     *     transport: TransportSubSection|null
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'maxDocumentBytes' => $this->maxDocumentBytes,
            'embeddingDimension' => $this->embeddingDimension,
            'retry' => $this->retry,
            'transport' => $this->transport,
        ];
    }
}
