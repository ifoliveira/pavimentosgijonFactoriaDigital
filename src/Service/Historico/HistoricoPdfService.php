<?php

namespace App\Service\Historico;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class HistoricoPdfService
{
    public function __construct(private readonly string $ticketsDir)
    {
    }

    public function original(HistoricoDocumento $documento): ?BinaryFileResponse
    {
        $nombre = $documento->getPdfOriginal();
        if (!$nombre) {
            return null;
        }

        $nombre = basename($nombre);
        if ($nombre !== $documento->getPdfOriginal()) {
            return null;
        }

        $ruta = rtrim($this->ticketsDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $nombre;
        if (!is_file($ruta) || !is_readable($ruta)) {
            return null;
        }

        $response = new BinaryFileResponse($ruta);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $nombre);
        return $response;
    }
}
