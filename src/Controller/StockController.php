<?php

namespace App\Controller;

use App\Entity\StockMovimiento;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use App\Repository\StockMovimientoRepository;
use App\Repository\ProductosRepository;
use App\Repository\ProyectoRepository;
use App\Service\Stock\ProductoCatalogoLimpiezaService;
use App\Service\Stock\StockGestionService;
use Symfony\Component\HttpFoundation\Request;
use Doctrine\ORM\EntityManagerInterface;


#[Route('/admin/stock')]
class StockController extends AbstractController

{
    public function __construct(
        private readonly StockMovimientoRepository $stockMovimientoRepository,
        private readonly ProductosRepository $productosRepository,
        private EntityManagerInterface $em

    ) {
    }

    #[Route('', name: 'stock_index')]
    public function index(
        Request $request,
        StockMovimientoRepository $stockMovimientoRepository,
        ProductosRepository $productosRepository,
        ProyectoRepository $proyectoRepository,
    ): Response {
        $busquedaProductos = trim((string) $request->query->get('q', ''));

        return $this->render('stock/index.html.twig', [
            'stock' => $stockMovimientoRepository->findResumenStock(),
            'productos' => $productosRepository->findBy([], ['descripcion_Pd' => 'ASC']),
            'obrasIniciadas' => $proyectoRepository->findObrasIniciadasAbiertas(),
            'busquedaProductos' => $busquedaProductos,
            'productosLimpieza' => $productosRepository->buscarParaLimpiezaCatalogo($busquedaProductos),
        ]);
    }

    #[Route('/asociar-producto', name: 'stock_asociar_producto', methods: ['POST'])]
    public function asociarProducto(
        Request $request,
        StockMovimientoRepository $stockMovimientoRepository,
        ProductosRepository $productosRepository
    ): Response {
        if (!$this->isCsrfTokenValid('stock_asociar_producto', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $productoId = $request->request->get('productoId');
        $descripcion = $request->request->get('descripcion');
        $referenciaProveedor = $request->request->get('referenciaProveedor') ?: null;
        $facturaProveedorId = $request->request->get('facturaProveedorId') ?: null;

        $producto = null;

        if ($productoId) {
            $producto = $productosRepository->find($productoId);
        }

        $movimientos = $stockMovimientoRepository->findMovimientosParaAsociarProducto(
            $descripcion,
            $referenciaProveedor,
            $facturaProveedorId
        );

        foreach ($movimientos as $movimiento) {
            $movimiento->setProducto($producto);
        }

        $this->em->flush();

        $this->addFlash('success', 'Producto asociado al stock correctamente.');

        return $this->redirectToRoute('stock_index');
    }

    /**
     * Acciones administrativas masivas de stock. Se mantiene separada de la
     * asociación individual para poder retirarla sin afectar al flujo actual.
     */
    #[Route('/acciones-masivas', name: 'stock_acciones_masivas', methods: ['POST'])]
    public function accionesMasivas(
        Request $request,
        ProyectoRepository $proyectoRepository,
        StockGestionService $stockGestionService,
    ): Response {
        if (!$this->isCsrfTokenValid('stock_acciones_masivas', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $grupos = $request->request->all('grupos');
        $accion = $request->request->get('accion');

        if ($grupos === []) {
            $this->addFlash('warning', 'Selecciona al menos una línea de stock.');
            return $this->redirectToRoute('stock_index');
        }

        try {
            $cantidad = $this->em->wrapInTransaction(function () use (
                $accion,
                $grupos,
                $request,
                $proyectoRepository,
                $stockGestionService,
            ): int {
                $cantidad = match ($accion) {
                    'obra' => $this->asignarStockAObra(
                        $request,
                        $grupos,
                        $proyectoRepository,
                        $stockGestionService,
                    ),
                    default => throw new \LogicException('Acción de stock no válida.'),
                };

                $this->em->flush();

                return $cantidad;
            });

            if ($cantidad === 0) {
                $this->addFlash('warning', 'No había movimientos disponibles para esa acción.');
            } elseif ($accion === 'obra') {
                $this->addFlash('success', sprintf('%d grupo(s) de stock asignado(s) a la obra.', $cantidad));
            }
        } catch (\LogicException $e) {
            $this->addFlash('warning', $e->getMessage());
        }

        return $this->redirectToRoute('stock_index');
    }

    private function asignarStockAObra(
        Request $request,
        array $grupos,
        ProyectoRepository $proyectoRepository,
        StockGestionService $stockGestionService,
    ): int {
        $proyecto = $proyectoRepository->find($request->request->getInt('proyectoId'));

        if (!$proyecto) {
            throw new \LogicException('Selecciona una obra iniciada.');
        }

        return $stockGestionService->asignarGruposAObra($grupos, $proyecto);
    }

    #[Route('/productos-obsoletos', name: 'stock_productos_obsoletos', methods: ['POST'])]
    public function gestionarProductosObsoletos(
        Request $request,
        ProductoCatalogoLimpiezaService $limpiezaService,
    ): Response {
        if (!$this->isCsrfTokenValid('stock_productos_obsoletos', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $ids = $request->request->all('productoIds');
        $accion = (string) $request->request->get('accion');
        $conservarId = $request->request->getInt('conservarId') ?: null;
        $busqueda = trim((string) $request->request->get('busquedaProductos', ''));

        try {
            $cantidad = $this->em->wrapInTransaction(function () use (
                $accion,
                $ids,
                $conservarId,
                $limpiezaService,
            ): int {
                $cantidad = match ($accion) {
                    'obsoletos' => $limpiezaService->marcarObsoletos($ids, $conservarId),
                    'reactivar' => $limpiezaService->reactivar($ids),
                    default => throw new \LogicException('Acción de catálogo no válida.'),
                };

                $this->em->flush();

                return $cantidad;
            });

            if ($cantidad === 0) {
                $this->addFlash('warning', 'No hubo cambios: los productos ya tenían ese estado.');
            } elseif ($accion === 'obsoletos') {
                $this->addFlash('success', sprintf('%d producto(s) marcado(s) como obsoleto(s).', $cantidad));
            } else {
                $this->addFlash('success', sprintf('%d producto(s) reactivado(s).', $cantidad));
            }
        } catch (\LogicException $e) {
            $this->addFlash('warning', $e->getMessage());
        }

        return $this->redirectToRoute('stock_index', ['q' => $busqueda]);
    }
}
