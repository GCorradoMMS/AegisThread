<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates the tenants table and moves users under a default tenant
 * (ADR-0010: single-tenant deployment with row-level tenant scoping).
 *
 * The backfill is data-safe: every pre-existing user row is assigned to a
 * single, deterministic default tenant before the column becomes NOT NULL
 * with its foreign key. The default tenant id is a fixed UUID so up/down/up
 * cycles are reproducible and tests can reference it.
 *
 * down() removes the foreign key and the column before dropping the table,
 * so it reverses cleanly on a data-bearing database.
 */
final class Version20261101000001 extends AbstractMigration
{
    /** The deterministic default tenant every backfilled user lands in. */
    public const DEFAULT_TENANT_ID = '00000000-0000-0000-0000-000000000001';

    public function getDescription(): string
    {
        return 'Creates the tenants table and assigns every user to a default tenant.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE tenants (
                id UUID NOT NULL,
                name VARCHAR(190) NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                CONSTRAINT tenants_pk PRIMARY KEY (id)
            )
            SQL);
        $this->addSql(
            "INSERT INTO tenants (id, name, created_at) VALUES ('"
            .self::DEFAULT_TENANT_ID."', 'default', now())",
        );
        // The M1 users table declared no primary key (only the unique
        // email). The M2 foreign keys targeting users require a unique key
        // on id — add the missing primary key as part of this migration.
        $this->addSql('ALTER TABLE users ADD CONSTRAINT users_pk PRIMARY KEY (id)');
        $this->addSql('ALTER TABLE users ADD COLUMN tenant_id UUID');
        $this->addSql("UPDATE users SET tenant_id = '".self::DEFAULT_TENANT_ID."' WHERE tenant_id IS NULL");
        $this->addSql('ALTER TABLE users ALTER COLUMN tenant_id SET NOT NULL');
        $this->addSql(
            'ALTER TABLE users ADD CONSTRAINT users_tenant_fk'
            .' FOREIGN KEY (tenant_id) REFERENCES tenants (id)',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users DROP CONSTRAINT users_tenant_fk');
        $this->addSql('ALTER TABLE users DROP COLUMN tenant_id');
        $this->addSql('ALTER TABLE users DROP CONSTRAINT users_pk');
        $this->addSql('DROP TABLE tenants');
    }
}
