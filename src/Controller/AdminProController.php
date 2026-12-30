<?php
namespace App\Controller;

use App\Repository\BancoRepository;
use App\Repository\DetallecestaRepository;
use App\Repository\PresupuestosRepository;
use App\Repository\CestasRepository;
use App\Repository\DocumentoCobroRepository;
use App\Repository\ProyectoCobroRepository;
use App\Repository\EfectivoRepository;
use App\Repository\DocumentoRepository;
use App\Service\ForecastService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\Detallecesta;
use App\Entity\Proyecto;
use App\Service\CestasService;
use App\Repository\ProyectoRepository;
use App\Service\Dashboard\DashboardProyectoService;
use App\Service\FlujoCajaAnualService;

#[Route('/admin')]
class AdminProController extends AbstractController
{
    public function __construct(
        private ForecastService $forecastService,
        private CestasService $cestasService,
    ) {}

    /**
     * Método utilitario para obtener el año, por parámetro o valor actual
     */
    private function getAnio(Request $request): int
    {
        return $request->query->getInt('anio', (int) date('Y'));
    }




    #[Route('/', name: 'admin_pro')]
    public function index(): Response
    {
        return $this->render('admin_pro/dashboard_accesos.html.twig');
    }

    #[Route('/dashboard/presupuestos', name: 'admin_dashboard_presupuestos', methods: ['GET'])]
    public function dashboardPresupuestos(Request $request, DocumentoRepository $documentoRepository): Response
    {
        $busqueda = trim($request->query->getString('q'));

        return $this->render('admin_pro/dashboard_presupuestos.html.twig', [
            'resumen' => $documentoRepository->getResumenPresupuestosComerciales(),
            'presupuestos' => $documentoRepository->findPresupuestosComerciales($busqueda),
            'busqueda' => $busqueda,
        ]);
    }

    #[Route('/dashboard/tickets', name: 'admin_dashboard_tickets', methods: ['GET'])]
    public function dashboardTickets(DocumentoRepository $documentoRepository): Response
    {
        $ahora = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Madrid'));
        $inicioDia = $ahora->setTime(0, 0);
        $inicioMes = $inicioDia->modify('first day of this month');
        $inicioAnio = $inicioDia->setDate((int) $ahora->format('Y'), 1, 1);

        return $this->render('admin_pro/dashboard_tickets.html.twig', [
            'resumenHoy' => $documentoRepository->getResumenTicketsPorPeriodo($inicioDia, $inicioDia->modify('+1 day')),
            'resumenMes' => $documentoRepository->getResumenTicketsPorPeriodo($inicioMes, $inicioMes->modify('+1 month')),
            'resumenAnio' => $documentoRepository->getResumenTicketsPorPeriodo($inicioAnio, $inicioAnio->modify('+1 year')),
            'ticketsRecientes' => $documentoRepository->findTicketsRecientes(10),
            'fechaActual' => $ahora,
        ]);
    }

    #[Route('/proyectos-pendientes', name: 'admin_proyectos_pendientes', methods: ['GET'])]
    public function proyectosPendientes(
        DashboardProyectoService $dashboardProyectoService
    ): Response {
        return $this->render('admin_pro/dashboard.html.twig', [
            'proyectosDashboard' => $dashboardProyectoService->getProyectosOperativos(),
        ]);
    }

    #[Route('/proyectos-pendientes/{id<\d+>}', name: 'admin_proyecto_pendiente_show', methods: ['GET'])]
    public function proyectoPendiente(
        Proyecto $proyecto,
        DocumentoRepository $documentoRepository
    ): Response {
        $presupuesto = $documentoRepository->findPresupuestoInicialDeProyecto($proyecto);
        $facturaFinal = $documentoRepository->findFacturaCompletaDeProyecto($proyecto);
        $cliente = $proyecto->getCliente();

        return $this->render('admin_pro/proyecto_pendiente_show.html.twig', [
            'proyecto' => $proyecto,
            'presupuesto' => $presupuesto,
            'facturaFinal' => $facturaFinal,
            'puedeFinalizarObra' => $presupuesto !== null
                && in_array($presupuesto->getEstadoComercial(), ['aceptado', 'convertido'], true),
            'puedeEmitirFacturaFinal' => $facturaFinal === null
                && count($documentoRepository->findPresupuestosAceptadosDeProyecto($proyecto)) > 0,
            'clienteNombre' => $cliente?->getNombreCl() ?? 'Sin cliente',
            'clienteTelefono' => $cliente?->getTelefono1Cl(),
            'direccion' => $cliente?->getDireccionCl() ?? '',
            'total' => (float) $proyecto->getTotalOperacion(),
            'cobrado' => (float) $proyecto->getTotalCobrado(),
            'pendiente' => (float) $proyecto->getPendienteCobro(),
        ]);
    }

    #[Route('/obras-finalizadas', name: 'admin_obras_finalizadas', methods: ['GET'])]
    public function obrasFinalizadas(
        Request $request,
        ProyectoRepository $proyectoRepository
    ): Response
    {
        $busqueda = trim($request->query->getString('q'));
        $pagina = max(1, $request->query->getInt('pagina', 1));
        $porPagina = 12;
        $obras = [];

        foreach ($proyectoRepository->findTodosProyectosDashboard() as $proyecto) {
            if (!$proyecto->isObraFinalizada()) {
                continue;
            }

            $facturas = [];
            foreach ($proyecto->getDocumentos() as $documento) {
                if ($documento->getTipoDocumento() === 'factura') {
                    $facturas[] = $documento;
                }
            }

            $cliente = $proyecto->getCliente();
            $obras[] = [
                'proyecto' => $proyecto,
                'facturas' => $facturas,
                'clienteNombre' => $cliente
                    ? trim($cliente->getNombreCl().' '.$cliente->getApellidosCl())
                    : 'Sin cliente',
                'direccion' => $cliente?->getDireccionCl() ?? '',
                'total' => (float) $proyecto->getTotalOperacion(),
                'cobrado' => (float) $proyecto->getTotalCobrado(),
            ];
        }

        usort($obras, static fn (array $a, array $b): int =>
            ($b['proyecto']->getFechaFinReal()?->getTimestamp() ?? 0)
            <=> ($a['proyecto']->getFechaFinReal()?->getTimestamp() ?? 0)
        );

        if ($busqueda !== '') {
            $termino = mb_strtolower($busqueda);
            $obras = array_values(array_filter($obras, static function (array $item) use ($termino): bool {
                $proyecto = $item['proyecto'];
                $campos = [
                    (string) $proyecto->getId(),
                    (string) $proyecto->getNombre(),
                    (string) $item['clienteNombre'],
                    (string) $item['direccion'],
                ];

                foreach ($item['facturas'] as $factura) {
                    $campos[] = (string) $factura->getId();
                    $campos[] = (string) $factura->getNumeroFormateado();
                }

                return str_contains(mb_strtolower(implode(' ', $campos)), $termino);
            }));
        }

        $totalObras = count($obras);
        $totalPaginas = max(1, (int) ceil($totalObras / $porPagina));
        $pagina = min($pagina, $totalPaginas);
        $obras = array_slice($obras, ($pagina - 1) * $porPagina, $porPagina);

        return $this->render('admin_pro/obras_finalizadas.html.twig', [
            'obras' => $obras,
            'busqueda' => $busqueda,
            'pagina' => $pagina,
            'totalPaginas' => $totalPaginas,
            'totalObras' => $totalObras,
        ]);
    }

    #[Route('/flujocaja', name: 'flujocaja')]
    public function flujocaja(
        Request $request,
        BancoRepository $bancoRepository,
        EfectivoRepository $efectivoRepository,
        FlujoCajaAnualService $flujoCajaAnualService
    ): Response {
        $anioActual = (int) date('Y');
        $anio = max($anioActual, $this->getAnio($request));
        $inicioAnio = new \DateTimeImmutable(sprintf('%d-01-01', $anio));
        $finAnio = new \DateTimeImmutable(sprintf('%d-12-31', $anio));
        $esAnioActual = $anio === $anioActual;
        $bancototal = $bancoRepository->totalBanco();
        $efectivoTotal = (float) ($efectivoRepository->totalefectivo()['efectivototal'] ?? 0);
        $forecast = $this->forecastService->getForecastPendiente(
            (float) ($bancototal['sum(importe_bn)'] ?? 0),
            $esAnioActual ? null : $inicioAnio,
            $finAnio,
            $esAnioActual ? new \DateTimeImmutable('today') : $inicioAnio,
        );
        $saldoActual = (float) ($bancototal['sum(importe_bn)'] ?? 0) + $efectivoTotal;
        $aniosDisponibles = range($anioActual, $anioActual + 5);
        if (!in_array($anio, $aniosDisponibles, true)) {
            $aniosDisponibles[] = $anio;
            sort($aniosDisponibles);
        }

        $response = $this->render('admin_pro/indexpro.html.twig', [
            'controller_name'   => 'AdminProController',
            'bancototal'        => $bancototal,
            'gastos'            => ['efectivototal' => $efectivoTotal],
            'cookies'           => $request->cookies->get('Mensaje', ''),
            'forecast'          => $forecast['list'],
            'forecastChartData' => $forecast['chartData'],
            'anio' => $anio,
            'aniosDisponibles' => $aniosDisponibles,
            'resumenAnual' => $flujoCajaAnualService->calcular(
                $saldoActual,
                new \DateTimeImmutable('today'),
                $anio,
            ),
        ]);

        return $response;
    }

    #[Route('/resumenventas', name: 'resumenventas')]
    public function resumenventas(
        Request $request,
        DocumentoCobroRepository $documentoCobroRepository,
        ProyectoCobroRepository $proyectoCobroRepository
    ): Response {
        $anio     = $this->getAnio($request);
        $desde = new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $anio));
        $hasta = $desde->modify('+1 year');

        $tpvPorMes = $this->indexarImportesPorMes($documentoCobroRepository->getCobrosTpvPorMes($desde, $hasta));
        $proyectosPorMes = $this->indexarImportesPorMes($proyectoCobroRepository->getCobrosPorMes($desde, $hasta));

        return $this->render('admin_pro/index.html.twig', [
            'anio'              => $anio,
            'tpvPorMes'         => $tpvPorMes,
            'proyectosPorMes'   => $proyectosPorMes,
            'datosTpvGrafico'   => array_values($tpvPorMes),
            'datosProyectosGrafico' => array_values($proyectosPorMes),
            'mesesGrafico'      => ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'],
            'totalTpv'          => array_sum($tpvPorMes),
            'totalProyectos'    => array_sum($proyectosPorMes),
        ]);
    }

    private function indexarImportesPorMes(array $filas): array
    {
        $resultado = array_fill(1, 12, 0.0);
        foreach ($filas as $fila) {
            $resultado[(int) $fila['mes']] = (float) $fila['importe'];
        }

        return $resultado;
    }

    #[Route('/contabilidad', name: 'admin_contabilidad')]
    public function contabilidad(
        Request $request,
        DocumentoCobroRepository $documentoCobroRepository,
        ProyectoCobroRepository $proyectoCobroRepository,
        ProyectoRepository $proyectoRepository,
        DocumentoRepository $documentoRepository,
        BancoRepository $bancoRepository,
        EfectivoRepository $efectivoRepository,
        DashboardProyectoService $dashboardProyectoService
    ): Response {
        $anio     = $this->getAnio($request);
        $fechaDesde = new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $anio));
        $fechaHasta = new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $anio + 1));
        $ventasTpv = $documentoRepository->getResumenTicketsPorPeriodo($fechaDesde, $fechaHasta);
        $facturacionProyectos = $documentoRepository->getResumenFacturacionProyectosPorPeriodo($fechaDesde, $fechaHasta);
        $costesProyectos = $dashboardProyectoService->getResumenCostesProyectos(
            $proyectoRepository->findConFacturacionPorPeriodo($fechaDesde, $fechaHasta)
        );
        $margenProyectos = (float) $facturacionProyectos['totalBase'] - $costesProyectos['costeTotalEstimado'];

        return $this->render('admin_pro/contabilidad.html.twig', [
            'anio'                => $anio,
            'controller_name'     => 'AdminProController',
            'bancototal'          => $bancoRepository->totalBanco(),
            'efectivototal'       => $efectivoRepository->totalefectivo(),
            'ventasTpv'           => $ventasTpv,
            'facturacionProyectos' => $facturacionProyectos,
            'costesProyectos'     => $costesProyectos,
            'margenProyectos'     => $margenProyectos,
            'resumenIvaTrimestres' => $documentoRepository->getResumenIvaTrimestral($fechaDesde, $fechaHasta),
            'pendiente'           => bcadd($documentoRepository->getTotalPendienteCobro(), $proyectoRepository->getTotalPendienteCobro(), 2),
            'cobradoEjercicio'    => bcadd($documentoCobroRepository->getTotalCobrado($fechaDesde, $fechaHasta), $proyectoCobroRepository->getTotalCobrado($fechaDesde, $fechaHasta), 2),
            'cobradoAcumulado'    => bcadd($documentoCobroRepository->getTotalCobrado(), $proyectoCobroRepository->getTotalCobrado(), 2),
            'movimientosEconomicos' => $this->agruparMovimientosEconomicos(
                $bancoRepository->totalesPorCategoria($anio),
                $efectivoRepository->totalesPorCategoria($anio)
            ),
        ]);
    }

    /** @param array<int, array{categoria: string, importe: float|string}> ...$grupos */
    private function agruparMovimientosEconomicos(array ...$grupos): array
    {
        $categorias = [
            'ventas' => ['label' => 'Ventas', 'tipo' => 'entrada', 'importe' => 0.0],
            'subvenciones' => ['label' => 'Subvenciones', 'tipo' => 'entrada', 'importe' => 0.0],
            'inicial' => ['label' => 'Inicial', 'tipo' => 'entrada', 'importe' => 0.0],
            'proveedores' => ['label' => 'Proveedores', 'tipo' => 'salida', 'importe' => 0.0],
            'comisiones' => ['label' => 'Comisiones', 'tipo' => 'salida', 'importe' => 0.0],
            'sueldos' => ['label' => 'Sueldos', 'tipo' => 'salida', 'importe' => 0.0],
            'hacienda' => ['label' => 'Hacienda', 'tipo' => 'salida', 'importe' => 0.0],
            'furgoneta' => ['label' => 'Furgoneta', 'tipo' => 'salida', 'importe' => 0.0],
            'gastos_fijos' => ['label' => 'Gastos fijos', 'tipo' => 'salida', 'importe' => 0.0],
            'otros' => ['label' => 'Otros', 'tipo' => 'salida', 'importe' => 0.0],
            'transferencias' => ['label' => 'Transferencias', 'tipo' => 'interno', 'importe' => 0.0],
            'sin_categoria' => ['label' => 'Sin categoría', 'tipo' => 'sin_categoria', 'importe' => 0.0],
        ];

        foreach ($grupos as $grupo) {
            foreach ($grupo as $movimiento) {
                $texto = mb_strtolower(trim((string) ($movimiento['categoria'] ?? '')));
                $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
                $clave = match (true) {
                    $texto === '' || str_contains($texto, 'sin categoria') => 'sin_categoria',
                    str_contains($texto, 'venta') => 'ventas',
                    str_contains($texto, 'subv') => 'subvenciones',
                    str_contains($texto, 'inicial') => 'inicial',
                    str_contains($texto, 'prove') => 'proveedores',
                    str_contains($texto, 'comision') => 'comisiones',
                    str_contains($texto, 'sueldo') || str_contains($texto, 'nomina') => 'sueldos',
                    str_contains($texto, 'hacienda') || str_contains($texto, 'impuesto') || str_contains($texto, 'iva') => 'hacienda',
                    str_contains($texto, 'furgoneta') || str_contains($texto, 'vehiculo') => 'furgoneta',
                    str_contains($texto, 'gasto fijo') || str_contains($texto, 'gastos fijos') => 'gastos_fijos',
                    str_contains($texto, 'transfer') => 'transferencias',
                    default => 'otros',
                };
                $categorias[$clave]['importe'] += (float) ($movimiento['importe'] ?? 0);
            }
        }

        return array_values($categorias);
    }

    #[Route('/importe/ajax', name: 'detalle_precio', methods: ['POST'])]
    public function importeajax(Request $request, EntityManagerInterface $entityManager): JsonResponse
    {
        $id      = $request->request->get('id');
        $importe = $request->request->get('importe');

        // Validación básica
        if (!is_numeric($importe)) {
            return $this->json(['error' => 'Importe no válido'], 400);
        }
        
        $detalle = $entityManager->getRepository(Detallecesta::class)->find($id);
        if (!$detalle) {
            return $this->json(['error' => 'Registro no encontrado'], 404);
        }
        $detalle->setPrecioDc($importe);
        $entityManager->flush();

        return $this->json(['id' => $id, 'importe' => $importe]);
    }
}
