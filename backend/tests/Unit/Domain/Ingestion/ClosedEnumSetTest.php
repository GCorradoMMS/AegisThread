<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Domain\Ingestion;

use AegisThread\Domain\Ingestion\DocumentStatus;
use AegisThread\Domain\Ingestion\IngestionReasonCode;
use PHPUnit\Framework\TestCase;

/**
 * The closed-set contract: code enums and the database CHECK constraints
 * must enumerate exactly the same values (R5). These tests fail if one
 * side changes without the other — a reviewed schema/enum change.
 *
 * The expected sets are extracted from the MIGRATION'S DDL at runtime —
 * the schema definition itself is the comparison source, so the test
 * cannot be satisfied by editing both sides in lockstep and leaving the
 * deployed schema behind.
 */
final class ClosedEnumSetTest extends TestCase
{
    public function testDocumentStatusEnumeratesExactlyTheDatabaseCheckSet(): void
    {
        self::assertSame(
            $this->checkConstraintValues('documents_status_check'),
            \array_map(static fn (DocumentStatus $c): string => $c->value, DocumentStatus::cases()),
            'documents.status CHECK constraint and DocumentStatus enum must match.',
        );
    }

    public function testReasonCodeEnumeratesExactlyTheDatabaseCheckSet(): void
    {
        self::assertSame(
            $this->checkConstraintValues('documents_reason_code_check'),
            \array_map(static fn (IngestionReasonCode $c): string => $c->value, IngestionReasonCode::cases()),
            'documents.reason_code CHECK constraint and IngestionReasonCode enum must match.',
        );
    }

    /**
     * Extracts the quoted value list from the named CHECK constraint in
     * the documents-table migration (the schema's authoritative source).
     *
     * @return list<string>
     */
    private function checkConstraintValues(string $constraintName): array
    {
        $migration = \file_get_contents(
            __DIR__.'/../../../../migrations/Version20261101000002.php',
        );
        \assert(\is_string($migration), 'The documents migration must exist.');

        $matches = [];
        $pattern = \sprintf('/%s\s+CHECK\s*\((.*?)\)\s*(?:,|\))/s', \preg_quote($constraintName, '/'));
        self::assertSame(
            1,
            \preg_match($pattern, $migration, $matches),
            \sprintf('Constraint %s not found in the documents migration.', $constraintName),
        );

        \assert(\is_string($matches[1] ?? null));

        $values = [];
        \preg_match_all("/'([^']+)'/", $matches[1], $values);

        return \array_map(
            static fn (string $v): string => $v,
            $values[1],
        );
    }
}
