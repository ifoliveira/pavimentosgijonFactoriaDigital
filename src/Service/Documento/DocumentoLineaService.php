<?php

namespace App\Service\Documento;

use App\Entity\Documento;
use App\Entity\StockReserva;
use App\Entity\DocumentoLinea;
use App\Repository\ProductosRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\Repository\DocumentoLineaRepository;
use App\Service\Proyecto\ProyectoCalculatorService;
use App\Entity\CatalogoProducto;
use App\Repository\StockMovimientoRepository;
use App\Repository\StockReservaRepository;


class DocumentoLineaService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ProductosRepository $productosRepository,
        private DocumentoLineaRepository $lineaRepository,
        private ProyectoCalculatorService $proyectoService,
        private StockMovimientoRepository $stockMovimientoRepository,
        private StockReservaRepository $stockReservaRepository,
        private DescripcionPresupuestoFormatter $descripcionPresupuestoFormatter,
        private DocumentoCalculatorService $documentoCalculatorService
    ) {}

    public function obtenerEstadoIvaFactura(Documento $documento): array
    {
        $tipos = [];

        foreach ($documento->getLineas() as $linea) {
            if (!$linea->isFacturaObra()) {
                continue;
            }

            $tipo = (int) round((float) $linea->getTipoIva());
            $tipos[$tipo] = $tipo;
        }

        $tipos = array_values($tipos);
        sort($tipos);

        if (count($tipos) === 0) {
            return [
                'valor' => 21,
                'mixto' => false,
                'tieneLineasFactura' => false,
                'tipos' => [],
            ];
        }

        if (count($tipos) === 1 && in_array($tipos[0], [10, 21], true)) {
            return [
                'valor' => $tipos[0],
                'mixto' => false,
                'tieneLineasFactura' => true,
                'tipos' => $tipos,
            ];
        }

        return [
            'valor' => null,
            'mixto' => true,
            'tieneLineasFactura' => true,
            'tipos' => $tipos,
        ];
    }

    public function resolverTipoIvaParaNuevaLineaFactura(Documento $documento): float
    {
        $estado = $this->obtenerEstadoIvaFactura($documento);

        if ($estado['mixto']) {
            throw new \RuntimeException(
                'Hay líneas de factura con distintos tipos de IVA. Selecciona primero un IVA de factura común.'
            );
        }

        return (float) $estado['valor'];
    }

    public function resolverTipoLineaBudgetFlow(mixed $tipoBudgetFlow, string $fallback): string
    {
        if (!is_string($tipoBudgetFlow)) {
            return $fallback;
        }

        return match (mb_strtolower(trim($tipoBudgetFlow))) {
            'producto' => 'producto',
            'servicio' => 'servicio',
            default => $fallback,
        };
    }

    public function cambiarIvaLineasFactura(Documento $documento, float $tipoIva): void
    {
        $this->asegurarDocumentoEditable($documento);

        if (!in_array((int) $tipoIva, [10, 21], true)) {
            throw new \InvalidArgumentException('Tipo de IVA de factura no permitido.');
        }

        foreach ($documento->getLineas() as $linea) {
            if (!$linea->isFacturaObra()) {
                continue;
            }

            $linea->setTipoIva(number_format($tipoIva, 2, '.', ''));
        }

        $this->documentoCalculatorService->recalcularDocumento($documento);

        if ($documento->getProyecto()) {
            $this->proyectoService->recalcularProyecto($documento->getProyecto(), false);
        }

        $this->em->flush();
    }

    public function crearLinea(
        Documento $documento,
        string $descripcion,
        ?float $coste,
        float $cantidad,
        float $precio,
        float $descuento,
        ?int $productoId,
        int $lineaId,
        string $tipo,
        string $destinoFacturacion = DocumentoLinea::DESTINO_FACTURA_OBRA,
        string $origenLinea = 'manual',
        float $tipoIva = 21.0,
        bool $permitirCantidadNegativa = false
    ): DocumentoLinea {

        $this->asegurarDocumentoEditable($documento);

        if ($cantidad === 0.0 || ($cantidad < 0.0 && !$permitirCantidadNegativa)) {
            throw new \InvalidArgumentException('La cantidad debe ser mayor que cero. Solo los presupuestos complementarios admiten cantidades negativas.');
        }

        $descripcionFormateada = $this->descripcionPresupuestoFormatter->formatear($descripcion);
        $esEdicion = $lineaId > 0;
        $productoAnteriorId = null;

        if ($esEdicion) {
            // editar línea existente
            $linea = $this->lineaRepository->find($lineaId);

            if (!$linea) {
                throw new \RuntimeException('No se ha encontrado la línea a editar.');
            }

            if ($linea->getDocumento()?->getId() !== $documento->getId()) {
                throw new \RuntimeException('La línea no pertenece a este documento.');
            }

            $linea->setDocumento($documento);

            if (!$documento->getLineas()->contains($linea)) {
                $documento->addLinea($linea);
            }

            $productoAnteriorId = $linea->getProducto()?->getId();
            $linea->setDescripcion(trim($descripcion));
            $linea->setTipoLinea($tipo);

        } else {
            $linea = new DocumentoLinea();
            $linea->setDocumento($documento);
            $linea->setDescripcion(trim($descripcionFormateada));
            $linea->setTipoLinea($tipo);
            $linea->setUnidad('ud');
            $linea->setPosicion(count($documento->getLineas()) + 1);

            $documento->addLinea($linea);
        }        

        if ($documento->getTipoDocumento() === 'presupuesto') {
            $destinoFacturacion = DocumentoLinea::DESTINO_FACTURA_OBRA;
        } elseif (!$destinoFacturacion) {
            $destinoFacturacion = $this->resolverDestinoFacturacionPorDefecto($tipo);
        }

        $linea->setDestinoFacturacion($destinoFacturacion);

        if ($tipo === 'comentario') {
            $linea->setCantidad('1.000');
            $linea->setPrecioUnitario('0.00');
            $linea->setCosteUnitario('0.00');
            $linea->setDescuento('0.00');
            $linea->setTipoIva(
                    number_format($tipoIva, 2, '.', '')
                    );
            $linea->setSubtotal('0.00');
            $linea->setTotalIva('0.00');
            $linea->setTotalCoste('0.00');
            $linea->setProducto(null);
            $linea->setCatalogoProducto(null);
            $linea->setOrigenLinea('manual');
            $linea->setAfectaStock(false);
            $linea->setStockMovido(false);

            $this->em->persist($linea);
            $this->recalcularTotalesDocumento($documento);

            if ($documento->getProyecto()) {
                $this->proyectoService->recalcularProyecto($documento->getProyecto());
            }

            $this->em->flush();

            return $linea;
        }

        $linea->setCantidad(number_format($cantidad, 3, '.', ''));
        $linea->setDescuento(number_format($descuento, 2, '.', ''));
        $linea->setTipoIva(
                    number_format($tipoIva, 2, '.', '')
                    );

        /*
        * REGLA NUEVA:
        * - Si hay productoId, viene de la tabla Productos.
        * - Si no hay productoId, la línea puede seguir siendo tipo producto,
        *   pero sin producto asociado.
        */
        if ($productoId) {
            $producto = $this->productosRepository->find($productoId);

            if ($producto) {
                $linea->setProducto($producto);
                $linea->setOrigenLinea('producto');
                $linea->setCatalogoProducto(null);

                if (!$esEdicion || $productoAnteriorId !== $producto->getId()) {
                    $costeUnitario = method_exists($producto, 'getPrecioPd')
                        ? (float) $producto->getPrecioPd()
                        : 0.0;

                    $linea->setCosteUnitario(number_format($costeUnitario, 2, '.', ''));
                    $linea->setCosteUnitarioBase(number_format($costeUnitario, 2, '.', ''));
                    $linea->setPrecioCosteUnitario(number_format($costeUnitario, 2, '.', ''));
                }
            } else {
                // Si por lo que sea llega un id inválido, no bloqueamos la creación.
                $linea->setProducto(null);
                $linea->setCatalogoProducto(null);
                $linea->setOrigenLinea($origenLinea ?: 'manual');

                if (!$esEdicion) {
                    $linea->setCosteUnitario('0.00');
                    $linea->setCosteUnitarioBase('0.00');
                    $linea->setPrecioCosteUnitario('0.00');
                }
            }

          

        } else {
            $linea->setProducto(null);
            $linea->setCatalogoProducto(null);

            // Aquí está el cambio importante:
            // respetamos el origen que venga del formulario.
            $linea->setOrigenLinea($origenLinea ?: 'manual');

            if (!$esEdicion) {
                $costeUnitario = $coste !== null ? (float) $coste : 0.0;
                $linea->setCosteUnitario(number_format($costeUnitario, 2, '.', ''));
                $linea->setCosteUnitarioBase(number_format($costeUnitario, 2, '.', ''));
                $linea->setPrecioCosteUnitario(number_format($costeUnitario, 2, '.', ''));
            }
        }

        /*
        * De momento, una línea manual no mueve stock.
        * Cuando añadas StockReserva, entonces:
        * origenLinea = stock
        * afectaStock = true
        */
        if ($linea->getOrigenLinea() === 'stock') {
            $linea->setAfectaStock(true);
        } else {
            $linea->setAfectaStock(false);
        }

        $this->em->persist($linea);

        $this->recalcularImportesLinea($linea, $precio);
        $this->recalcularTotalesDocumento($documento);

        $this->crearReservaSiHayStockDisponible($linea, $documento, (float) $linea->getCantidad());

      

        if ($documento->getProyecto()) {
            $this->proyectoService->recalcularProyecto($documento->getProyecto());
        }

        $this->em->flush();

        return $linea;
    }

    private function crearReservaSiHayStockDisponible(
        DocumentoLinea $linea,
        Documento $documento,
        float $cantidad
    ): void {
        $producto = $linea->getProducto();

        if (!$producto) {
            return;
        }

        // Si la línea ya tenía reserva, no crear otra.
        if ($linea->getStockReserva()) {
            return;
        }

        $stockFisico = $this->stockMovimientoRepository->getStockFisicoPorProducto($producto);
        $stockReservado = $this->stockReservaRepository->getCantidadReservadaPorProducto($producto);
        $stockDisponible = $stockFisico - $stockReservado;

        if ($stockDisponible < $cantidad) {
            $linea->setAfectaStock(false);
            return;
        }

        $reserva = new StockReserva();

        $reserva->setProducto($producto);
        $reserva->setDocumento($documento);
        $reserva->setDocumentoLinea($linea);
        $reserva->setProyecto($documento->getProyecto());
        $reserva->setDescripcionProducto($linea->getDescripcion());
        $reserva->setCantidad($cantidad);
        $reserva->setCosteUnitario($linea->getCosteUnitario());
        $reserva->setEstado(StockReserva::ESTADO_RESERVADA);
        $reserva->setFechaCaducidad((new \DateTime())->modify('+30 days'));

        $reserva->setObservaciones(
            'Reserva creada automáticamente desde documento ' .
            ($documento->getId() ?: '')
        );

        $linea->setStockReserva($reserva);
        $linea->setOrigenLinea('stock');
        $linea->setAfectaStock(true);
        $linea->setStockMovido(false);

        $this->em->persist($reserva);
    }

    private function recalcularImportesLinea(DocumentoLinea $linea, float $precioConIva): void
    {
        $cantidad = (float) $linea->getCantidad();
        $descuento = (float) $linea->getDescuento();
        $tipoIva = (float) $linea->getTipoIva();

        if ($tipoIva < 0) {
            $tipoIva = 0;
        }

        $precioConIva = round($precioConIva, 2);

        /*
        * 1. Precio unitario sin IVA
        * Este es el que se guarda en precioUnitario
        */
        $precioSinIva = $precioConIva / (1 + ($tipoIva / 100));

        /*
        * 2. Total final con IVA, partiendo SIEMPRE del precio con IVA
        */
        $totalBrutoConIva = $cantidad * $precioConIva;
        $importeDescuentoConIva = $totalBrutoConIva * ($descuento / 100);
        $totalConIva = round($totalBrutoConIva - $importeDescuentoConIva, 2);

        /*
        * 3. Base imponible total sin IVA
        */
        $subtotalBruto = $cantidad * $precioSinIva;
        $importeDescuentoSinIva = $subtotalBruto * ($descuento / 100);
        $subtotal = round($subtotalBruto - $importeDescuentoSinIva, 2);

        /*
        * 4. IVA calculado por diferencia
        * Así el total SIEMPRE cuadra con el precio con IVA
        */
        $totalIva = round($totalConIva - $subtotal, 2);

        $linea->setPrecioUnitario(number_format($precioSinIva, 4, '.', ''));
        $linea->setSubtotal(number_format($subtotal, 2, '.', ''));
        $linea->setTotalIva(number_format($totalIva, 2, '.', ''));
        $this->documentoCalculatorService->recalcularCosteLinea($linea);
    }

    public function recalcularTotalesDocumento(Documento $documento): void
        {
            $baseImponible = 0.0;
            $totalIva = 0.0;

            foreach ($documento->getLineas() as $linea) {
                $baseImponible += (float) $linea->getSubtotal();
                $totalIva += (float) $linea->getTotalIva();
            }

            $documento->setBaseImponible(number_format($baseImponible, 2, '.', ''));
            $documento->setTotalIva(number_format($totalIva, 2, '.', ''));
            $documento->setTotal(number_format($baseImponible + $totalIva, 2, '.', ''));
            $this->documentoCalculatorService->recalcularCostesDocumento($documento);
        }  

    public function actualizarCosteEstimado(DocumentoLinea $linea, float $costeUnitario): void
    {
        if (!is_finite($costeUnitario) || $costeUnitario < 0) {
            throw new \InvalidArgumentException('El coste estimado debe ser un número mayor o igual que cero.');
        }

        $documento = $linea->getDocumento();

        if (!$documento) {
            throw new \RuntimeException('La línea no tiene documento asociado.');
        }

        $this->asegurarDocumentoEditable($documento);

        $costeNormalizado = number_format(round($costeUnitario, 2), 2, '.', '');

        $linea->setCosteUnitario($costeNormalizado);
        $linea->setCosteUnitarioBase($costeNormalizado);

        $this->documentoCalculatorService->recalcularCostesDocumento($documento);
        $this->em->flush();
    }

    public function eliminarLinea(DocumentoLinea $linea): void
    {
        $documento = $linea->getDocumento();

        if (!$documento) {
            throw new \RuntimeException('La línea no tiene documento asociado.');
        }

        $this->asegurarDocumentoEditable($documento);

        $documento->removeLinea($linea);
        $this->em->remove($linea);

        $this->reordenarPosiciones($documento);
        $this->recalcularTotalesDocumento($documento);

        if ($documento->getProyecto()) {
            $this->proyectoService->recalcularProyecto($documento->getProyecto());
        }        

        $this->em->flush();
    }

    public function crearLineaDeDescuento(Documento $documento, DocumentoLinea $origen, float $cantidad): DocumentoLinea
    {
        $this->asegurarDocumentoEditable($documento);

        if ($cantidad <= 0 || $cantidad > abs((float) $origen->getCantidad())) {
            throw new \InvalidArgumentException('La cantidad a descontar debe ser mayor que cero y no superar la cantidad original.');
        }

        $linea = (new DocumentoLinea())
            ->setPosicion(count($documento->getLineas()) + 1)
            ->setTipoLinea($origen->getTipoLinea())
            ->setDestinoFacturacion($origen->getDestinoFacturacion())
            ->setProducto($origen->getProducto())
            ->setCatalogoProducto($origen->getCatalogoProducto())
            ->setDescripcion($origen->getDescripcion())
            ->setCantidad(number_format(-$cantidad, 3, '.', ''))
            ->setUnidad($origen->getUnidad())
            ->setPrecioUnitario($origen->getPrecioUnitario())
            ->setCosteUnitario($origen->getCosteUnitario())
            ->setDescuento($origen->getDescuento())
            ->setTipoIva($origen->getTipoIva())
            ->setAfectaStock(false)
            ->setStockMovido(false)
            ->setOrigenLinea('descuento_presupuesto');

        $documento->addLinea($linea);
        $this->documentoCalculatorService->recalcularLinea($linea);
        $this->em->persist($linea);
        $this->recalcularTotalesDocumento($documento);

        if ($documento->getProyecto()) {
            $this->proyectoService->recalcularProyecto($documento->getProyecto());
        }

        $this->em->flush();

        return $linea;
    }

    private function reordenarPosiciones(Documento $documento): void
    {
        $posicion = 1;

        $lineas = $documento->getLineas()->toArray();

        usort($lineas, static function (DocumentoLinea $a, DocumentoLinea $b) {
            return $a->getPosicion() <=> $b->getPosicion();
        });

        foreach ($lineas as $linea) {
            $linea->setPosicion($posicion);
            $posicion++;
        }
    }    

    public function crearLineaDesdeConfigurador(
        Documento $documento,
        string $descripcion,
        float $cantidad,
        float $precioConIva,
        float $costeUnitario,
        string $tipoLinea,
        ?CatalogoProducto $catalogoProducto = null,
        string $origenLinea = 'configurador',
        float $tipoIva = 21.00,
        bool $flush = true,
        string $destinoFacturacion = null,
        ?float $ivaCoste = null,
        bool $tieneRecargoEquivalencia = false,
        ?float $porcentajeRecargoEquivalencia = null
    ): DocumentoLinea { 
        $this->asegurarDocumentoEditable($documento);

        $linea = new DocumentoLinea();

        $linea->setDocumento($documento);
        $linea->setDescripcion(trim($descripcion));
        $linea->setTipoLinea($tipoLinea);
        $linea->setUnidad('ud');
        $linea->setPosicion(count($documento->getLineas()) + 1);

        $linea->setCantidad(number_format($cantidad, 3, '.', ''));
        $linea->setDescuento('0.00');
        $linea->setTipoIva(number_format($tipoIva, 2, '.', ''));
        $linea->setCosteUnitario(number_format($costeUnitario, 2, '.', ''));
        $ivaCoste = $ivaCoste ?? 0.00;


        $porcentajeRecargoEquivalencia = $porcentajeRecargoEquivalencia ?? 0.00;

        $importeIvaCosteUnitario = $costeUnitario * ($ivaCoste / 100);
        $importeRecargoUnitario = $costeUnitario * ($porcentajeRecargoEquivalencia / 100);

        $precioCosteUnitario = $costeUnitario
            + $importeIvaCosteUnitario
            + $importeRecargoUnitario;

        $linea->setCosteUnitarioBase(number_format($costeUnitario, 2, '.', ''));
        $linea->setPorcentajeIva(number_format($ivaCoste, 2, '.', ''));
        $linea->setImporteIvaUnitario(number_format($importeIvaCosteUnitario, 2, '.', ''));
        $linea->setTieneRecargoEquivalencia($tieneRecargoEquivalencia);
        $linea->setPorcentajeRecargoEquivalencia(number_format($porcentajeRecargoEquivalencia, 2, '.', ''));
        $linea->setImporteRecargoUnitario(number_format($importeRecargoUnitario, 2, '.', ''));
        $linea->setPrecioCosteUnitario(number_format($precioCosteUnitario, 2, '.', ''));        

        $linea->setProducto(null);
        $linea->setCatalogoProducto($catalogoProducto);
        $linea->setOrigenLinea($origenLinea);

        if (!$destinoFacturacion) {
            $destinoFacturacion = $this->resolverDestinoFacturacionPorDefecto($tipoLinea);
        }

        $linea->setDestinoFacturacion($destinoFacturacion);        

        $documento->addLinea($linea);

 

        $this->em->persist($linea);

        $this->recalcularImportesLinea($linea, $precioConIva);

        if ($flush) {
            $this->recalcularTotalesDocumento($documento);

            if ($documento->getProyecto()) {
                $this->proyectoService->recalcularProyecto($documento->getProyecto());
            }

            $this->em->flush();
        }

        return $linea;
    }    

    public function eliminarLineasDocumento(
        Documento $documento,
        bool $flush = true
    ): void {
        $this->asegurarDocumentoEditable($documento);

        foreach ($documento->getLineas()->toArray() as $linea) {
            $documento->removeLinea($linea);
            $this->em->remove($linea);
        }

        $this->recalcularTotalesDocumento($documento);

        if ($documento->getProyecto()) {
            $this->proyectoService->recalcularProyecto($documento->getProyecto());
        }

        if ($flush) {
            $this->em->flush();
        }
    }   
    
    public function eliminarLineasDocumentoPorOrigenes(
        Documento $documento,
        array $origenes,
        bool $flush = true
    ): void {
        $this->asegurarDocumentoEditable($documento);

        foreach ($documento->getLineas()->toArray() as $linea) {
            if (!in_array($linea->getOrigenLinea(), $origenes, true)) {
                continue;
            }

            $documento->removeLinea($linea);
            $this->em->remove($linea);
        }

        $this->recalcularTotalesDocumento($documento);

        if ($documento->getProyecto()) {
            $this->proyectoService->recalcularProyecto($documento->getProyecto());
        }

        if ($flush) {
            $this->em->flush();
        }
    }

    public function recalcularDocumentoCompleto(
        Documento $documento,
        bool $flush = true
    ): void {
        $this->reordenarPosiciones($documento);
        $this->recalcularTotalesDocumento($documento);

        if ($documento->getProyecto()) {
            $this->proyectoService->recalcularProyecto($documento->getProyecto());
        }

        if ($flush) {
            $this->em->flush();
        }
    }    

    private function resolverDestinoFacturacionPorDefecto(string $tipo): string
    {
        return match ($tipo) {
            'producto', 'servicio', 'mano_obra', 'descuento' => DocumentoLinea::DESTINO_FACTURA_OBRA,
            'comentario' => DocumentoLinea::DESTINO_NO_FACTURABLE,
            default => DocumentoLinea::DESTINO_PENDIENTE,
        };
    }

    private function asegurarDocumentoEditable(Documento $documento): void
    {
        if (
            $documento->getTipoDocumento() === 'presupuesto'
            && in_array($documento->getEstadoComercial(), ['aceptado', 'convertido'], true)
        ) {
            throw new \RuntimeException('El presupuesto aceptado no se puede modificar. Crea un presupuesto complementario para cambiar el importe.');
        }
    }
}
