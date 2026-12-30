<?php

namespace App\Service\Stock;

use App\Entity\Productos;
use App\Repository\ProductosRepository;

/**
 * Limpieza segura del catálogo de productos.
 *
 * Los productos no se eliminan porque pueden estar referenciados por
 * facturas. Solo se cambia la marca de obsoleto y se conservan todas sus
 * relaciones históricas.
 */
final class ProductoCatalogoLimpiezaService
{
    public function __construct(
        private readonly ProductosRepository $productosRepository,
    ) {
    }

    /**
     * Marca como obsoletos los productos elegidos, verificando que el
     * producto que se conserva no forme parte de esa selección.
     */
    public function marcarObsoletos(array $ids, ?int $conservarId): int
    {
        $ids = $this->normalizarIds($ids);

        if ($ids === []) {
            throw new \LogicException('Selecciona al menos un producto para marcar como obsoleto.');
        }

        if ($conservarId === null || $conservarId <= 0) {
            throw new \LogicException('Selecciona el producto que quieres conservar.');
        }

        if (in_array($conservarId, $ids, true)) {
            throw new \LogicException('El producto que conservas no puede marcarse como obsoleto.');
        }

        $conservar = $this->productosRepository->find($conservarId);
        if (!$conservar) {
            throw new \LogicException('El producto que quieres conservar ya no existe.');
        }

        if ($conservar->isObsoleto()) {
            throw new \LogicException('El producto que conservas debe estar activo.');
        }

        $productos = $this->productosRepository->findBy(['id' => $ids]);
        if (count($productos) !== count($ids)) {
            throw new \LogicException('Uno de los productos seleccionados ya no existe.');
        }

        $cantidad = 0;
        foreach ($productos as $producto) {
            if (!$producto->isObsoleto()) {
                $producto->setObsoleto(true);
                ++$cantidad;
            }
        }

        return $cantidad;
    }

    /**
     * Permite deshacer una selección de obsoletos desde la misma pantalla.
     */
    public function reactivar(array $ids): int
    {
        $ids = $this->normalizarIds($ids);

        if ($ids === []) {
            throw new \LogicException('Selecciona al menos un producto para reactivar.');
        }

        $productos = $this->productosRepository->findBy(['id' => $ids]);
        if (count($productos) !== count($ids)) {
            throw new \LogicException('Uno de los productos seleccionados ya no existe.');
        }

        $cantidad = 0;
        foreach ($productos as $producto) {
            if ($producto->isObsoleto()) {
                $producto->setObsoleto(false);
                ++$cantidad;
            }
        }

        return $cantidad;
    }

    /**
     * @return int[]
     */
    private function normalizarIds(array $ids): array
    {
        $idsNormalizados = [];

        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $idsNormalizados[$id] = $id;
            }
        }

        return array_values($idsNormalizados);
    }
}
