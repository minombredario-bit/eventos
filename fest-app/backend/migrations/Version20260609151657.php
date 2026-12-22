<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260609151657 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add refund tracking and subscription retries';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $payment = $schema->hasTable('payment') ? $schema->getTable('payment') : null;
        if (!$payment?->hasColumn('refunded_amount_cents')) {
            $this->addSql(<<<'SQL'
            ALTER TABLE payment
                ADD refunded_amount_cents INT DEFAULT NULL,
                ADD refunded_at DATETIME DEFAULT NULL,
                ADD refund_auth_code VARCHAR(20) DEFAULT NULL,
                ADD refund_redsys_order VARCHAR(12) DEFAULT NULL,
                ADD refund_redsys_response JSON DEFAULT NULL,
                ADD refunded_by_user_id VARCHAR(36) DEFAULT NULL,
                ADD notification_sent_at DATETIME DEFAULT NULL
            SQL);
        }
        if (!$payment?->hasIndex('idx_payment_created_at')) {
            $this->addSql('CREATE INDEX idx_payment_created_at ON payment (created_at)');
        }

        $subscription = $schema->hasTable('subscription') ? $schema->getTable('subscription') : null;
        if (!$subscription?->hasColumn('retry_count')) {
            $this->addSql(<<<'SQL'
            ALTER TABLE subscription
                ADD retry_count INT NOT NULL DEFAULT 0,
                ADD max_retries INT NOT NULL DEFAULT 3,
                ADD next_retry_date DATE DEFAULT NULL,
                ADD definitively_failed TINYINT NOT NULL DEFAULT 0
            SQL);
        }
        if (!$subscription?->hasIndex('idx_subscription_next_retry')) {
            $this->addSql('CREATE INDEX idx_subscription_next_retry ON subscription (next_retry_date, status)');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve payment and subscription history.');
    }
}
