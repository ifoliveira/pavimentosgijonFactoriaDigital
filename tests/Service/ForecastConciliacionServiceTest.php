<?php

namespace App\Tests\Service;

use App\Entity\Banco;
use App\Entity\DocumentoCobro;
use App\Entity\Forecast;
use App\Service\Forecast\ForecastConciliacionService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class ForecastConciliacionServiceTest extends TestCase
{
    public function testConciliarForecastTpvConciliaTambienSuCobro(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $cobro = new DocumentoCobro();
        $forecast = (new Forecast())
            ->setImporteFr(45.0)
            ->setDocumentoCobro($cobro);
        $banco = (new Banco())
            ->setImporteBn(45.0)
            ->setConciliado(false);

        (new ForecastConciliacionService($em))->conciliar($forecast, $banco);

        self::assertSame('C', $forecast->getEstadoFr());
        self::assertSame($banco, $forecast->getBanco());
        self::assertSame($banco, $cobro->getBanco());
        self::assertTrue($banco->isConciliado());
    }
}
