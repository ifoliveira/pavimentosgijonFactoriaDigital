<?php

namespace App\Tests\Service;

use App\Entity\Forecast;
use App\Service\Dashboard\DashboardProyectoService;
use App\Service\FlujoCajaAnualService;
use App\Service\ForecastService;
use PHPUnit\Framework\TestCase;

final class FlujoCajaAnualTest extends TestCase
{
    public function testCalculaElFlujoSoloConForecastsYCobrosDeProyectos(): void
    {
        $forecasts = $this->createMock(ForecastService::class);
        $forecasts->method('getForecastPendiente')->willReturn(['list' => [
            $this->forecast(-3630, '2027-02-10'),
            $this->forecast(-100, '2026-12-31'),
            $this->forecast(2000, '2027-02-01'),
            $this->forecast(-9999, '2028-01-01'),
        ]]);

        $dashboard = $this->createMock(DashboardProyectoService::class);
        $dashboard->method('getCobrosPendientesProyectos')->willReturn([
            ['fecha' => new \DateTimeImmutable('2027-03-01'), 'importe' => 1000],
        ]);

        $resumen = (new FlujoCajaAnualService($forecasts, $dashboard))
            ->calcular(20000, new \DateTimeImmutable('2027-01-15'));

        $diarios = array_column($resumen['gastosAcumulados'], 'y', 'x');

        self::assertCount(351, $diarios);
        self::assertEquals(100, $diarios['2027-01-15']);
        self::assertEquals(100, $diarios['2027-02-01']);
        self::assertEquals(3730, $diarios['2027-02-10']);
        self::assertEquals(3730, $diarios['2027-12-31']);
        self::assertEquals(3730, $resumen['pagosForecast']);
        self::assertEquals(2000, $resumen['cobrosForecast']);
        self::assertEquals(3730, $resumen['salidasPendientesEstimadas']);
        self::assertEquals(19270, $resumen['saldoProyectadoFinAnio']);
        self::assertArrayNotHasKey('bolsa', $resumen);
    }

    public function testSeleccionarElAnioSiguienteMuestraSoloSusForecasts(): void
    {
        $forecasts = $this->createMock(ForecastService::class);
        $forecasts->method('getForecastPendiente')->willReturn(['list' => [
            $this->forecast(-300, '2026-12-20'),
            $this->forecast(-500, '2027-02-10'),
            $this->forecast(800, '2027-03-15'),
            $this->forecast(-900, '2028-01-05'),
        ]]);

        $dashboard = $this->createMock(DashboardProyectoService::class);
        $dashboard->expects(self::once())->method('getCobrosPendientesProyectos')
            ->with(2027)->willReturn([]);

        $resumen = (new FlujoCajaAnualService($forecasts, $dashboard))
            ->calcular(2000, new \DateTimeImmutable('2026-11-15'), 2027);

        $diarios = array_column($resumen['gastosAcumulados'], 'y', 'x');

        self::assertCount(365, $diarios);
        self::assertEquals(0, $diarios['2027-01-01']);
        self::assertEquals(500, $diarios['2027-02-10']);
        self::assertEquals(500, $diarios['2027-12-31']);
        self::assertSame(2027, $resumen['anio']);
        self::assertEquals(500, $resumen['pagosForecast']);
        self::assertEquals(800, $resumen['cobrosForecast']);
        self::assertEquals(1700, $resumen['saldoInicialAnio']);
        self::assertEquals(2000, $resumen['saldoProyectadoFinAnio']);
    }

    private function forecast(float $importe, string $fecha): Forecast
    {
        return (new Forecast())
            ->setImporteFr($importe)
            ->setFechaFr(new \DateTime($fecha));
    }
}
