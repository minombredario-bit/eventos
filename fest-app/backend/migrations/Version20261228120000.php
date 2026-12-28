<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Deactivate cargo relationships not allowed for fallas without deleting historical assignments';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE tipo_entidad_cargo tec
            INNER JOIN tipo_entidad te ON te.id = tec.tipo_entidad_id
            INNER JOIN cargo_master cm ON cm.id = tec.cargo_master_id
            SET tec.activo = 0
            WHERE LOWER(te.codigo) = 'falla'
              AND (cm.codigo IS NULL OR UPPER(cm.codigo) NOT IN (
                'DELEGADO_FESTEJOS', 'PRESIDENTE', 'PRESIDENTE_INFANTIL', 'VICESECRETARIO',
                'DELEGADO_PROTOCOLO', 'FALLERA_MAYOR_INFANTIL', 'VICEPRESIDENTE_1', 'TESORERO',
                'VICEPRESIDENTE_2', 'DELEGADO_CULTURA', 'FALLERA_MAYOR', 'DELEGADO_INFANTILES',
                'SECRETARIO', 'ABANDERADO_INFANTIL'
              ))
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The previous active state of each relationship cannot be recovered.');
    }
}
