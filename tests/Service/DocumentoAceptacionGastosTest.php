<?php

namespace App\Tests\Service;

use App\Entity\Clientes;
use App\Entity\Documento;
use App\Entity\DocumentoLinea;
use App\Entity\Proyecto;
use App\Entity\ProyectoGasto;
use App\Entity\Forecast;
use App\Entity\Tiposmovimiento;
use App\Service\ForecastHandlerService;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Form\FormFactoryInterface;
use App\Repository\DocumentoRepository;
use App\Service\Documento\DocumentoCalculatorService;
use App\Service\Documento\DocumentoEstadoService;
use App\Service\Documento\SerieService;
use App\Service\Proyecto\ProyectoCalculatorService;
use App\Service\Stock\StockReservaService;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

class DocumentoAceptacionGastosTest extends TestCase
{
    public function testAceptacionCreaGastosPorConceptoYNoLosDuplica(): void
    {
        $proyecto = new Proyecto();
        $presupuesto = (new Documento())
            ->setTipoDocumento('presupuesto')
            ->setEstadoComercial('entregado')
            ->setCliente(new Clientes())
            ->setProyecto($proyecto);

        foreach ([
            ['producto', 'Material', '2.500', '12.34', DocumentoLinea::DESTINO_FACTURA_OBRA],
            ['servicio', 'Sin coste', '1', '0.00', DocumentoLinea::DESTINO_FACTURA_OBRA],
            ['mano_obra', 'Instalación', '3', '20.00', DocumentoLinea::DESTINO_TICKET_TIENDA],
            ['servicio', 'Ajuste', '-1', '10.00', DocumentoLinea::DESTINO_NO_FACTURABLE],
            ['servicio', 'Servicio externo', '2', '100.00', DocumentoLinea::DESTINO_FACTURA_OBRA],
        ] as [$tipo, $descripcion, $cantidad, $coste, $destino]) {
            $presupuesto->addLinea((new DocumentoLinea())
                ->setTipoLinea($tipo)
                ->setDescripcion($descripcion)
                ->setCantidad($cantidad)
                ->setCosteUnitario($coste)
                ->setDestinoFacturacion($destino));
        }

        $repository = $this->createMock(DocumentoRepository::class);
        $repository->method('find')->with(42)->willReturn($presupuesto);
        $em = $this->createMock(EntityManager::class);
        $tipos = $this->createMock(EntityRepository::class);
        $tipos->method('findOneBy')->with(['descripcionTm' => 'Proveedor'])->willReturn(new Tiposmovimiento());
        $em->method('getRepository')->with(Tiposmovimiento::class)->willReturn($tipos);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $operation) => $operation());
        $persistidos = [];
        $forecasts = [];
        $em->method('persist')->willReturnCallback(static function ($entity) use (&$persistidos, &$forecasts): void {
            if ($entity instanceof ProyectoGasto) {
                $persistidos[] = $entity;
            }
            if ($entity instanceof Forecast) {
                $forecasts[] = $entity;
            }
        });
        $service = new DocumentoEstadoService(
            $repository,
            $em,
            $this->createMock(SerieService::class),
            new DocumentoCalculatorService(),
            $this->createMock(ProyectoCalculatorService::class),
            $this->createMock(StockReservaService::class),
            new ForecastHandlerService($em, $this->createMock(FormFactoryInterface::class)),
        );

        $aceptado = $service->aceptarPresupuesto(42);

        self::assertSame($presupuesto, $aceptado);
        self::assertSame('aceptado', $presupuesto->getEstadoComercial());
        self::assertCount(4, $persistidos);
        self::assertCount(4, $proyecto->getGastos());
        self::assertCount(3, $forecasts);
        self::assertSame(['30.85', '60.00', '-10.00', '200.00'], array_map(static fn ($g) => $g->getBasePrevista(), $persistidos));
        self::assertSame(['30.85', '72.60', '-12.10', '242.00'], array_map(static fn ($g) => $g->getImportePrevisto(), $persistidos));
        self::assertSame(['12.60', '-2.10', '42.00'], array_map(static fn ($g) => $g->getIvaPrevisto(), array_slice($persistidos, 1)));
        self::assertSame([-72.6, 12.1, -242.0], array_map(static fn ($f) => $f->getImporteFr(), $forecasts));
        self::assertSame(['Material', 'Instalación', 'Ajuste', 'Servicio externo'], array_map(static fn ($g) => $g->getConcepto(), $persistidos));
        self::assertSame(['materiales', 'mano_obra_externa', 'varios', 'varios'], array_map(static fn ($g) => $g->getCategoria(), $persistidos));
        $fechaEsperada = \DateTimeImmutable::createFromInterface($presupuesto->getFechaAceptacion())->modify('+45 days')->format('Y-m-d');
        foreach ($persistidos as $gasto) {
            self::assertSame($presupuesto, $gasto->getDocumento());
            self::assertSame($proyecto, $gasto->getProyecto());
            self::assertSame(ProyectoGasto::ESTADO_PREVISTO, $gasto->getEstado());
            self::assertNull($gasto->getImporteReal());
            if ($gasto->getCategoria() === 'materiales') {
                self::assertSame($gasto->getBasePrevista(), $gasto->getImportePrevisto());
                self::assertNull($gasto->getTipoIvaPrevisto());
                self::assertFalse($gasto->isGeneraForecast());
                self::assertNull($gasto->getForecast());
            } else {
                self::assertSame('21.00', $gasto->getTipoIvaPrevisto());
                self::assertTrue($gasto->isGeneraForecast());
                self::assertNotNull($gasto->getForecast());
                self::assertSame($fechaEsperada, $gasto->getFechaPrevista()->format('Y-m-d'));
                self::assertSame($fechaEsperada, $gasto->getForecast()->getFechaFr()->format('Y-m-d'));
                self::assertEquals(-(float) $gasto->getImportePrevisto(), $gasto->getForecast()->getImporteFr());
                self::assertSame('P', $gasto->getForecast()->getEstadoFr());
            }
            self::assertTrue($gasto->esManual());
        }

        try {
            $service->aceptarPresupuesto(42);
            self::fail('Un presupuesto convertido no debe aceptarse de nuevo.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Solo se puede aceptar un documento entregado.', $exception->getMessage());
        }
        self::assertCount(4, $persistidos);
        self::assertCount(3, $forecasts);
    }
}
