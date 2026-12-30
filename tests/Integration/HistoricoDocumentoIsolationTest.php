<?php

namespace App\Tests\Integration;

use App\Repository\HistoricoDocumentoRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class HistoricoDocumentoIsolationTest extends KernelTestCase
{
    public function testElHistoricoTieneUnaConexionDBALDistintaYSeInyectaEnSuRepositorio(): void
    {
        self::bootKernel();
        $doctrine = self::getContainer()->get('doctrine');

        $operativa = $doctrine->getConnection('default');
        $historico = $doctrine->getConnection('historico');
        self::assertInstanceOf(Connection::class, $operativa);
        self::assertInstanceOf(Connection::class, $historico);
        self::assertNotSame($operativa, $historico);

        $repository = self::getContainer()->get(HistoricoDocumentoRepository::class);
        $property = (new \ReflectionClass($repository))->getProperty('connection');
        $property->setAccessible(true);

        self::assertSame($historico, $property->getValue($repository));
        self::assertNotSame($operativa, $property->getValue($repository));
    }
}
