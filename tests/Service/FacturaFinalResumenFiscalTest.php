<?php

namespace App\Tests\Service;

use App\Entity\Documento;
use App\Entity\DocumentoLinea;
use App\Entity\Proyecto;
use App\Entity\ProyectoCobro;
use App\Service\Pdf\FacturaFinalResumenFiscal;
use PHPUnit\Framework\TestCase;

final class FacturaFinalResumenFiscalTest extends TestCase
{
    public function testUsaLosImportesEmitidosDeVariosAnticiposYAgrupaPorIva(): void
    {
        $anticipo10 = $this->documento('F2026', 1, '100.00', '10.00', '110.00', [
            $this->linea('10.00', '100.00', '10.00'),
        ]);
        $anticipo21 = $this->documento('F2026', 2, '200.00', '42.00', '242.00', [
            $this->linea('21.00', '200.00', '42.00'),
        ]);
        $final = $this->documento('F2026', 3, '1200.00', '208.00', '1408.00', [
            $this->linea('10.00', '500.00', '50.00', 'factura_final'),
            $this->linea('21.00', '1000.00', '210.00', 'factura_final'),
            $this->linea('10.00', '-100.00', '-10.00', 'descuento_anticipo'),
            $this->linea('21.00', '-200.00', '-42.00', 'descuento_anticipo'),
        ]);

        $proyecto = new Proyecto();
        $proyecto->addDocumento($final);
        $proyecto->addCobro((new ProyectoCobro())->setFacturaAnticipo($anticipo10));
        $proyecto->addCobro((new ProyectoCobro())->setFacturaAnticipo($anticipo21));

        $resumen = (new FacturaFinalResumenFiscal())->construir($final);

        self::assertSame(['F2026-0001', 'F2026-0002'], $resumen['anticipos']['referencias']);
        self::assertSame('-300.00', $resumen['anticipos']['base']);
        self::assertSame('-52.00', $resumen['anticipos']['iva']);
        self::assertSame('-352.00', $resumen['anticipos']['total']);
        self::assertSame([
            ['tipo' => '10.00', 'base' => '500.00', 'iva' => '50.00'],
            ['tipo' => '21.00', 'base' => '1000.00', 'iva' => '210.00'],
        ], $resumen['reforma']['grupos']);
        self::assertSame('1500.00', $resumen['reforma']['base']);
        self::assertSame('260.00', $resumen['reforma']['iva']);
        self::assertSame('1760.00', $resumen['reforma']['total']);
        self::assertSame([
            ['tipo' => '10.00', 'base' => '400.00', 'iva' => '40.00'],
            ['tipo' => '21.00', 'base' => '800.00', 'iva' => '168.00'],
        ], $resumen['factura']['grupos']);
    }

    public function testNoSeAplicaAFacturasOrdinariasNiDeAnticipo(): void
    {
        $servicio = new FacturaFinalResumenFiscal();
        $ordinaria = (new Documento())->setTipoDocumento('factura');
        $anticipo = (new Documento())->setTipoDocumento('factura');
        (new ProyectoCobro())->setFacturaAnticipo($anticipo);

        self::assertNull($servicio->construir($ordinaria));
        self::assertNull($servicio->construir($anticipo));
    }

    private function documento(string $serie, int $numero, string $base, string $iva, string $total, array $lineas): Documento
    {
        $documento = (new Documento())->setTipoDocumento('factura')->setSerie($serie)->setNumero($numero)
            ->setBaseImponible($base)->setTotalIva($iva)->setTotal($total);
        foreach ($lineas as $linea) {
            $documento->addLinea($linea);
        }

        return $documento;
    }

    private function linea(string $tipo, string $base, string $iva, string $origen = 'anticipo'): DocumentoLinea
    {
        return (new DocumentoLinea())->setTipoIva($tipo)->setSubtotal($base)->setTotalIva($iva)
            ->setOrigenLinea($origen);
    }
}
