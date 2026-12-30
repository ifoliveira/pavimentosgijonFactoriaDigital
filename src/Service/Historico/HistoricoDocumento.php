<?php

namespace App\Service\Historico;

final class HistoricoDocumento
{
    /** @param HistoricoLinea[] $lineas */
    public function __construct(
        private readonly string $origen,
        private readonly int $id,
        private readonly string $tipoDocumento,
        private readonly ?string $serie,
        private readonly ?int $numero,
        private readonly ?\DateTimeImmutable $fechaEmision,
        private readonly ?string $clienteNombre,
        private readonly ?string $clienteDni,
        private readonly ?string $clienteDireccion,
        private readonly string $baseImponible,
        private readonly string $totalIva,
        private readonly string $total,
        private readonly ?string $estadoCobro,
        private readonly ?string $estadoComercial,
        private readonly ?string $pdfOriginal,
        private readonly array $lineas = [],
        private readonly ?string $documentoRectificado = null,
    ) {
    }

    public function getOrigen(): string { return $this->origen; }
    public function getId(): int { return $this->id; }
    public function getHistoricoId(): string { return $this->origen . '-' . $this->id; }
    public function getTipoDocumento(): string { return $this->tipoDocumento; }
    public function getSerie(): ?string { return $this->serie; }
    public function getNumero(): ?int { return $this->numero; }
    public function getFechaEmision(): ?\DateTimeImmutable { return $this->fechaEmision; }
    public function getClienteNombre(): ?string { return $this->clienteNombre; }
    public function getClienteDni(): ?string { return $this->clienteDni; }
    public function getClienteDireccion(): ?string { return $this->clienteDireccion; }
    public function getBaseImponible(): string { return $this->baseImponible; }
    public function getTotalIva(): string { return $this->totalIva; }
    public function getTotal(): string { return $this->total; }
    public function getEstadoCobro(): ?string { return $this->estadoCobro; }
    public function getEstadoComercial(): ?string { return $this->estadoComercial; }
    public function getPdfOriginal(): ?string { return $this->pdfOriginal; }
    /** @return HistoricoLinea[] */
    public function getLineas(): array { return $this->lineas; }
    public function getDocumentoRectificado(): ?string { return $this->documentoRectificado; }

    public function getNumeroFormateado(): string
    {
        if ($this->serie !== null && $this->numero !== null) {
            return sprintf('%s-%04d', $this->serie, $this->numero);
        }

        return $this->pdfOriginal ?: sprintf('%s-%d', strtoupper($this->tipoDocumento), $this->id);
    }

    public function isRectificativa(): bool
    {
        return $this->tipoDocumento === 'ticket_rectificativo';
    }
}
