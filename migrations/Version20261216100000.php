<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Elimina la bolsa de gastos futuros y sus tablas auxiliares';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS bolsa_gastos_ajuste');
        $this->addSql('DROP TABLE IF EXISTS bolsa_gastos_configuracion');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'La eliminación de la bolsa de gastos no se revierte automáticamente.'
        );
    }
}
