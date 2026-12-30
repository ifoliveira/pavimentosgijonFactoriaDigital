<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Normaliza el nombre del índice único de documento_cobro en forecast';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE forecast
             RENAME INDEX UNIQ_FORECAST_DOCUMENTO_COBRO
             TO UNIQ_2A9C78442ED84D4D'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE forecast
             RENAME INDEX UNIQ_2A9C78442ED84D4D
             TO UNIQ_FORECAST_DOCUMENTO_COBRO'
        );
    }
}