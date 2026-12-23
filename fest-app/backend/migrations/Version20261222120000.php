<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222120000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $collation = function (string $table): string {
            $name = $this->connection->fetchOne(
                'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, 'id']
            );
            $this->abortIf(!is_string($name) || !preg_match('/^utf8mb4_[a-z0-9_]+$/i', $name), 'Expected a utf8mb4 UUID column on '.$table);

            return $name;
        };
        $entidad = $collation('entidad');
        $usuario = $collation('usuario');
        $this->addSql("CREATE TABLE reserva_casal (
            id INT AUTO_INCREMENT PRIMARY KEY,
            entidad_id CHAR(36) COLLATE {$entidad} NOT NULL,
            solicitante_id CHAR(36) COLLATE {$usuario} NOT NULL,
            fecha DATE NOT NULL,
            inicio VARCHAR(5) NOT NULL,
            fin VARCHAR(5) NOT NULL,
            estado VARCHAR(12) NOT NULL,
            INDEX idx_casal_fecha (entidad_id, fecha),
            FOREIGN KEY (entidad_id) REFERENCES entidad (id) ON DELETE CASCADE,
            FOREIGN KEY (solicitante_id) REFERENCES usuario (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE reserva_casal');
    }
}
