<?php

namespace App\Service\Historico;

final class HistoricoLinea
{
    public function __construct(
        private readonly string $descripcion,
        private readonly string $cantidad,
        private readonly string $precioUnitario,
        private readonly string $descuento,
        private readonly string $subtotal,
        private readonly string $totalIva,
        private readonly string $total,
    ) {
    }

    public function getDescripcion(): string
    {
        return $this->descripcion;
    }

    public function getCantidad(): string
    {
        return $this->cantidad;
    }

    public function getPrecioUnitario(): string
    {
        return $this->precioUnitario;
    }

    public function getDescuento(): string
    {
        return $this->descuento;
    }

    public function getSubtotal(): string
    {
        return $this->subtotal;
    }

    public function getTotalIva(): string
    {
        return $this->totalIva;
    }

    public function getTotal(): string
    {
        return $this->total;
    }
}
