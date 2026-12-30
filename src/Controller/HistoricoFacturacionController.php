<?php

namespace App\Controller;

use App\Repository\HistoricoDocumentoRepository;
use App\Service\Historico\HistoricoDocumento;
use App\Service\Historico\HistoricoPdfService;
use App\Service\Pdf\LocalImageDataUri;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/historico-facturacion')]
final class HistoricoFacturacionController extends AbstractController
{
    #[Route('', name: 'historico_facturacion_index', methods: ['GET'])]
    public function index(Request $request, HistoricoDocumentoRepository $repository): Response
    {
        $fechaDesde = $this->fecha($request->query->get('fechaDesde'));
        $fechaHasta = $this->fecha($request->query->get('fechaHasta'));
        if ($fechaDesde && $fechaHasta && $fechaDesde > $fechaHasta) {
            [$fechaDesde, $fechaHasta] = [$fechaHasta, $fechaDesde];
        }

        $filtros = [
            'fechaDesde' => $fechaDesde,
            'fechaHasta' => $fechaHasta,
            'cliente' => trim((string) $request->query->get('cliente', '')),
            'numero' => trim((string) $request->query->get('numero', '')),
        ];

        return $this->render('historico_facturacion/index.html.twig', [
            'documentos' => $repository->search($filtros),
            'filtros' => $filtros,
        ]);
    }

    #[Route('/{origen}/{id}', name: 'historico_facturacion_show', requirements: ['origen' => 'documento|cesta', 'id' => '\\d+'], methods: ['GET'])]
    public function show(string $origen, int $id, HistoricoDocumentoRepository $repository): Response
    {
        $documento = $repository->find($origen, $id);
        if (!$documento) {
            throw $this->createNotFoundException('El documento histórico no existe.');
        }

        return $this->render('historico_facturacion/show.html.twig', [
            'documento' => $documento,
        ]);
    }

    #[Route('/{origen}/{id}/pdf', name: 'historico_facturacion_pdf', requirements: ['origen' => 'documento|cesta', 'id' => '\\d+'], methods: ['GET'])]
    public function pdf(
        string $origen,
        int $id,
        HistoricoDocumentoRepository $repository,
        HistoricoPdfService $pdfService,
        LocalImageDataUri $pdfImages,
    ): Response {
        $documento = $repository->find($origen, $id);
        if (!$documento) {
            throw $this->createNotFoundException('El documento histórico no existe.');
        }

        if ($original = $pdfService->original($documento)) {
            return $original;
        }

        $html = $this->renderView('historico_facturacion/pdf.html.twig', [
            'documento' => $documento,
            'logoPath' => $pdfImages->convert('public/img/logo.png'),
        ]);

        $options = new Options();
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setChroot($this->getParameter('kernel.project_dir') . '/public');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return new Response($dompdf->output(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="%s.pdf"', $this->nombrePdf($documento)),
        ]);
    }

    private function fecha(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }

    private function nombrePdf(HistoricoDocumento $documento): string
    {
        return preg_replace('/[^A-Za-z0-9._-]+/', '_', $documento->getNumeroFormateado()) ?: 'documento-historico';
    }
}
