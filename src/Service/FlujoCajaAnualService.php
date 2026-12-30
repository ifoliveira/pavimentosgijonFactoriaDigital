<?php

namespace App\Service;

use App\Service\Dashboard\DashboardProyectoService;

/** Flujo de caja basado en vencimientos registrados y cobros previstos. */
final class FlujoCajaAnualService
{
    public function __construct(
        private readonly ForecastService $forecastService,
        private readonly DashboardProyectoService $dashboardProyectoService,
    ) {
    }

    /** @return array<string, mixed> */
    public function calcular(
        float $saldoActual,
        ?\DateTimeImmutable $hoy = null,
        ?int $anio = null,
    ): array
    {
        $hoy = ($hoy ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $anio ??= (int) $hoy->format('Y');
        $inicioAnio = new \DateTimeImmutable(sprintf('%d-01-01', $anio));
        $finAnio = new \DateTimeImmutable(sprintf('%d-12-31', $anio));
        $esAnioDelCorte = $anio === (int) $hoy->format('Y');
        $fechaCorte = $esAnioDelCorte ? $hoy : $inicioAnio;
        $mesActual = $esAnioDelCorte ? (int) $hoy->format('n') : 1;
        $meses = $this->crearMeses($fechaCorte, $saldoActual);
        $saldoInicialAnio = $saldoActual;
        $forecast = $this->forecastService->getForecastPendiente(
            $saldoActual,
            null,
            $finAnio,
            $hoy,
        )['list'];

        $gastosPorDia = [];
        $cobros = 0.0;
        $pagos = 0.0;
        foreach ($forecast as $movimiento) {
            $fecha = \DateTimeImmutable::createFromInterface($movimiento->getFechaFr());
            if ($fecha > $finAnio) {
                continue;
            }

            $importe = (float) $movimiento->getImporteFr();
            if (!$esAnioDelCorte && $fecha < $inicioAnio) {
                $saldoInicialAnio += $importe;
                continue;
            }

            $fecha = max($hoy, $fecha);
            $mes = max($mesActual, (int) $fecha->format('n'));
            if ($importe >= 0) {
                $cobros += $importe;
                $meses[$mes]['cobrosForecast'] += $importe;
            } else {
                $dia = $fecha->format('Y-m-d');
                $gastosPorDia[$dia] = ($gastosPorDia[$dia] ?? 0) + (int) round(abs($importe) * 100);
                $pagos += abs($importe);
                $meses[$mes]['pagosForecast'] += abs($importe);
            }
        }

        $cobrosProyectoEstimados = 0.0;
        foreach ($this->dashboardProyectoService->getCobrosPendientesProyectos($anio) as $cobro) {
            if (!$esAnioDelCorte && $cobro['fecha'] < $inicioAnio) {
                $saldoInicialAnio += $cobro['importe'];
                continue;
            }
            $mes = max($mesActual, (int) $cobro['fecha']->format('n'));
            $cobrosProyectoEstimados += $cobro['importe'];
            $meses[$mes]['cobrosProyectoEstimados'] += $cobro['importe'];
        }

        $saldo = $saldoInicialAnio;
        foreach ($meses as &$mes) {
            $saldo += $mes['cobrosForecast'] + $mes['cobrosProyectoEstimados'] - $mes['pagosForecast'];
            $mes['saldoProyectado'] = round($saldo, 2);
        }
        unset($mes);

        $gastosAcumulados = [];
        $acumuladoCentimos = 0;
        for ($dia = $fechaCorte; $dia <= $finAnio; $dia = $dia->modify('+1 day')) {
            $fecha = $dia->format('Y-m-d');
            $acumuladoCentimos += $gastosPorDia[$fecha] ?? 0;
            $gastosAcumulados[] = ['x' => $fecha, 'y' => $acumuladoCentimos / 100];
        }

        return [
            'gastosAcumulados' => $gastosAcumulados,
            'anio' => $anio,
            'fechaCorte' => $fechaCorte,
            'fechaFin' => $finAnio,
            'saldoActual' => round($saldoActual, 2),
            'saldoInicialAnio' => round($saldoInicialAnio, 2),
            'variacionAntesAnio' => round($saldoInicialAnio - $saldoActual, 2),
            'cobrosForecast' => round($cobros, 2),
            'cobrosProyectoEstimados' => round($cobrosProyectoEstimados, 2),
            'pagosForecast' => round($pagos, 2),
            'salidasPendientesEstimadas' => round($pagos, 2),
            'saldoForecastReal' => round($saldoInicialAnio + $cobros - $pagos, 2),
            'saldoProyectadoFinAnio' => round($saldo, 2),
            'meses' => $meses,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function crearMeses(\DateTimeImmutable $hoy, float $saldoActual): array
    {
        $nombres = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
        $meses = [];
        foreach ($nombres as $indice => $nombre) {
            $meses[$indice + 1] = [
                'nombre' => $nombre,
                'cobrosForecast' => 0.0,
                'cobrosProyectoEstimados' => 0.0,
                'pagosForecast' => 0.0,
                'saldoProyectado' => $saldoActual,
                'pasado' => $indice + 1 < (int) $hoy->format('n'),
            ];
        }
        return $meses;
    }
}
