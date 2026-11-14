<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Enables the pgvector extension (ADR-0002: PostgreSQL is the source of
 * truth and vector storage is a platform capability, not an ORM concern).
 *
 * The PLAIN `CREATE EXTENSION vector` is deliberate: on a database without
 * the extension available, the migration must fail loudly (SQLSTATE 42704)
 * instead of silently continuing without vector support. Idempotence comes
 * from Doctrine's migration version tracking, not from IF NOT EXISTS.
 *
 * down() reverses because the migration set reverses in REVERSE ORDER:
 * M2's downgrade drops document_chunks — the only table with a vector
 * column (Version20261101000003) — before this migration's down() runs,
 * so no dependent columns remain when the extension is dropped. Any
 * future migration that adds a vector-column-bearing table must preserve
 * that dependency order: its drop must precede this migration's down().
 */
final class Version20261025000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enables the pgvector extension.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE EXTENSION vector');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP EXTENSION IF EXISTS vector');
    }
}
