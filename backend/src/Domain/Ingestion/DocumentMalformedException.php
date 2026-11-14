<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

final class DocumentMalformedException extends IngestionDomainException
{
    public function __construct(string $detail)
    {
        parent::__construct(\sprintf('document is malformed: %s', $detail));
    }

    public function reasonCode(): IngestionReasonCode
    {
        return IngestionReasonCode::MalformedDocument;
    }
}
