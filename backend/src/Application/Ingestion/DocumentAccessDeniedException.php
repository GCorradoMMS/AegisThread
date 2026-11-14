<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * The object-level/tenant-level access decision denied a request (R13,
 * R14). The denial record has ALREADY been persisted when this flies; the
 * HTTP layer maps it to 404 with a static body that reveals nothing about
 * the target.
 */
final class DocumentAccessDeniedException extends \RuntimeException
{
    public function __construct()
    {
        // Static message: no target info, ever (R14).
        parent::__construct('document not accessible');
    }
}
