<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates the access_denials table (R14): every denied access attempt is a
 * persisted record — actor reference, object reference, action, decision,
 * timestamp — written BEFORE the HTTP answer is chosen.
 *
 * tenant_id and actor_user_id are deliberately nullable: a denial must be
 * recordable even when the actor could not be resolved at all (missing or
 * unknown identity header, R14 covers 100% of denied attempts), in which
 * case both references are NULL and the record still names the target
 * reference and the decision. A NULL tenant/actor is therefore a real
 * state, not missing data.
 *
 * down() is a plain drop.
 */
final class Version20261101000004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Creates the access_denials table (persisted denial records, R14).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE access_denials (
                id UUID NOT NULL,
                tenant_id UUID,
                actor_user_id UUID,
                object_type VARCHAR(64) NOT NULL,
                object_id UUID NOT NULL,
                action VARCHAR(64) NOT NULL,
                decision VARCHAR(32) NOT NULL,
                occurred_at TIMESTAMPTZ NOT NULL,
                CONSTRAINT access_denials_pk PRIMARY KEY (id),
                CONSTRAINT access_denials_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (id)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE access_denials');
    }
}
