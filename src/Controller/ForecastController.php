<?php

namespace App\Controller;

use App\Entity\Banco;
use App\Entity\FacturaProveedor;
use App\Entity\FacturaProveedorLineaAsignacion;
use App\Entity\Forecast;
use App\Entity\Productos;
use App\Entity\ProyectoCobro;
use App\Entity\ProyectoGasto;

use App\Form\ForecastType;

use App\Repository\BancoRepository;
use App\Repository\DetallecestaRepository;
use App\Repository\ForecastRepository;
use App\Repository\ProyectoCobroRepository;
use App\Repository\DocumentoCobroRepository;
use App\Repository\ProyectoRepository;
use App\Repository\TipoproductoRepository;
use App\Repository\TiposmovimientoRepository;

use App\Service\FacturaPdfToJsonService;
use App\Service\FacturaProveedor\FacturaProveedorService;
use App\Service\Forecast\ForecastConciliacionService;
use App\Service\Proyecto\ProyectoCobroService;

use Doctrine\ORM\EntityManagerInterface;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Annotation\Route;

#[Route('/admin/forecast')]
class ForecastController extends AbstractController
{

    protected $em;

    public function __construct( EntityManagerInterface $em )
    {
        $this->em = $em;
    }

    #[Route('/', name: 'forecast_index', methods: ['GET'])]
    public function index(
        ForecastRepository $forecastRepository,
        BancoRepository $bancoRepository,
        DocumentoCobroRepository $documentoCobroRepository,
        ProyectoCobroRepository $proyectoCobroRepository
    ): Response {

        return $this->render('forecast/conciliar.html.twig', [

            'bancos' => $bancoRepository->findBy(
                [
                    'categoria_Bn' => ['4', '2', '11', '3'],
                    'conciliado' => '0',
                ],
                [
                    'fecha_Bn' => 'DESC',
                ]
            ),

            'totalForecastPendientes' =>
                $forecastRepository->count([
                    'estadoFr' => 'P'
                ]),
            'totalCobrosPendientes' =>
                $documentoCobroRepository->countPendientesConciliacion()
                + $proyectoCobroRepository->countPendientesConciliacion(),
        ]);
    }

    #[Route('/cobros-pendientes', name: 'forecast_cobros_pendientes', methods: ['GET'])]
    public function cobrosPendientes(
        DocumentoCobroRepository $documentoCobroRepository,
        ProyectoCobroRepository $proyectoCobroRepository
    ): Response {
        $hoy = new \DateTimeImmutable('today');
        $filas = [];

        foreach ($documentoCobroRepository->findPendientesConciliacion() as $cobro) {
            $documento = $cobro->getDocumento();
            $filas[] = $this->normalizarCobroPendiente(
                'documento',
                $cobro->getId(),
                $cobro->getFecha(),
                $cobro->getMetodo(),
                (float) $cobro->getImporteBruto(),
                (float) $cobro->getImporteNeto(),
                (float) $cobro->getImporteRecargo(),
                $cobro->getReferencia(),
                $documento?->getCliente()?->getNombreCl(),
                $documento ? 'Documento '.$documento->getNumeroFormateado() : 'Documento',
                $hoy
            );
        }

        foreach ($proyectoCobroRepository->findPendientesConciliacion() as $cobro) {
            $proyecto = $cobro->getProyecto();
            $filas[] = $this->normalizarCobroPendiente(
                'proyecto',
                $cobro->getId(),
                $cobro->getFecha(),
                $cobro->getMetodo(),
                (float) $cobro->getImporteBruto(),
                (float) $cobro->getImporteNeto(),
                (float) $cobro->getImporteRecargo(),
                $cobro->getReferencia(),
                $proyecto?->getCliente()?->getNombreCl(),
                $proyecto?->getNombre() ?: 'Proyecto',
                $hoy
            );
        }

        usort($filas, static fn (array $a, array $b): int => $b['dias'] <=> $a['dias']);

        $resumen = [
            'numero' => count($filas), 'bruto' => 0.0, 'neto' => 0.0,
            'comisiones' => 0.0, 'incidencias' => 0,
            'tramos' => ['0-3' => 0, '4-7' => 0, '8-30' => 0, '+30' => 0],
        ];
        foreach ($filas as $fila) {
            $resumen['bruto'] += $fila['bruto'];
            $resumen['neto'] += $fila['neto'];
            $resumen['comisiones'] += $fila['comision'];
            $resumen['tramos'][$fila['tramo']]++;
            if ($fila['dias'] > 30) $resumen['incidencias']++;
        }

        return $this->render('forecast/cobros_pendientes.html.twig', [
            'cobros' => $filas,
            'resumen' => $resumen,
            'actualizadoEn' => new \DateTimeImmutable(),
        ]);
    }

    #[Route(
        '/conciliacion/candidatos/{id}',
        name: 'forecast_conciliacion_candidatos',
        methods: ['GET']
    )]
    public function candidatos(
        Banco $banco,
        ForecastRepository $forecastRepository
    ): JsonResponse {

        $candidatos = $forecastRepository->findCandidatosParaBanco(
            $banco,
            10
        );

        return $this->json([
            'success' => true,
            'banco' => [
                'id' => $banco->getId(),
                'fecha' => $banco->getFechaBn()?->format('Y-m-d'),
                'concepto' => $banco->getConceptoBn(),
                'importe' => (float) $banco->getImporteBn(),
            ],
            'candidatos' => $candidatos,
        ]);
    }    



    #[Route(
        '/{id}/conciliar',
        name: 'forecast_conciliar',
        methods: ['POST']
    )]
    public function conciliar(
        Forecast $forecast,
        Request $request,
        BancoRepository $bancoRepository,
        ForecastConciliacionService $conciliacionService
    ): JsonResponse {

        $bancoId = $request->request->getInt('banco');

        if (!$bancoId) {
            return $this->json([
                'success' => false,
                'message' => 'No se ha indicado el movimiento bancario.',
            ], 400);
        }

        $banco = $bancoRepository->find($bancoId);

        if (!$banco) {
            return $this->json([
                'success' => false,
                'message' => 'No se ha encontrado el movimiento bancario.',
            ], 404);
        }

        try {

            $conciliacionService->conciliar(
                $forecast,
                $banco
            );

            return $this->json([
                'success' => true,
                'message' => 'Movimiento conciliado correctamente.',
            ]);

        } catch (\LogicException $e) {

            return $this->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }    

    #[Route('/consulta', name: 'forecast_consulta', methods: ['GET'])]
    public function consulta(Request $request, ForecastRepository $forecastRepository): Response
    {
        $soloPendientes = $request->query->getBoolean('pendientes', false);
        return $this->render('forecast/consulta.html.twig', [
            'forecasts' => $soloPendientes
                ? $forecastRepository->findBy(['estadoFr' => 'P'], ['fechaFr' => 'DESC', 'id' => 'DESC'])
                : $forecastRepository->findBy([], ['fechaFr' => 'DESC', 'id' => 'DESC']),
            'soloPendientes' => $soloPendientes,
        ]);
    }

    #[Route('/conciliar/idBanco/crear', name: 'forecast_crearBanco', methods: ['GET'])]
    public function crearIdBanco(Request $request, BancoRepository $bancoRepository): JsonResponse
    {    
        $bancoId = $request->query->get('banco');
        $banco = $bancoRepository->findOneBy(array('id' => $bancoId));
        $banco->setConciliado(true);   
        $forecast = New Forecast();
        $forecast->setEstadoFr('C');
        $forecast->setTipoFr($banco->getCategoriaBn());
        $forecast->setFijovarFr('V');
        $forecast->setOrigenFr("Banco");
        $forecast->setImporteFr($banco->getImporteBn());
        $forecast->setTimestamp(new \DateTime());
        $forecast->setBanco($banco);
        $forecast->setConceptoFr($banco->getConceptoBn());
        $forecast->setFechaFr($banco->getFechaBn());


        $this->em->persist($forecast);
        $this->em->persist($banco);
        $this->em->flush();

        $response = new JsonResponse();

        return $response;

    }    

    #[Route('/conciliar/{id}', name: 'forecast_conc', methods: ['GET'])]
    public function conciliarPagos(Request $request, Forecast $forecast, BancoRepository $bancoRepository): JsonResponse
    {    
        $bancoId = $request->query->get('banco');
        $banco = $bancoRepository->findOneBy(array('id' => $bancoId));
        $banco->setConciliado(true);   
        $forecast->setEstadoFr('C');
        $forecast->setImporteFr($banco->getImporteBn());
        if ($forecast->getTimestamp() == NULL){

            $forecast->setTimestamp(new \DateTime());

        }
        $forecast->setBanco($banco);
        $this->em->persist($forecast);
        $this->em->persist($banco);
        $this->em->flush();

        $response = new JsonResponse();

        return $response;

    }

    #[Route('/conciliacion/crear-forecast/{id}', name: 'forecast_crear_desde_banco', methods: ['POST'])]
    public function crearForecastDesdeBanco(Banco $banco, Request $request): JsonResponse
    {
        if ($banco->isConciliado()) {
            return $this->json(['success' => false, 'message' => 'El movimiento bancario ya está conciliado.'], 400);
        }
        if ($banco->getCategoriaBn() === null) {
            return $this->json(['success' => false, 'message' => 'El movimiento no tiene categoría. Asígnale una antes de crear el Forecast.'], 400);
        }
        $concepto = trim((string) $request->request->get('concepto', $banco->getConceptoBn() ?: 'Gasto bancario'));
        if ($concepto === '') {
            return $this->json(['success' => false, 'message' => 'El concepto no puede estar vacío.'], 400);
        }
        $periodicidad = strtolower(trim((string) $request->request->get('periodicidad', 'unico')));
        $intervalos = ['unico' => 0, 'mensual' => 1, 'bimestral' => 2, 'trimestral' => 3, 'semestral' => 6];
        if (!array_key_exists($periodicidad, $intervalos)) {
            return $this->json(['success' => false, 'message' => 'Periodicidad no válida.'], 400);
        }

        $fechaBase = \DateTimeImmutable::createFromInterface($banco->getFechaBn());
        $fechas = [$fechaBase];
        $intervalo = $intervalos[$periodicidad];
        if ($intervalo > 0) {
            $fecha = $fechaBase;
            while ((int) $fecha->format('Y') === (int) $fechaBase->format('Y')) {
                $fecha = $fecha->modify('+' . $intervalo . ' months');
                if ((int) $fecha->format('Y') !== (int) $fechaBase->format('Y')) break;
                $fechas[] = $fecha;
            }
        }

        foreach ($fechas as $fecha) {
            $forecast = new Forecast();
            $forecast->setEstadoFr('P');
            $forecast->setTipoFr($banco->getCategoriaBn());
            $forecast->setFijovarFr($periodicidad === 'unico' ? 'V' : 'F');
            $forecast->setOrigenFr('Banco');
            $forecast->setImporteFr((float) $banco->getImporteBn());
            $forecast->setFechaFr($fecha);
            $forecast->setConceptoFr($concepto);
            $this->em->persist($forecast);
        }
        $this->em->flush();

        return $this->json(['success' => true, 'message' => count($fechas) . ' Forecast(s) creado(s). Ya puedes conciliar el primero.']);
    }
         

    #[Route('/new', name: 'forecast_new', methods: ['GET','POST'])]
    public function new(Request $request , DetallecestaRepository $detallecestaRepository): Response
    {
        $forecast = new Forecast();
        $form = $this->createForm(ForecastType::class, $forecast);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {

            $this->em->persist($forecast);
            $this->em->flush();

            return $this->redirectToRoute('forecast_new');      
        }

        return $this->render('forecast/new.html.twig', [
            'forecast' => $forecast,
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}', name: 'forecast_show', methods: ['GET'])]
    public function show(Forecast $forecast , DetallecestaRepository $detallecestaRepository): Response

    {
        return $this->render('forecast/show.html.twig', [
            'forecast' => $forecast,
        ]);
    }

    #[Route('/{id}/edit', name: 'forecast_edit', methods: ['GET','POST'])]
    public function edit(Request $request, Forecast $forecast , DetallecestaRepository $detallecestaRepository): Response

    {
        $form = $this->createForm(ForecastType::class, $forecast);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->em->flush();

            return $this->redirectToRoute('forecast_consulta');
        }

        return $this->render('forecast/edit.html.twig', [
            'forecast' => $forecast,
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}', name: 'forecast_delete', methods: ['DELETE'])]
    public function delete(Request $request, Forecast $forecast, DetallecestaRepository $detallecestaRepository): Response

    {
        if ($this->isCsrfTokenValid('delete'.$forecast->getId(), $request->request->get('_token'))) {
            
            $this->em->remove($forecast);
            $this->em->flush();
        }

        return $this->redirectToRoute('forecast_index');
    }

    #[Route('/delete/fila', name: 'forecast_delete_ajax', methods: ['GET','POST'])]
    public function deleteforecastajax(Request $request): JsonResponse
    {
        // Funcion para borrar registro de producto de una cesta determinada
        // Obtener ID del cesta
        $datos = $request->query->get('id');
        // Obtener cesta
        $forecast = $this->em->getRepository('App\Entity\Forecast')->find($datos);

        // Borrado del detalle
        $this->em->remove($forecast);
        $this->em->flush();

        $response = new JsonResponse();

        return $response;

    }  

    #[Route('/pagar/fila', name: 'forecast_pagado_ajax', methods: ['GET','POST'])]
    public function pagadoforecastajax(Request $request): JsonResponse
    {
        // Funcion para borrar registro de producto de una cesta determinada
        // Obtener ID del cesta
        $datos = $request->query->get('id');
        // Obtener cesta
        $forecast = $this->em->getRepository('App\Entity\Forecast')->find($datos);

        // Marcado como pagado
        if (!$forecast) {
            return $this->json(['success' => false, 'message' => 'Forecast no encontrado.'], 404);
        }
        $forecast->setTimestamp(new \DateTime());
        $forecast->setEstadoFr('C');
        $this->em->flush();

        $response = new JsonResponse();

        return $response;

    }  


    #[Route(
        '/conciliacion/buscar',
        name: 'forecast_conciliacion_buscar',
        methods: ['GET']
    )]
    public function buscarForecast(
        Request $request,
        ForecastRepository $forecastRepository
    ): JsonResponse {

        $q = trim((string) $request->query->get('q', ''));

        if ($q === '') {
            return $this->json([
                'success' => true,
                'resultados' => [],
            ]);
        }

        $resultados = $forecastRepository->buscarPendientesConciliacion(
            $q,
            20
        );

        return $this->json([
            'success' => true,
            'resultados' => $resultados,
        ]);
    }

    #[Route(
        '/conciliacion/cobros/candidatos/{id}',
        name: 'forecast_conciliacion_cobros_candidatos',
        methods: ['GET']
    )]
    public function candidatosCobros(
        Banco $banco,
        ProyectoCobroRepository $proyectoCobroRepository,
        DocumentoCobroRepository $documentoCobroRepository,
        ForecastRepository $forecastRepository
    ): JsonResponse {

        if ((float) $banco->getImporteBn() <= 0) {
            return $this->json([
                'success' => false,
                'message' => 'El movimiento bancario no es un ingreso.',
                'candidatos' => [],
            ], 400);
        }

        $candidatos = $proyectoCobroRepository->findCandidatosParaBanco($banco, 10);
        foreach ($candidatos as &$candidato) $candidato['origen'] = 'proyecto';
        unset($candidato);
        $documentos = $documentoCobroRepository->findCandidatosParaBanco($banco, 10);
        $candidatos = array_merge($candidatos, $documentos);
        $documentoIds = array_fill_keys(array_column($documentos, 'id'), true);
        $forecasts = $forecastRepository->findCandidatosParaBanco($banco, 10);
        // Una previsión TPV vinculada al cobro no es otro candidato: ambos
        // representan la misma venta. Mostramos el Documento, que es la fuente real.
        $forecasts = array_values(array_filter(
            $forecasts,
            static fn (array $forecast): bool => !isset($documentoIds[$forecast['documentoCobroId'] ?? null])
        ));
        foreach ($forecasts as &$forecast) {
            $forecast['origen'] = 'forecast';
            unset($forecast['documentoCobroId']);
        }
        unset($forecast);
        $candidatos = array_merge($candidatos, $forecasts);
        usort($candidatos, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        return $this->json([
            'success' => true,

            'banco' => [
                'id' => $banco->getId(),
                'fecha' => $banco->getFechaBn()?->format('Y-m-d'),
                'concepto' => $banco->getConceptoBn(),
                'importe' => (float) $banco->getImporteBn(),
            ],

            'candidatos' => $candidatos,
        ]);
    }    

    #[Route(
        '/conciliacion/cobro/{id}',
        name: 'forecast_conciliacion_cobro',
        methods: ['POST']
    )]
    public function conciliarCobro(
        ProyectoCobro $cobro,
        Request $request,
        BancoRepository $bancoRepository,
        ProyectoCobroService $proyectoCobroService
    ): JsonResponse {

        $bancoId = $request->request->getInt('banco');

        if (!$bancoId) {
            return $this->json([
                'success' => false,
                'message' => 'No se ha indicado el movimiento bancario.',
            ], 400);
        }

        $banco = $bancoRepository->find($bancoId);

        if (!$banco) {
            return $this->json([
                'success' => false,
                'message' => 'No se ha encontrado el movimiento bancario.',
            ], 404);
        }

        try {

            $proyectoCobroService->conciliarCobro(
                $cobro,
                $banco
            );

            return $this->json([
                'success' => true,
                'message' => 'Cobro conciliado correctamente.',
            ]);

        } catch (\LogicException $e) {

            return $this->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    #[Route('/conciliacion/documento-cobro/{id}', name: 'forecast_conciliacion_documento_cobro', methods: ['POST'])]
    public function conciliarDocumentoCobro(
        \App\Entity\DocumentoCobro $cobro,
        Request $request,
        BancoRepository $bancoRepository,
        ForecastRepository $forecastRepository
    ): JsonResponse {
        $banco = $bancoRepository->find($request->request->getInt('banco'));
        if (!$banco) return $this->json(['success' => false, 'message' => 'No se ha encontrado el movimiento bancario.'], 404);
        if ($banco->isConciliado()) return $this->json(['success' => false, 'message' => 'El movimiento bancario ya está conciliado.'], 400);
        if ((float) $banco->getImporteBn() <= 0) return $this->json(['success' => false, 'message' => 'El movimiento no es un ingreso.'], 400);
        if (strtolower((string) $cobro->getMetodo()) === 'efectivo' || $cobro->getBanco()) return $this->json(['success' => false, 'message' => 'Este cobro no está disponible para conciliar.'], 400);
        $cobro->setBanco($banco);
        $forecast = $forecastRepository->findOneBy(['documentoCobro' => $cobro]);
        if ($forecast !== null && $forecast->getEstadoFr() === 'P') {
            $forecast->setEstadoFr('C');
            $forecast->setBanco($banco);
        }
        $banco->setConciliado(true);
        $this->em->flush();
        return $this->json(['success' => true, 'message' => 'Cobro de documento conciliado correctamente.']);
    }

    private function normalizarCobroPendiente(
        string $origen,
        ?int $id,
        ?\DateTimeInterface $fecha,
        ?string $metodo,
        float $bruto,
        float $neto,
        float $comision,
        ?string $referencia,
        ?string $cliente,
        string $concepto,
        \DateTimeImmutable $hoy
    ): array {
        $fechaInmutable = $fecha ? \DateTimeImmutable::createFromInterface($fecha) : $hoy;
        $dias = $fechaInmutable > $hoy ? 0 : $fechaInmutable->diff($hoy)->days;
        $tramo = $dias <= 3 ? '0-3' : ($dias <= 7 ? '4-7' : ($dias <= 30 ? '8-30' : '+30'));

        return [
            'origen' => $origen,
            'id' => $id,
            'fecha' => $fecha,
            'metodo' => mb_strtolower((string) $metodo),
            'bruto' => $bruto,
            'neto' => $neto,
            'comision' => $comision,
            'referencia' => $referencia,
            'cliente' => $cliente ?: 'Sin cliente indicado',
            'concepto' => $concepto,
            'dias' => $dias,
            'tramo' => $tramo,
            'estado' => $dias > 30 ? 'incidencia' : ($dias > 7 ? 'revisar' : 'pendiente'),
        ];
    }

    private function toFloat(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        return (float) str_replace(',', '.', (string) $value);
    }

    private function calcularEstadoFacturaProveedor(FacturaProveedor $factura): string
    {
        $total = 0;
        $revision = 0;
        $pendiente = 0;
        $ignorada = 0;

        foreach ($factura->getLineas() as $linea) {
            $total++;

            if ($linea->getEstado() === 'revision') {
                $revision++;
            } elseif ($linea->getEstado() === 'pendiente') {
                $pendiente++;
            } elseif ($linea->getEstado() === 'ignorada') {
                $ignorada++;
            }
        }

        if ($total === 0) {
            return 'revision';
        }

        if ($revision > 0) {
            return 'revision';
        }

        if ($pendiente > 0) {
            return 'pendiente';
        }

        return 'ignorada';
    }    


    private function calcularEstadoAsignacionFactura(FacturaProveedor $factura): string
    {
        $hayPendientes = false;
        $hayParciales = false;
        $hayAsignadas = false;

        foreach ($factura->getLineas() as $linea) {
            if ($linea->getEstado() === 'pendiente') {
                $hayPendientes = true;
            }

            if ($linea->getEstado() === 'parcial') {
                $hayParciales = true;
            }

            if ($linea->getEstado() === 'asignada') {
                $hayAsignadas = true;
            }
        }

        if ($hayPendientes || $hayParciales) {
            return $hayAsignadas ? 'parcial' : 'pendiente';
        }

        return 'asignada';
    }    
}
