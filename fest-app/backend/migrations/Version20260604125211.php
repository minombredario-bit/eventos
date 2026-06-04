<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260604125211 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE payment (id CHAR(36) NOT NULL, redsys_order VARCHAR(12) NOT NULL, type VARCHAR(255) NOT NULL, method VARCHAR(255) NOT NULL, status VARCHAR(255) NOT NULL, amount_cents INT NOT NULL, currency VARCHAR(3) NOT NULL, redsys_token VARCHAR(100) DEFAULT NULL, card_mask_display VARCHAR(30) DEFAULT NULL, card_expiry VARCHAR(4) DEFAULT NULL, redsys_response JSON DEFAULT NULL, authorization_code VARCHAR(20) DEFAULT NULL, attempts INT NOT NULL, last_error_message LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, paid_at DATETIME DEFAULT NULL, failed_at DATETIME DEFAULT NULL, client_ip VARCHAR(45) DEFAULT NULL, cof_transaction_id VARCHAR(100) DEFAULT NULL, usuario_id CHAR(36) NOT NULL, subscription_id CHAR(36) DEFAULT NULL, inscripcion_id CHAR(36) DEFAULT NULL, UNIQUE INDEX UNIQ_6D28840D234926CE (redsys_order), INDEX IDX_6D28840DDB38439E (usuario_id), INDEX IDX_6D28840D9A1887DC (subscription_id), INDEX IDX_6D28840DFFD5FBD3 (inscripcion_id), INDEX idx_payment_redsys_order (redsys_order), INDEX idx_payment_status (status), INDEX idx_payment_usuario_status (usuario_id, status), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE subscription (id CHAR(36) NOT NULL, status VARCHAR(255) NOT NULL, monthly_amount_cents INT NOT NULL, next_billing_date DATE DEFAULT NULL, expires_at DATE DEFAULT NULL, card_token VARCHAR(100) DEFAULT NULL, card_mask_display VARCHAR(30) DEFAULT NULL, card_expiry VARCHAR(4) DEFAULT NULL, cof_transaction_id VARCHAR(100) DEFAULT NULL, failed_attempts INT NOT NULL, max_failed_attempts INT NOT NULL, created_at DATETIME NOT NULL, activated_at DATETIME DEFAULT NULL, cancelled_at DATETIME DEFAULT NULL, usuario_id CHAR(36) NOT NULL, INDEX IDX_A3C664D3DB38439E (usuario_id), INDEX idx_subscription_usuario_status (usuario_id, status), INDEX idx_subscription_next_billing (next_billing_date, status), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT FK_6D28840DDB38439E FOREIGN KEY (usuario_id) REFERENCES usuario (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT FK_6D28840D9A1887DC FOREIGN KEY (subscription_id) REFERENCES subscription (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT FK_6D28840DFFD5FBD3 FOREIGN KEY (inscripcion_id) REFERENCES inscripcion (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE subscription ADD CONSTRAINT FK_A3C664D3DB38439E FOREIGN KEY (usuario_id) REFERENCES usuario (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE payment DROP FOREIGN KEY FK_6D28840DDB38439E');
        $this->addSql('ALTER TABLE payment DROP FOREIGN KEY FK_6D28840D9A1887DC');
        $this->addSql('ALTER TABLE payment DROP FOREIGN KEY FK_6D28840DFFD5FBD3');
        $this->addSql('ALTER TABLE subscription DROP FOREIGN KEY FK_A3C664D3DB38439E');
        $this->addSql('DROP TABLE payment');
        $this->addSql('DROP TABLE subscription');
    }
}
