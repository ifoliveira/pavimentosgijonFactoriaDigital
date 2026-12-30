<?php

namespace App\Service\Documento;


use App\Entity\Documento;
use App\Entity\DocumentoLinea;
use App\Entity\ManoObra;
use App\Entity\ProyectoGasto;
use App\Repository\DocumentoRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Documento\SerieService;
use App\Service\Documento\DocumentoCalculatorService;
use App\Service\Proyecto\ProyectoCalculatorService;
use App\Service\Proyecto\ProyectoService;
use App\Service\Documento\DocumentoEstadoService;
use App\Service\Stock\StockReservaService;
use App\Service\ForecastHandlerService;

class DocumentoEstadoService
{
    public function __construct(
        private DocumentoRepository $documentoRepository,
        private EntityManagerInterface $em,
        private SerieService $serieService,
        private DocumentoCalculatorService $documentoCalculatorService,
        private ProyectoCalculatorService $proyectoCalculatorService,
        private StockReservaService $stockReservaService,
        private ForecastHandlerService $forecastHandlerService,
    ) {
    }

    public function marcarComoEntregado(int $documentoId): void
    {
        $documento = $this->getDocumento($documentoId);

        if ($documento->getEstadoComercial() !== 'borrador') {
            throw new \RuntimeException('Solo se puede entregar un documento en borrador.');
        }

        $documento->setEstadoComercial('entregado');

        $this->em->flush();
    }

    public function aceptar(int $documentoId): void
    {
        $documento = $this->getDocumento($documentoId);

        if ($documento->getEstadoComercial() !== 'entregado') {
            throw new \RuntimeException('Solo se puede aceptar un documento entregado.');
        }

        if (!$documento->getCliente()) {
            throw new \RuntimeException('No se puede aceptar un documento sin cliente.');
        }

        if ($documento->getLineas()->isEmpty()) {
            throw new \RuntimeException('No se puede aceptar un documento sin líneas.');
        }

        $documento->setEstadoComercial('aceptado');
        $documento->setFechaAceptacion(new \DateTime());

        $this->em->flush();
    }

    public function rechazar(int $documentoId): void
    {
        $documento = $this->getDocumento($documentoId);

        if ($documento->getEstadoComercial() !== 'entregado') {
            throw new \RuntimeException('Solo se puede rechazar un documento entregado.');
        }

        $documento->setEstadoComercial('rechazado');


        // Libera las reservas activas asociadas a este presupuesto/documento.
        $this->stockReservaService->liberarReservasDocumento($documento);

        $this->em->flush();
    }

    private function getDocumento(int $id): Documento
    {
        $documento = $this->documentoRepository->find($id);

        if (!$documento) {
            throw new \RuntimeException('Documento no encontrado.');
        }

        return $documento;
    }

    public function aceptarPresupuesto(int $documentoId): Documento
    {
        return $this->em->wrapInTransaction(fn () => $this->procesarAceptacionPresupuesto($documentoId));
    }

    private function procesarAceptacionPresupuesto(int $documentoId): Documento
    {
        $presupuesto = $this->getDocumento($documentoId);

        if ($presupuesto->getTipoDocumento() !== 'presupuesto') {
            throw new \RuntimeException('Solo se puede aceptar un presupuesto.');
        }

        if ($presupuesto->getEstadoComercial() !== 'entregado') {
            throw new \RuntimeException('Solo se puede aceptar un documento entregado.');
        }

        if (!$presupuesto->getCliente()) {
            throw new \RuntimeException('No se puede aceptar un documento sin cliente.');
        }

        if (!$presupuesto->getProyecto()) {
            throw new \RuntimeException('No se puede aceptar un presupuesto sin proyecto.');
        }

        if ($presupuesto->getLineas()->isEmpty()) {
            throw new \RuntimeException('No se puede aceptar un documento sin líneas.');
        }

        foreach ($presupuesto->getLineas() as $linea) {
            if ($linea->isPendienteClasificarFacturacion()) {
                throw new \RuntimeException('Hay líneas pendientes de clasificar para facturación.');
            }
        }

        $presupuesto->setEstadoComercial('aceptado');
        $presupuesto->setFechaAceptacion(new \DateTime());

        // Consume las reservas del presupuesto original.
        // Esto crea StockMovimiento de salida y marca reservas como consumidas.
        $this->stockReservaService->consumirReservasDocumento($presupuesto);        

        $this->crearGastosPrevistos($presupuesto);

        $proyecto = $presupuesto->getProyecto();
        $this->em->flush();

        $this->proyectoCalculatorService->recalcularProyecto($proyecto, false);

        return $presupuesto;
    }

    private function crearGastosPrevistos(Documento $presupuesto): void
    {
        $proyecto = $presupuesto->getProyecto();
        $fechaServicios = \DateTimeImmutable::createFromInterface($presupuesto->getFechaAceptacion())
            ->modify('+45 days');

        foreach ($presupuesto->getLineas() as $linea) {
            $costeUnitario = (float) $linea->getCosteUnitario();
            if ($costeUnitario == 0.0) {
                continue;
            }

            $importe = number_format($costeUnitario * (float) $linea->getCantidad(), 2, '.', '');
            $descripcion = trim((string) $linea->getDescripcion());
            $esServicio = in_array($linea->getTipoLinea(), ['servicio', 'mano_obra'], true);
            $gasto = new ProyectoGasto();
            $gasto->setDocumento($presupuesto);
            // Previsión editable que podrá asociarse después a una factura de proveedor.
            $gasto->setOrigen(ProyectoGasto::ORIGEN_MANUAL);
            $gasto->setCategoria(match ($linea->getTipoLinea()) {
                'producto' => 'materiales',
                'mano_obra' => 'mano_obra_externa',
                default => 'varios',
            });
            $gasto->setConcepto(mb_substr($descripcion !== '' ? $descripcion : 'Concepto del presupuesto', 0, 255));
            $gasto->setFechaPrevista($esServicio ? $fechaServicios : new \DateTime());
            $gasto->setBasePrevista($importe);
            $gasto->setImportePrevisto($importe);
            if ($esServicio) {
                $iva = round((float) $importe * 0.21, 2);
                $gasto->setTipoIvaPrevisto('21.00');
                $gasto->setIvaPrevisto(number_format($iva, 2, '.', ''));
                $gasto->setImportePrevisto(number_format((float) $importe + $iva, 2, '.', ''));
            }
            $gasto->setGeneraForecast($esServicio);
            $gasto->setNotas(($esServicio
                ? "Generado al aceptar el presupuesto. Previsión con IVA del 21 %.\n"
                : "Generado al aceptar el presupuesto. Coste previsto sin IVA.\n") . $descripcion);
            $proyecto->addGasto($gasto);
            $this->em->persist($gasto);
            if ($esServicio) {
                $this->forecastHandlerService->sincronizarForecastSiProcede($gasto);
            }
        }
    }

    private function crearDocumentoDesdeLineas(
        Documento $presupuestoOrigen,
        string $tipoDocumento,
        array $lineasOrigen
    ): Documento {
        $documentoNuevo = new Documento();

        $documentoNuevo->setTipoDocumento($tipoDocumento);
        $documentoNuevo->setCliente($presupuestoOrigen->getCliente());
        $documentoNuevo->setProyecto($presupuestoOrigen->getProyecto());
        $documentoNuevo->setNotas($presupuestoOrigen->getNotas());
        $documentoNuevo->setEstadoComercial('borrador');
        $documentoNuevo->setEstadoCobro('no_aplica');
        $documentoNuevo->setEstadoEjecucion('pendiente');
        $documentoNuevo->setFechaEmision(new \DateTime());

        $this->serieService->asignarNumeracion($documentoNuevo);

        $this->em->persist($documentoNuevo);

        $posicion = 1;

        foreach ($lineasOrigen as $lineaOrigen) {
            $lineaNueva = $this->copiarLineaDocumento($lineaOrigen);
            $lineaNueva->setPosicion($posicion);

            $documentoNuevo->addLinea($lineaNueva);

            $posicion++;
        }

        $this->recalcularTotalesDocumento($documentoNuevo);

        return $documentoNuevo;
    }
    private function copiarLineaDocumento(DocumentoLinea $lineaOrigen): DocumentoLinea
    {
        $lineaNueva = new DocumentoLinea();

        $lineaNueva->setTipoLinea($lineaOrigen->getTipoLinea());
        $lineaNueva->setProducto($lineaOrigen->getProducto());
        $lineaNueva->setDescripcion($lineaOrigen->getDescripcion());
        $lineaNueva->setCantidad($lineaOrigen->getCantidad());
        $lineaNueva->setUnidad($lineaOrigen->getUnidad());
        $lineaNueva->setPrecioUnitario($lineaOrigen->getPrecioUnitario());
        $lineaNueva->setCosteUnitario($lineaOrigen->getCosteUnitario());
        $lineaNueva->setDescuento($lineaOrigen->getDescuento());
        $lineaNueva->setTipoIva($lineaOrigen->getTipoIva());
        $lineaNueva->setAfectaStock(false);
        $lineaNueva->setStockMovido(false);
        $lineaNueva->setOrigenLinea($lineaOrigen->getOrigenLinea());
        $lineaNueva->setCatalogoProducto($lineaOrigen->getCatalogoProducto());
        $lineaNueva->setDestinoFacturacion($lineaOrigen->getDestinoFacturacion());

        $lineaNueva->setSubtotal($lineaOrigen->getSubtotal());
        $lineaNueva->setTotalIva($lineaOrigen->getTotalIva());
        $lineaNueva->setTotalCoste($lineaOrigen->getTotalCoste());

        return $lineaNueva;
    }

    private function recalcularTotalesDocumento(Documento $documento): void
    {
        $baseImponible = 0.0;
        $totalIva = 0.0;
        $total = 0.0;

        foreach ($documento->getLineas() as $linea) {
            $subtotal = (float) $linea->getSubtotal();
            $iva = (float) $linea->getTotalIva();

            $baseImponible += $subtotal;
            $totalIva += $iva;
            $total += $subtotal + $iva;
        }

        $documento->setBaseImponible(number_format($baseImponible, 2, '.', ''));
        $documento->setTotalIva(number_format($totalIva, 2, '.', ''));
        $documento->setTotal(number_format($total, 2, '.', ''));
        $this->documentoCalculatorService->recalcularCostesDocumento($documento);
    }

}
