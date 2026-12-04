<?php

namespace App\Controller;

use App\Service\Documento\DocumentoCrearService;
use App\Service\Documento\DocumentoCalculatorService;
use App\Service\Documento\DocumentoVerService;
use App\Service\Documento\DocumentoEstadoService;
use App\Service\Documento\DocumentoManoObraService;
use App\Service\Proyecto\ProyectoCalculatorService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use App\Repository\ClientesRepository;
use App\Repository\ProyectoRepository;
use App\Service\Documento\DocumentoCabeceraService;
use App\Service\Documento\DocumentoAccionesService;
use App\Repository\ProductosRepository;
use App\Service\Documento\DocumentoLineaService;
use App\Service\Documento\BudgetFlowDocumentoService;
use App\Repository\DocumentoRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Entity\Documento;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\DocumentoLinea;
use App\Service\Pdf\LocalImageDataUri;
use Dompdf\Dompdf;
use Dompdf\Options;
use App\Repository\TipoManoObraRepository;
use App\Repository\TextoManoObraRepository;
use App\Repository\StockReservaRepository;
use App\Service\BudgetFlow\BudgetFlowConfiguratorService;
use App\Service\PresupuestoFinalizadoTelegramNotifier;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/documento')]
class DocumentoController extends AbstractController
{

    #[Route('/nuevo', name: 'app_documento_nuevo', methods: ['GET'])]
    public function nuevo(DocumentoCrearService $crearService): Response
    {
        $documento = $crearService->crearDocumento('presupuesto');



        return $this->redirectToRoute('app_documento_show', [
            'id' => $documento->getId(),


        ]);
    }

    #[Route('/{id}', name: 'app_documento_show', methods: ['GET'])]
    public function show(
        int $id,
        Request $request,
        DocumentoVerService $documentoVerService,
        ClientesRepository $clientesRepository,
        ProyectoRepository $proyectoRepository,
        DocumentoAccionesService $documentoAccionesService,
        TipoManoObraRepository $tipoManoObraRepository,
        TextoManoObraRepository $textoManoObraRepository,
        ProductosRepository $productosRepository,
        DocumentoLineaService $lineaService,
        DocumentoCalculatorService $documentoCalculatorService,
        DocumentoRepository $documentoRepository
    ): Response {
        $documento = $documentoVerService->obtenerPorId($id);
        $esComplementario = $this->esPresupuestoComplementario($documento, $documentoRepository);
        $editarCabecera = $request->query->getBoolean('editarCabecera');
        $acciones = $documentoAccionesService->getAccionesDisponibles($documento);
        $seleccionadosManoObra = $this->construirSeleccionadosPorRelacion($documento);
        $textosManuales = $this->construirTextosManual($documento);
        $productos = $productosRepository->findAllParaBuscador();
        $ivaFacturaEstado = $lineaService->obtenerEstadoIvaFactura($documento);
        $estimacionMaterialesFactura = $documentoCalculatorService->analizarMaterialesFactura($documento);

        return $this->render('documento/show.html.twig', [
            'documento' => $documento,
            'acciones' => $acciones,
            'ivaFacturaEstado' => $ivaFacturaEstado,
            'estimacionMaterialesFactura' => $estimacionMaterialesFactura,
            'editarCabecera' => $editarCabecera,
            'clientes' =>  $clientesRepository->findBy([], ['nombreCl' => 'ASC']),
            'proyectos' => $editarCabecera ? $proyectoRepository->findBy([], ['nombre' => 'ASC']) : [],
            'tiposManoObra' => $tipoManoObraRepository->findAll(),
            'textosManoObra' => $this->agruparTextos($textoManoObraRepository->findByActivos()),
            'seleccionadosManoObra' => $seleccionadosManoObra,
            'textosManuales' => $textosManuales,
            'productosBuscador' => $productos,
            'esPresupuestoComplementario' => $esComplementario,
            'lineasDescontables' => $esComplementario ? $this->lineasDescontables($documento) : [],

        ]);
    }


    #[Route('/{id}/guardar-cabecera', name: 'app_documento_guardar_cabecera', methods: ['POST'])]
    public function guardarCabecera(
        int $id,
        Request $request,
        DocumentoCabeceraService $documentoCabeceraService
    ): Response {
        $documentoCabeceraService->guardarCabecera(
            $id,
            $request->request->all()
        );

        $this->addFlash('success', 'Cabecera actualizada correctamente.');

        return $this->redirectToRoute('app_documento_show', [
            'id' => $id,
        ]);
    }

    #[Route('/documento/{id}/guardar-mano-obra', name: 'app_documento_guardar_mano_obra', methods: ['POST'])]
    public function guardarManoObra(
        Request $request,
        Documento $documento,
        DocumentoManoObraService $documentoManoObraService
    ): Response {
        $selecciones = $request->request->all('selecciones');
        $textoManual = $request->request->all('textoManual');

        $documentoManoObraService->guardarDesdeSeleccion($documento, $selecciones, $textoManual);

        $this->addFlash('success', 'Mano de obra guardada correctamente.');

        return $this->redirectToRoute('app_documento_show', [
            'id' => $documento->getId(),
        ]);
    }

    private function construirSeleccionadosPorRelacion(Documento $documento): array
    {
        $out = [];

        foreach ($documento->getManoObra() as $mo) {
            $tipo = $mo->getCategoriaMo();
            if (!$tipo) continue;

            $tipoId = $tipo->getId();
            foreach ($mo->getSeleccionesTexto() as $sel) {
                $out[$tipoId][] = $sel->getTextoManoObra()->getId();
            }
        }

        return $out;
    }    


    // ── Buscador AJAX de productos ──────────────────────────────
    #[Route('/productos/buscar', name: 'app_productos_buscar', methods: ['GET'])]
    public function buscarProductos(
        Request $request,
        ProductosRepository $productosRepository,
        StockReservaRepository $stockReservaRepository
    ): JsonResponse {
        $q = trim($request->query->get('q', ''));

        if (strlen($q) < 2) {
            return $this->json([]);
        }

        $productos = $productosRepository->findBySearchQueryConStock($q);

        $data = array_map(function (array $p) use ($productosRepository, $stockReservaRepository) {
            $stockFisico = (float) $p['stock'];

            $producto = $productosRepository->find($p['id']);
            $stockReservado = $producto
                ? $stockReservaRepository->getCantidadReservadaPorProducto($producto)
                : 0.0;

            $stockDisponible = $stockFisico - $stockReservado;

            return [
                'id' => $p['id'],
                'nombre' => $p['nombre'],
                'pvp' => (float) $p['pvp'],
                'tipo' => $p['tipo'] ?? '—',

                // Compatibilidad con tu JS actual
                'stock' => $stockDisponible,

                // Nuevos valores claros
                'stockFisico' => $stockFisico,
                'stockReservado' => $stockReservado,
                'stockDisponible' => $stockDisponible,
            ];
        }, $productos);

        usort($data, static function (array $a, array $b) {
            return $b['stockDisponible'] <=> $a['stockDisponible']
                ?: strcmp($a['nombre'], $b['nombre']);
        });

        return $this->json($data);
    }

    // ── Guardar línea ───────────────────────────────────────────
    #[Route('/documento/{id}/linea/guardar', name: 'app_documento_guardar_linea', methods: ['POST'])]
    public function guardarLinea(
        Request $request,
        Documento $documento,
        DocumentoLineaService $lineaService,
        DocumentoRepository $documentoRepository
    ): Response {
        $productoId = $request->request->get('productoId') ?: null;
        $tipoLinea = $request->request->get('tipoLinea', 'producto');
        $origenLinea = $request->request->get('origenLinea', 'manual');
        $modoLinea = $request->request->get('modoLinea', 'crear');
        $lineaId = $modoLinea === 'editar'
            ? (int) ($request->request->get('lineaId') ?: 0)
            : 0;

        if ($productoId) {
            $origenLinea = 'producto';
        }

        $destinoFacturacion = $request->request->get(
            'destinoFacturacion',
            DocumentoLinea::DESTINO_PENDIENTE
        );

        try {
            $tipoIva = 21.0;

            if ($this->esPresupuestoComplementario($documento, $documentoRepository)) {
                $tipoIva = $this->obtenerIvaUnicoProyecto($documento);
            }

            if (!$this->esPresupuestoComplementario($documento, $documentoRepository)
                && $destinoFacturacion === DocumentoLinea::DESTINO_FACTURA_OBRA) {
                $ivaFacturaEstado = $lineaService->obtenerEstadoIvaFactura($documento);
                $tipoIvaSolicitado = (float) $request->request->get('tipoIvaFacturaActual', 21);

                $tipoIva = !$ivaFacturaEstado['tieneLineasFactura'] && in_array((int) $tipoIvaSolicitado, [10, 21], true)
                    ? $tipoIvaSolicitado
                    : $lineaService->resolverTipoIvaParaNuevaLineaFactura($documento);
            }
        } catch (\RuntimeException $e) {
            if ($request->isXmlHttpRequest()) {
                return $this->json([
                    'ok' => false,
                    'error' => $e->getMessage(),
                ], Response::HTTP_BAD_REQUEST);
            }

            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_documento_show', [
                'id' => $documento->getId(),
            ]);
        }

        $lineaService->crearLinea(
            documento: $documento,
            descripcion: trim($request->request->get('descripcion', '')),
            coste: $lineaId === 0 && $request->request->has('coste')
                ? (float) $request->request->get('coste')
                : null,
            cantidad: (float) $request->request->get('cantidad', 1),
            precio: (float) $request->request->get('precioConIva', 0),
            descuento: (float) $request->request->get('descuento', 0),
            productoId: $productoId,
            lineaId: $lineaId,
            tipo: $tipoLinea,
            destinoFacturacion: $destinoFacturacion,
            origenLinea: $origenLinea,
            tipoIva: $tipoIva,
            permitirCantidadNegativa: $this->esPresupuestoComplementario($documento, $documentoRepository),
        );

        // Si viene por AJAX, no recargamos la página
        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'ok' => true,
                'message' => 'Línea guardada correctamente',
            ]);
        }

        $this->addFlash('success', 'Línea guardada correctamente');

        return $this->redirectToRoute('app_documento_show', [
            'id' => $documento->getId(),
        ]);
    }

    #[Route('/{id}/linea/{linea}/descontar', name: 'app_documento_linea_descontar', methods: ['POST'])]
    public function descontarLineaAnterior(
        Documento $documento,
        DocumentoLinea $linea,
        Request $request,
        DocumentoRepository $documentoRepository,
        DocumentoLineaService $lineaService
    ): Response {
        if (!$this->esPresupuestoComplementario($documento, $documentoRepository)
            || $linea->getDocumento()?->getProyecto()?->getId() !== $documento->getProyecto()?->getId()
            || !in_array($linea->getDocumento()?->getEstadoComercial(), ['aceptado', 'convertido'], true)) {
            throw $this->createAccessDeniedException('La línea seleccionada no se puede descontar en este presupuesto.');
        }

        try {
            $lineaService->crearLineaDeDescuento($documento, $linea, (float) $request->request->get('cantidad', 0));
            $this->addFlash('success', 'Concepto descontado en el presupuesto complementario.');
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_documento_show', ['id' => $documento->getId()]);
    }

    #[Route('/linea/{id}/coste', name: 'app_documento_linea_actualizar_coste', methods: ['POST'])]
    public function actualizarCosteLinea(
        Request $request,
        DocumentoLinea $linea,
        DocumentoLineaService $lineaService,
        DocumentoAccionesService $documentoAccionesService
    ): Response {
        $documento = $linea->getDocumento();

        if (!$documento) {
            throw $this->createNotFoundException('La línea no tiene documento asociado.');
        }

        if (!$this->isCsrfTokenValid(
            'documento-linea-coste-' . $linea->getId(),
            $request->request->get('_token')
        )) {
            throw $this->createAccessDeniedException('Token CSRF no válido.');
        }

        $acciones = $documentoAccionesService->getAccionesDisponibles($documento);

        if ($documento->getTipoDocumento() !== 'presupuesto' || !$acciones['puedeEditarLineas']) {
            throw $this->createAccessDeniedException('El coste de esta línea no se puede modificar.');
        }

        if (!in_array($linea->getTipoLinea(), ['producto', 'servicio', 'mano_obra'], true)) {
            throw $this->createAccessDeniedException('Este tipo de línea no admite coste estimado editable.');
        }

        $costeRecibido = trim((string) $request->request->get('costeUnitario', ''));
        $costeNormalizado = str_replace(',', '.', $costeRecibido);

        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $costeNormalizado)) {
            $this->addFlash('error', 'Introduce un coste válido, mayor o igual que cero y con un máximo de dos decimales.');

            return $this->redirectToRoute('app_documento_show', [
                'id' => $documento->getId(),
            ]);
        }

        try {
            $lineaService->actualizarCosteEstimado($linea, (float) $costeNormalizado);
            $this->addFlash('success', 'Coste estimado actualizado correctamente.');
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_documento_show', [
            'id' => $documento->getId(),
        ]);
    }

    #[Route('/{id}/budget-flow/configuradores', name: 'app_documento_budget_flow_configuradores', methods: ['GET'])]
    public function budgetFlowConfiguradores(
        Documento $documento,
        BudgetFlowConfiguratorService $budgetFlowConfiguratorService
    ): Response {
        return $this->render('budget_flow/configuradores_documento.html.twig', [
            'documento' => $documento,
            'configuradores' => $budgetFlowConfiguratorService->listarConfiguradores(),
        ]);
    }

    #[Route('/{id}/budget-flow/configurador/{codigo}', name: 'app_documento_budget_flow_configurador', methods: ['GET', 'POST'])]
    public function budgetFlowConfigurador(
        Request $request,
        Documento $documento,
        string $codigo,
        BudgetFlowConfiguratorService $budgetFlowConfiguratorService,
        BudgetFlowDocumentoService $budgetFlowDocumentoService
    ): Response {
        $configurador = $budgetFlowConfiguratorService->obtenerConfiguradorParaFormulario($codigo);

        $valores = [];
        $validacion = null;
        $resultado = null;
        $solicitudApiJson = null;

        if ($request->isMethod('POST')) {
            $valores = $request->request->all('valores');
            $preparacion = $budgetFlowDocumentoService->preparar($codigo, $valores);
            $valores = $preparacion['valores'];
            $validacion = $preparacion['validacion'];
            $solicitudApiJson = json_encode($preparacion['solicitud'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

            if ($validacion['valido'] ?? false) {
                $resultado = $budgetFlowConfiguratorService->generar($configurador, $valores);
            }
        }

        return $this->render('budget_flow/configurador.html.twig', [
            'configurador' => $configurador,
            'valores' => $valores,
            'validacion' => $validacion,
            'resultado' => $resultado,
            'documento' => $documento,
            'solicitudApiJson' => $solicitudApiJson,
        ]);
    }

    #[Route('/{id}/budget-flow/configurador/{codigo}/anadir-lineas', name: 'app_documento_budget_flow_anadir_lineas', methods: ['POST'])]
    public function anadirLineasBudgetFlow(
        Request $request,
        Documento $documento,
        string $codigo,
        BudgetFlowDocumentoService $budgetFlowDocumentoService
    ): Response {
        if (!$this->isCsrfTokenValid('budget-flow-anadir-lineas-' . $documento->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido');
        }

        $lineas = json_decode((string) $request->request->get('lineas', '[]'), true);

        if (!is_array($lineas) || count($lineas) === 0) {
            $this->addFlash('warning', 'El configurador no ha generado líneas para añadir.');

            return $this->redirectToRoute('app_documento_budget_flow_configurador', [
                'id' => $documento->getId(),
                'codigo' => $codigo,
            ]);
        }

        try {
            $budgetFlowDocumentoService->incorporarLineas($documento, $lineas, false);
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_documento_budget_flow_configurador', [
                'id' => $documento->getId(),
                'codigo' => $codigo,
            ]);
        }

        $this->addFlash('success', 'Líneas de BudgetFlow añadidas al presupuesto.');

        return $this->redirectToRoute('app_documento_show', [
            'id' => $documento->getId(),
        ]);
    }

    #[Route('/{id}/iva-factura', name: 'app_documento_cambiar_iva_factura', methods: ['POST'])]
    public function cambiarIvaFactura(
        Request $request,
        Documento $documento,
        DocumentoLineaService $lineaService
    ): Response {
        if (!$this->isCsrfTokenValid('documento-iva-factura-' . $documento->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido');
        }

        if ($documento->getTipoDocumento() !== 'presupuesto') {
            throw new \RuntimeException('Solo se puede cambiar el IVA de factura en presupuestos.');
        }

        $tipoIva = (float) $request->request->get('tipoIvaFactura', 21);

        try {
            $lineaService->cambiarIvaLineasFactura($documento, $tipoIva);
            $this->addFlash('success', sprintf('IVA de factura cambiado al %d %%.', (int) $tipoIva));
        } catch (\Throwable $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_documento_show', [
            'id' => $documento->getId(),
        ]);
    }    

    #[Route('/documento/linea/{id}/eliminar', name: 'app_documento_linea_eliminar', methods: ['POST'])]
    public function eliminarLinea(
        Request $request,
        DocumentoLinea $linea,
        DocumentoLineaService $lineaService
    ): Response {
        $documento = $linea->getDocumento();


        if (!$this->isCsrfTokenValid('eliminar-linea-' . $linea->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido');
        }

        $lineaService->eliminarLinea($linea);

        $this->addFlash('success', 'Línea eliminada correctamente');

        return $this->redirectToRoute('app_documento_show', [
            'id' => $documento->getId(),
        ]);
    }    

    #[Route('/{id}/pdf', name: 'app_documento_pdf')]
    public function pdf(
        int $id,
        Request $request,
        DocumentoVerService $documentoVerService,
        LocalImageDataUri $pdfImages
    ): Response {
        $documento = $documentoVerService->obtenerPorId($id);

        $tpl = (string) $request->query->get('tpl', 'clasico');

        $plantillasPermitidas = ['clasico', 'moderno', 'obra', 'cliente'];
        if (!in_array($tpl, $plantillasPermitidas, true)) {
            $tpl = 'clasico';
        }

        if ($documento->isRectificativaTpv()) {
            $tpl = 'clasico';
        }

        $esTicketConCliente = in_array($documento->getTipoDocumento(), ['ticket', 'ticket_rectificativo'], true)
            && $documento->getCliente() !== null;
        $template = $esTicketConCliente && $tpl === 'clasico' && !$request->query->getBoolean('ocultar_importes')
            ? 'admin_pro/factura/pdf.html.twig'
            : sprintf('documento/pdf-%s.html.twig', $tpl);

        $iva = $this->resolverEtiquetaIvaDocumento($documento);
        // El PDF clásico puede compartirse sin el desglose económico de cada partida.
        // Los totales fiscales se mantienen siempre, especialmente en facturas.
        $mostrarImportesLineas = !$request->query->getBoolean('ocultar_importes');
        
        $html = $this->renderView($template, [
            'documento' => $documento,
            'ticket' => $documento,
            'iva' => $iva,
            'mostrarImportesLineas' => $mostrarImportesLineas,
            // Keep the template variable, but pass image bytes instead of a file URI.
            'logoPath' => $pdfImages->convert('public/img/logo.png'),
        ]);

        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setChroot($this->getParameter('kernel.project_dir') . '/public');

        $dompdf = new Dompdf($options);
        $dompdf->setOptions($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            ['Content-Type' => 'application/pdf']
        );
    }


    #[Route('/{id}/entregar', name: 'app_documento_entregar', methods: ['POST'])]
    public function entregar(
        int $id,
        DocumentoEstadoService $estadoService,
        ProyectoCalculatorService $proyectoService
    ): Response {
        try {
            $estadoService->marcarComoEntregado($id);
            $proyectoService->recalcularProyectoDesdeDocumento($id);

            $this->addFlash('success', 'Documento marcado como entregado.');
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_documento_show', ['id' => $id]);
    }

    #[Route('/{id}/aceptar', name: 'app_documento_aceptar', methods: ['POST'])]
    public function aceptar(
        int $id,
        Request $request,
        DocumentoEstadoService $documentoEstadoService
    ): Response {
        $volverAlDashboardComercial = $request->request->get('volver') === 'presupuestos_comercial';

        try {
            $presupuesto = $documentoEstadoService->aceptarPresupuesto($id);

            $this->addFlash(
                'success',
                'Presupuesto aceptado correctamente.'
            );

            if ($volverAlDashboardComercial) {
                return $this->redirectToRoute('admin_comercial_presupuestos');
            }

            return $this->redirectToRoute('app_documento_show', [
                'id' => $presupuesto->getId(),
            ]);

        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());

            if ($volverAlDashboardComercial) {
                return $this->redirectToRoute('admin_comercial_presupuestos');
            }

            return $this->redirectToRoute('app_documento_show', [
                'id' => $id,
            ]);
        }
    }

    #[Route('/{id}/rechazar', name: 'app_documento_rechazar', methods: ['POST'])]
    public function rechazar(
        int $id,
        DocumentoEstadoService $estadoService
    ): Response {
        try {
            $estadoService->rechazar($id);
            $this->addFlash('success', 'Documento rechazado.');
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_documento_show', ['id' => $id]);
    }    

    #[Route('/', name: 'documento_index')]
    public function index(Request $request, DocumentoRepository $documentoRepo): Response
    {
        $filtros = [
            'busqueda'        => $request->query->get('busqueda', ''),
            'tipo'            => $request->query->get('tipo', ''),
            'estadoComercial' => $request->query->get('estadoComercial', ''),
            'estadoCobro'     => $request->query->get('estadoCobro', ''),
        ];

        $documentos = $documentoRepo->findByFiltros($filtros);

        return $this->render('documento/index.html.twig', [
            'documentos' => $documentos,
            'filtros'    => $filtros,
        ]);
    }    

    private function agruparTextos(array $textos): array
    {
        $resultado = [];

        foreach ($textos as $texto) {
            $tipoId = $texto->getTipoXo()->getId();
            $resultado[$tipoId][] = $texto;
        }

        return $resultado;
    }    

    private function construirTextosManual(Documento $documento): array
    {
        $out = [];

        foreach ($documento->getManoObra() as $mo) {
            if ($mo->getCategoriaMo()) {
                $out[$mo->getCategoriaMo()->getId()] = $mo->getTextoMo();
            }
        }

        return $out;
    }

    private function resolverEtiquetaIvaDocumento(Documento $documento): string
    {
        $tipos = [];

        foreach ($documento->getLineas() as $linea) {
            if ((float) $linea->getSubtotal() === 0.0 && (float) $linea->getTotalIva() === 0.0) {
                continue;
            }

            $tipo = (int) round((float) $linea->getTipoIva());
            $tipos[$tipo] = $tipo;
        }

        if (count($tipos) === 0) {
            return '0 %';
        }

        if (count($tipos) === 1) {
            return reset($tipos) . ' %';
        }

        return 'varios';
    }

    private function esPresupuestoComplementario(Documento $documento, DocumentoRepository $documentoRepository): bool
    {
        if ($documento->getTipoDocumento() !== 'presupuesto' || !$documento->getProyecto()) {
            return false;
        }

        $inicial = $documentoRepository->findPresupuestoInicialDeProyecto($documento->getProyecto());

        return $inicial !== null
            && $inicial->getId() !== $documento->getId()
            && in_array($inicial->getEstadoComercial(), ['aceptado', 'convertido'], true);
    }

    private function lineasDescontables(Documento $documento): array
    {
        $lineas = [];
        foreach ($documento->getProyecto()->getDocumentos() as $origen) {
            if ($origen === $documento
                || $origen->getTipoDocumento() !== 'presupuesto'
                || !in_array($origen->getEstadoComercial(), ['aceptado', 'convertido'], true)) {
                continue;
            }

            foreach ($origen->getLineas() as $linea) {
                if ($linea->getTipoLinea() !== 'comentario' && (float) $linea->getCantidad() > 0) {
                    $lineas[] = $linea;
                }
            }
        }

        return $lineas;
    }

    private function obtenerIvaUnicoProyecto(Documento $documento): float
    {
        $tipos = [];
        foreach ($documento->getProyecto()->getDocumentos() as $presupuesto) {
            if ($presupuesto === $documento || $presupuesto->getTipoDocumento() !== 'presupuesto'
                || !in_array($presupuesto->getEstadoComercial(), ['aceptado', 'convertido'], true)) {
                continue;
            }
            foreach ($presupuesto->getLineas() as $linea) {
                if ((float) $linea->getSubtotal() !== 0.0) {
                    $tipos[(string) $linea->getTipoIva()] = (float) $linea->getTipoIva();
                }
            }
        }

        if (count($tipos) !== 1) {
            throw new \RuntimeException('El proyecto debe tener un único IVA (10 % o 21 %) antes de crear presupuestos complementarios.');
        }

        $iva = (float) reset($tipos);
        if (!in_array((int) $iva, [10, 21], true)) {
            throw new \RuntimeException('El IVA del proyecto debe ser 10 % o 21 %.');
        }

        return $iva;
    }

    #[Route('/documento/{id}/preset/{tipo}', name: 'app_documento_mano_obra_preset')]
    public function aplicarPreset(
        Documento $documento,
        string $tipo,
        DocumentoManoObraService $service
    ): Response {
        $service->aplicarPreset($documento, $tipo);

        $this->addFlash('success', 'Configuración aplicada');

        return $this->redirectToRoute('app_documento_show', [
            'id' => $documento->getId()
        ]);
    }    


}
