<?php

namespace App\Service\Stock;

use App\Entity\Proyecto;
use App\Entity\ProyectoGasto;
use App\Entity\StockMovimiento;
use App\Repository\StockMovimientoRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Operaciones de mantenimiento de stock desde admin/stock.
 *
 * Este servicio está separado del flujo de facturas para que las acciones
 * administrativas puedan revisarse o retirarse sin tocar la entrada normal
 * de mercancía.
 */
final class StockGestionService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockMovimientoRepository $stockMovimientoRepository,
    ) {
    }

    /**
     * Consume todo el stock disponible de los grupos seleccionados para una
     * obra abierta y registra también el coste material de la obra.
     */
    public function asignarGruposAObra(array $grupos, Proyecto $proyecto): int
    {
        $this->validarObra($proyecto);

        $gruposNormalizados = $this->normalizarGrupos($grupos);
        $salidas = 0;
        $fecha = new \DateTime();

        foreach ($gruposNormalizados as $grupo) {
            $movimientos = $this->stockMovimientoRepository->findMovimientosDeGrupoStock(
                $grupo['descripcion'],
                $grupo['referenciaProveedor'],
                $grupo['facturaProveedorId'],
                $grupo['productoId'],
            );

            $cantidadDisponible = 0.0;
            $importeEntradas = 0.0;
            $cantidadEntradas = 0.0;

            foreach ($movimientos as $movimiento) {
                $cantidadMovimiento = (float) $movimiento->getCantidad();
                $cantidadDisponible += $movimiento->getCantidadConSigno();

                if ($movimiento->esEntrada()) {
                    $cantidadEntradas += $cantidadMovimiento;
                    $importeEntradas += $cantidadMovimiento
                        * (float) ($movimiento->getPrecioCosteUnitario() ?? 0);
                }
            }

            $cantidadDisponible = round($cantidadDisponible, 3);
            if ($cantidadDisponible <= 0) {
                continue;
            }

            $costeUnitario = $cantidadEntradas > 0
                ? $importeEntradas / $cantidadEntradas
                : 0.0;
            $importe = round($cantidadDisponible * $costeUnitario, 2);
            $producto = $movimientos[0]?->getProducto();

            $salida = new StockMovimiento();
            $salida
                ->setTipoMovimiento(StockMovimiento::TIPO_SALIDA_OBRA)
                ->setProducto($producto)
                ->setProyecto($proyecto)
                ->setDescripcionProducto($grupo['descripcion'])
                ->setReferenciaProveedor($grupo['referenciaProveedor'])
                ->setCantidad($cantidadDisponible)
                ->setPrecioCosteUnitario(round($costeUnitario, 2))
                ->setFecha($fecha)
                ->setObservaciones(
                    'Salida de stock asignada a la obra '
                    . ($proyecto->getNombre() ?: $proyecto->getId())
                    . ' · Cantidad: ' . $cantidadDisponible
                );

            $this->em->persist($salida);
            $this->crearGastoObra($proyecto, $grupo['descripcion'], $importe, $fecha);
            ++$salidas;
        }

        return $salidas;
    }

    /**
     * @return array<int, array{descripcion: string, referenciaProveedor: ?string, facturaProveedorId: ?int, productoId: ?int}>
     */
    private function normalizarGrupos(array $grupos): array
    {
        $resultado = [];

        foreach ($grupos as $grupo) {
            if (is_string($grupo)) {
                $grupo = json_decode($grupo, true);
            }

            if (!is_array($grupo)) {
                continue;
            }

            $descripcion = trim((string) ($grupo['descripcion'] ?? ''));
            if ($descripcion === '') {
                continue;
            }

            $referencia = trim((string) ($grupo['referenciaProveedor'] ?? ''));
            $facturaId = (int) ($grupo['facturaProveedorId'] ?? 0);
            $productoId = (int) ($grupo['productoId'] ?? 0);
            $clave = implode('|', [
                $descripcion,
                $referencia,
                $facturaId,
                $productoId,
            ]);

            if (!isset($resultado[$clave])) {
                $resultado[$clave] = [
                    'descripcion' => $descripcion,
                    'referenciaProveedor' => $referencia !== '' ? $referencia : null,
                    'facturaProveedorId' => $facturaId > 0 ? $facturaId : null,
                    'productoId' => $productoId > 0 ? $productoId : null,
                ];
            }
        }

        return array_values($resultado);
    }

    private function validarObra(Proyecto $proyecto): void
    {
        $hoy = new \DateTime();

        if ($proyecto->getFechaInicio() === null || $proyecto->getFechaInicio() > $hoy) {
            throw new \LogicException('Solo se puede asignar stock a una obra ya iniciada.');
        }

        if ($proyecto->isObraFinalizada()) {
            throw new \LogicException('La obra seleccionada no está abierta.');
        }
    }

    private function crearGastoObra(
        Proyecto $proyecto,
        string $descripcion,
        float $importe,
        \DateTimeInterface $fecha
    ): void {
        $importeFormateado = number_format($importe, 2, '.', '');

        $gasto = new ProyectoGasto();
        $gasto
            ->setProyecto($proyecto)
            ->setOrigen(ProyectoGasto::ORIGEN_MANUAL)
            ->setCategoria('materiales')
            ->setConcepto('Salida de stock - ' . $descripcion)
            ->setProveedor('Stock')
            ->setFechaPrevista($fecha)
            ->setFechaReal($fecha)
            ->setImportePrevisto($importeFormateado)
            ->setBasePrevista($importeFormateado)
            ->setTipoIvaPrevisto('0.00')
            ->setIvaPrevisto('0.00')
            ->setImporteReal($importeFormateado)
            ->setBaseReal($importeFormateado)
            ->setTipoIvaReal('0.00')
            ->setIvaReal('0.00')
            ->setRecargoReal('0.00')
            ->setAfectaCaja(false)
            ->setGeneraForecast(false)
            ->setNotas('Coste de material consumido desde stock.');

        $gasto->confirmar();
        $this->em->persist($gasto);
    }
}
