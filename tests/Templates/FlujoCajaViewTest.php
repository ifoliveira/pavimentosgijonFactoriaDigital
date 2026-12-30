<?php

namespace App\Tests\Templates;

use App\Service\Dashboard\DashboardProyectoService;
use App\Service\FlujoCajaAnualService;
use App\Service\ForecastService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;

final class FlujoCajaViewTest extends KernelTestCase
{
    public function testLaVistaNoMuestraLaBolsaDeGastos(): void
    {
        self::bootKernel();

        $forecast = $this->createMock(ForecastService::class);
        $forecast->method('getForecastPendiente')->willReturn(['list' => []]);
        $dashboard = $this->createMock(DashboardProyectoService::class);
        $dashboard->method('getCobrosPendientesProyectos')->willReturn([]);

        $resumen = (new FlujoCajaAnualService($forecast, $dashboard))
            ->calcular(1000, new \DateTimeImmutable('2027-01-15'));

        $twig = self::getContainer()->get(Environment::class);
        $twig->setLoader(new ChainLoader([
            new ArrayLoader(['base.html.twig' => '{% block body %}{% endblock %}']),
            $twig->getLoader(),
        ]));

        $html = $twig->render('admin_pro/indexpro.html.twig', [
            'resumenAnual' => $resumen,
            'bancototal' => ['sum(importe_bn)' => 1000, 'max(fecha_bn)' => '2027-01-15'],
            'gastos' => ['efectivototal' => 0],
            'forecast' => [],
            'forecastChartData' => [],
            'anio' => 2027,
            'aniosDisponibles' => [2027],
        ]);

        self::assertStringContainsString('Previsión de tesorería del ejercicio 2027', $html);
        self::assertStringContainsString('Solo vencimientos registrados', $html);
        self::assertStringNotContainsString('Configurar bolsa de gastos', $html);
        self::assertStringNotContainsString('bolsa', strtolower($html));
    }
}
