<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260528100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add notificacionesPushHabilitadas field to usuario table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE usuario ADD notificaciones_push_habilitadas TINYINT(1) NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE usuario DROP COLUMN notificaciones_push_habilitadas');
    }
}

