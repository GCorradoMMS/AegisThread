<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

final class UnsupportedContentTypeException extends IngestionDomainException
{
    public function __construct(string $contentType)
    {
        parent::__construct(\sprintf('unsupported content type: %s', $contentType));
    }

    public function reasonCode(): IngestionReasonCode
    {
        return IngestionReasonCode::UnsupportedContentType;
    }
}
