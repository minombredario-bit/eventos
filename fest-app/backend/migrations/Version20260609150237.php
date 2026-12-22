<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260609150237 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create missing Redsys tables alongside legacy pago';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // MySQL requires matching collations for both sides of each UUID foreign key.
        $collation = function (string $table): string {
            $name = $this->connection->fetchOne(
                'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, 'id']
            );
            $this->abortIf(!is_string($name) || !preg_match('/^utf8mb4_[a-z0-9_]+$/i', $name), 'Expected a utf8mb4 UUID column on '.$table);

            return $name;
        };
        $usuario = $collation('usuario');
        $subscription = $schema->hasTable('subscription') ? $collation('subscription') : $usuario;
        $inscripcion = $collation('inscripcion');
        if (!$schema->hasTable('subscription')) {
            $this->addSql(<<<SQL
            CREATE TABLE subscription (
                id CHAR(36) NOT NULL,
                status VARCHAR(255) NOT NULL,
                monthly_amount_cents INT NOT NULL,
                next_billing_date DATE DEFAULT NULL,
                expires_at DATE DEFAULT NULL,
                card_token VARCHAR(100) DEFAULT NULL,
                card_mask_display VARCHAR(30) DEFAULT NULL,
                card_expiry VARCHAR(4) DEFAULT NULL,
                cof_transaction_id VARCHAR(100) DEFAULT NULL,
                failed_attempts INT NOT NULL,
                max_failed_attempts INT NOT NULL,
                created_at DATETIME NOT NULL,
                activated_at DATETIME DEFAULT NULL,
                cancelled_at DATETIME DEFAULT NULL,
                usuario_id CHAR(36) COLLATE {$usuario} NOT NULL,
                INDEX IDX_A3C664D3DB38439E (usuario_id),
                INDEX idx_subscription_usuario_status (usuario_id, status),
                INDEX idx_subscription_next_billing (next_billing_date, status),
                PRIMARY KEY (id),
                CONSTRAINT FK_A3C664D3DB38439E FOREIGN KEY (usuario_id) REFERENCES usuario (id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE {$usuario}
            SQL);
        }

        if (!$schema->hasTable('payment')) {
            $this->addSql(<<<SQL
            CREATE TABLE payment (
                id CHAR(36) NOT NULL,
                redsys_order VARCHAR(12) NOT NULL,
                type VARCHAR(255) NOT NULL,
                method VARCHAR(255) NOT NULL,
                status VARCHAR(255) NOT NULL,
                amount_cents INT NOT NULL,
                currency VARCHAR(3) NOT NULL,
                redsys_token VARCHAR(100) DEFAULT NULL,
                card_mask_display VARCHAR(30) DEFAULT NULL,
                card_expiry VARCHAR(4) DEFAULT NULL,
                redsys_response JSON DEFAULT NULL,
                authorization_code VARCHAR(20) DEFAULT NULL,
                attempts INT NOT NULL,
                last_error_message LONGTEXT DEFAULT NULL,
                created_at DATETIME NOT NULL,
                paid_at DATETIME DEFAULT NULL,
                failed_at DATETIME DEFAULT NULL,
                client_ip VARCHAR(45) DEFAULT NULL,
                cof_transaction_id VARCHAR(100) DEFAULT NULL,
                usuario_id CHAR(36) COLLATE {$usuario} NOT NULL,
                subscription_id CHAR(36) COLLATE {$subscription} DEFAULT NULL,
                inscripcion_id CHAR(36) COLLATE {$inscripcion} DEFAULT NULL,
                UNIQUE INDEX UNIQ_6D28840D234926CE (redsys_order),
                INDEX IDX_6D28840DDB38439E (usuario_id),
                INDEX IDX_6D28840D9A1887DC (subscription_id),
                INDEX IDX_6D28840DFFD5FBD3 (inscripcion_id),
                INDEX idx_payment_redsys_order (redsys_order),
                INDEX idx_payment_status (status),
                INDEX idx_payment_usuario_status (usuario_id, status),
                PRIMARY KEY (id),
                CONSTRAINT FK_6D28840DDB38439E FOREIGN KEY (usuario_id) REFERENCES usuario (id) ON DELETE RESTRICT,
                CONSTRAINT FK_6D28840D9A1887DC FOREIGN KEY (subscription_id) REFERENCES subscription (id) ON DELETE SET NULL,
                CONSTRAINT FK_6D28840DFFD5FBD3 FOREIGN KEY (inscripcion_id) REFERENCES inscripcion (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE {$usuario}
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve payment and subscription history.');
    }
}
