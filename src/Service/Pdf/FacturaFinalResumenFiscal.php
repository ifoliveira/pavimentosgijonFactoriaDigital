<?php

namespace App\Service\Pdf;

use App\Entity\Documento;

final class FacturaFinalResumenFiscal
{
    public function construir(Documento $factura): ?array
    {
        $resumenActual = $factura->getResumenFacturaFinal();
        $proyecto = $factura->getProyecto();
        if ($resumenActual === null || $proyecto === null) {
            return null;
        }

        $anticipos = [];
        foreach ($proyecto->getCobros() as $cobro) {
            $anticipo = $cobro->getFacturaAnticipo();
            if ($anticipo !== null && $anticipo !== $factura) {
                $clave = $anticipo->getId() !== null ? 'id-'.$anticipo->getId() : 'obj-'.spl_object_id($anticipo);
                $anticipos[$clave] = $anticipo;
            }
        }

        $gruposFactura = $this->agruparPorIva($factura);
        $gruposAnticipos = [];
        $baseAnticipos = $ivaAnticipos = $totalAnticipos = '0.00';
        $referencias = [];
        foreach ($anticipos as $anticipo) {
            $referencias[] = $anticipo->getNumeroFormateado();
            $baseAnticipos = bcadd($baseAnticipos, $anticipo->getBaseImponible(), 2);
            $ivaAnticipos = bcadd($ivaAnticipos, $anticipo->getTotalIva(), 2);
            $totalAnticipos = bcadd($totalAnticipos, $anticipo->getTotal(), 2);
            $gruposAnticipos = $this->sumarGrupos($gruposAnticipos, $this->agruparPorIva($anticipo));
        }

        $gruposReforma = $this->sumarGrupos($gruposFactura, $gruposAnticipos);

        return [
            'reforma' => [
                'grupos' => array_values($gruposReforma),
                'base' => bcadd($factura->getBaseImponible(), $baseAnticipos, 2),
                'iva' => bcadd($factura->getTotalIva(), $ivaAnticipos, 2),
                'total' => bcadd($factura->getTotal(), $totalAnticipos, 2),
            ],
            'anticipos' => [
                'referencias' => $referencias,
                'grupos' => array_map(static fn (array $grupo): array => [
                    'tipo' => $grupo['tipo'],
                    'base' => bcmul($grupo['base'], '-1', 2),
                    'iva' => bcmul($grupo['iva'], '-1', 2),
                ], array_values($gruposAnticipos)),
                'base' => bcmul($baseAnticipos, '-1', 2),
                'iva' => bcmul($ivaAnticipos, '-1', 2),
                'total' => bcmul($totalAnticipos, '-1', 2),
            ],
            'factura' => [
                'grupos' => array_values($gruposFactura),
                'base' => $factura->getBaseImponible(),
                'iva' => $factura->getTotalIva(),
                'total' => $factura->getTotal(),
                'abonado' => $factura->getTotalCobrado(),
                'pendiente' => $resumenActual['pendiente'],
            ],
        ];
    }

    private function agruparPorIva(Documento $documento): array
    {
        $grupos = [];
        foreach ($documento->getLineas() as $linea) {
            $tipo = number_format((float) $linea->getTipoIva(), 2, '.', '');
            $grupos[$tipo] ??= ['tipo' => $tipo, 'base' => '0.00', 'iva' => '0.00'];
            $grupos[$tipo]['base'] = bcadd($grupos[$tipo]['base'], $linea->getSubtotal(), 2);
            $grupos[$tipo]['iva'] = bcadd($grupos[$tipo]['iva'], $linea->getTotalIva(), 2);
        }
        ksort($grupos, SORT_NUMERIC);

        return $grupos;
    }

    private function sumarGrupos(array $izquierda, array $derecha): array
    {
        foreach ($derecha as $tipo => $grupo) {
            $izquierda[$tipo] ??= ['tipo' => $grupo['tipo'], 'base' => '0.00', 'iva' => '0.00'];
            $izquierda[$tipo]['base'] = bcadd($izquierda[$tipo]['base'], $grupo['base'], 2);
            $izquierda[$tipo]['iva'] = bcadd($izquierda[$tipo]['iva'], $grupo['iva'], 2);
        }
        ksort($izquierda, SORT_NUMERIC);

        return $izquierda;
    }
}
