<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Vincula las previsiones TPV con su cobro documental para evitar conciliaciones duplicadas';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE forecast ADD documento_cobro_id INT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FORECAST_DOCUMENTO_COBRO ON forecast (documento_cobro_id)');
        $this->addSql('ALTER TABLE forecast ADD CONSTRAINT FK_FORECAST_DOCUMENTO_COBRO FOREIGN KEY (documento_cobro_id) REFERENCES documento_cobro (id) ON DELETE CASCADE');

        // Recupera también las ventas TPV ya existentes. El número formateado
        // forma parte del concepto creado por ambos flujos TPV.
        $this->addSql("UPDATE forecast f INNER JOIN documento_cobro c ON c.banco_id IS NULL INNER JOIN documento d ON d.id = c.documento_id SET f.documento_cobro_id = c.id WHERE f.origen_fr = 'TPV' AND f.estado_fr = 'P' AND f.documento_cobro_id IS NULL AND f.concepto_fr LIKE CONCAT('% ', d.serie, '-', LPAD(d.numero, 4, '0'), '%')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE forecast DROP FOREIGN KEY FK_FORECAST_DOCUMENTO_COBRO');
        $this->addSql('DROP INDEX UNIQ_FORECAST_DOCUMENTO_COBRO ON forecast');
        $this->addSql('ALTER TABLE forecast DROP documento_cobro_id');
    }
}
