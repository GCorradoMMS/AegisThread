<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Domain\Ingestion\DocumentContentRepository;
use AegisThread\Domain\Tenant\TenantId;

final class FakeDocumentContentRepository implements DocumentContentRepository
{
    /** @var array<string, string> keyed "<tenantId>|<documentId>" */
    public array $contents = [];

    public function load(TenantId $tenantId, string $documentId): ?string
    {
        return $this->contents[$tenantId->value().'|'.$documentId] ?? null;
    }
}
