<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates the document_chunks table: derived chunk artifacts with embeddings
 * (ADR-0002: derived artifacts are rebuildable, never authoritative).
 *
 * Schema belt per ADR-0010: composite primary key (id, tenant_id) and the
 * composite foreign key (document_id, tenant_id) → documents (id, tenant_id)
 * with ON DELETE CASCADE — a chunk cannot reference a document of another
 * tenant, and deleting the document removes its chunks at the database
 * level (R15). UNIQUE(document_id, position) makes a duplicate chunk
 * position unrepresentable (R9 belt, beyond the idempotent application
 * path).
 *
 * The embedding column is vector(1536) per ADR-0012 (deployment default;
 * a dimension change is a new reviewed migration). HNSW with cosine
 * distance ops is the retrieval-grade index (pgvector confirmation
 * evidence, R19). The column is nullable: a chunk row exists only after
 * its embedding was validated, so the nullable form is belt-and-braces for
 * direct database inspection, not an application state.
 */
final class Version20261101000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Creates the document_chunks table (derived chunks, vector(1536) embeddings, HNSW index).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE document_chunks (
                id UUID NOT NULL,
                tenant_id UUID NOT NULL,
                document_id UUID NOT NULL,
                position INT NOT NULL,
                text TEXT NOT NULL,
                embedding vector(1536),
                CONSTRAINT document_chunks_pk PRIMARY KEY (id, tenant_id),
                CONSTRAINT document_chunks_document_fk FOREIGN KEY (document_id, tenant_id)
                    REFERENCES documents (id, tenant_id) ON DELETE CASCADE,
                CONSTRAINT document_chunks_document_position_unique UNIQUE (document_id, position)
            )
            SQL);
        $this->addSql(
            'CREATE INDEX document_chunks_embedding_hnsw'
            .' ON document_chunks USING hnsw (embedding vector_cosine_ops)',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX document_chunks_embedding_hnsw');
        $this->addSql('DROP TABLE document_chunks');
    }
}
