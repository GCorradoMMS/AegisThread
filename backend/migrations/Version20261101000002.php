<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates the documents table: source content and ingestion state.
 *
 * Schema belt per ADR-0010: the primary key is (id, tenant_id) and a
 * separate UNIQUE(id) constraint makes every cross-tenant identity
 * collision unrepresentable; the tenant foreign key pins every row to a
 * tenant. status and reason_code carry CHECK constraints enumerating the
 * closed value sets (R5) — anything else is a database-level failure, not
 * silent data.
 *
 * source_content is the authoritative document bytes (R4: source data in
 * PostgreSQL; extracted_text is a derived, rebuildable artifact).
 *
 * down() is a plain drop: documents are self-contained (chunks land in the
 * later migration and are removed by its own down()).
 */
final class Version20261101000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Creates the documents table (source content, ingestion state, tenant belt).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE documents (
                id UUID NOT NULL,
                tenant_id UUID NOT NULL,
                owner_user_id UUID NOT NULL,
                filename VARCHAR(512) NOT NULL,
                content_type VARCHAR(255) NOT NULL,
                size_bytes BIGINT NOT NULL,
                status TEXT NOT NULL,
                reason_code TEXT,
                extracted_text TEXT,
                source_content BYTEA NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL,
                CONSTRAINT documents_pk PRIMARY KEY (id, tenant_id),
                CONSTRAINT documents_id_unique UNIQUE (id),
                CONSTRAINT documents_status_check CHECK (
                    status IN ('pending', 'processing', 'completed', 'failed')
                ),
                CONSTRAINT documents_reason_code_check CHECK (
                    reason_code IS NULL OR reason_code IN (
                        'EMPTY_DOCUMENT', 'MALFORMED_DOCUMENT',
                        'UNSUPPORTED_CONTENT_TYPE', 'DIMENSION_MISMATCH'
                    )
                ),
                CONSTRAINT documents_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (id),
                CONSTRAINT documents_owner_fk FOREIGN KEY (owner_user_id) REFERENCES users (id)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE documents');
    }
}
