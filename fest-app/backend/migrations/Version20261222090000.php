<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track unresolved refund amounts on new and previously migrated installations';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('payment') || !$schema->getTable('payment')->hasColumn('refund_pending_cents')) {
            $this->addSql('ALTER TABLE payment ADD refund_pending_cents INT DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve payment and subscription history.');
    }
}
