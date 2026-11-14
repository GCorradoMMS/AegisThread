<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * Content that carries no text at all (zero bytes, or text that chunks to
 * zero pieces) — a terminal, domain-classified failure (R5).
 */
final class EmptyDocumentException extends IngestionDomainException
{
    public function __construct()
    {
        parent::__construct('document carries no content');
    }

    public function reasonCode(): IngestionReasonCode
    {
        return IngestionReasonCode::EmptyDocument;
    }
}
