<?php

namespace App\Controller;

use App\Repository\DocumentoRepository;
use App\Repository\ClientesRepository;
use App\Entity\Documento;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Route('admin/tickets')]

final class TicketController extends AbstractController
{
    #[Route('', name: 'admin_ticket_index', methods: ['GET'])]
    public function index(
        Request $request,
        DocumentoRepository $documentoRepository
    ): Response {
        $anioActual = (int) (new \DateTimeImmutable())->format('Y');

        $anio = $request->query->getInt('anio', $anioActual);
        $trimestre = $request->query->getInt(
            'trimestre',
            $this->obtenerTrimestreActual()
        );

        if ($anio < 2000 || $anio > 2100) {
            $anio = $anioActual;
        }

        if (!in_array($trimestre, [0, 1, 2, 3, 4], true)) {
            $trimestre = $this->obtenerTrimestreActual();
        }

        [$fechaDesde, $fechaHasta] = $this->obtenerPeriodoTrimestre(
            $anio,
            $trimestre
        );

        $tickets = $documentoRepository->findTicketsPorPeriodo(
            $fechaDesde,
            $fechaHasta
        );

        $resumen = $documentoRepository->getResumenTicketsPorPeriodo(
            $fechaDesde,
            $fechaHasta
        );

        return $this->render('admin_pro/ticket/index.html.twig', [
            'tickets' => $tickets,
            'resumen' => $resumen,
            'anio' => $anio,
            'trimestre' => $trimestre,
            'esAnual' => $trimestre === 0,
            'fechaDesde' => $fechaDesde,
            'fechaHasta' => $fechaHasta->modify('-1 day'),
            'aniosDisponibles' => range($anioActual, $anioActual - 5),
        ]);
    }

    private function obtenerTrimestreActual(): int
    {
        $mes = (int) (new \DateTimeImmutable())->format('n');

        return (int) ceil($mes / 3);
    }

    private function obtenerPeriodoTrimestre(
        int $anio,
        int $trimestre
    ): array {
        if ($trimestre === 0) {
            $fechaDesde = new \DateTimeImmutable(sprintf('%04d-01-01', $anio));

            return [$fechaDesde, $fechaDesde->modify('+1 year')];
        }

        $mesInicial = (($trimestre - 1) * 3) + 1;

        $fechaDesde = new \DateTimeImmutable(sprintf(
            '%04d-%02d-01',
            $anio,
            $mesInicial
        ));

        $fechaHasta = $fechaDesde->modify('+3 months');

        return [$fechaDesde, $fechaHasta];
    }

    #[Route('/{id}/pdf',name: 'admin_ticket_pdf',methods: ['GET'])]
    public function pdf(Documento $ticket): Response
    {
        /*if ($ticket->getTipoDocumento() !== 'ticket') {
            throw $this->createNotFoundException(
                'El documento indicado no es un ticket.'
            );
        }*/

        $conCliente = $ticket->getCliente() !== null;
        $html = $this->renderView(
            $conCliente ? 'admin_pro/factura/pdf.html.twig' : 'admin_pro/ticket/pdf.html.twig',
            ['ticket' => $ticket]
        );

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');

        /*
        * Para un ticket estrecho puedes usar un tamaño personalizado.
        * 80 mm de ancho son aproximadamente 226 puntos.
        */
        $dompdf->setPaper($conCliente ? 'A4' : [0, 0, 226.77, 600], 'portrait');

        $dompdf->render();

        $nombreArchivo = sprintf(
            'ticket_%s.pdf',
            str_replace('-', '_', $ticket->getNumeroFormateado())
        );

        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => sprintf(
                    'inline; filename="%s"',
                    $nombreArchivo
                ),
            ]
        );
    }

    #[Route('/{id}/asociar-cliente', name: 'admin_ticket_asociar_cliente', methods: ['GET', 'POST'])]
    public function asociarCliente(
        Documento $ticket,
        Request $request,
        ClientesRepository $clientesRepository,
        EntityManagerInterface $entityManager
    ): Response {
        if (!in_array($ticket->getTipoDocumento(), ['ticket', 'ticket_rectificativo'], true)) {
            throw $this->createNotFoundException('El documento indicado no es un ticket.');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('asociar-cliente-ticket-' . $ticket->getId(), (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF no válido.');
            }

            $clienteId = $request->request->getBoolean('quitar_cliente')
                ? 0
                : $request->request->getInt('cliente_id');
            $cliente = $clienteId > 0 ? $clientesRepository->find($clienteId) : null;
            if ($clienteId > 0 && $cliente === null) {
                $this->addFlash('error', 'El cliente seleccionado no existe.');
            } else {
                $ticket->setCliente($cliente);
                $entityManager->flush();
                $this->addFlash('success', $cliente
                    ? 'Cliente asociado al ticket correctamente.'
                    : 'Cliente desasociado del ticket correctamente.');

                return $this->redirectToRoute('app_documento_show', ['id' => $ticket->getId()]);
            }
        }

        return $this->render('admin_pro/ticket/asociar_cliente.html.twig', [
            'ticket' => $ticket,
            'clientes' => $clientesRepository->findBy([], ['nombreCl' => 'ASC', 'apellidosCl' => 'ASC']),
        ]);
    }

    #[Route('/pdf-trimestre/{anio}/{trimestre}',name: 'admin_ticket_pdf_trimestre',methods: ['GET'])]
    public function pdfTrimestre(
        int $anio,
        int $trimestre,
        DocumentoRepository $documentoRepository
    ): Response {
        if (!in_array($trimestre, [0, 1, 2, 3, 4], true)) {
            throw $this->createNotFoundException(
                'Periodo no válido.'
            );
        }

        [$fechaDesde, $fechaHasta] = $this->obtenerPeriodoTrimestre(
            $anio,
            $trimestre
        );

        $tickets = $documentoRepository->findTicketsPorPeriodo(
            $fechaDesde,
            $fechaHasta
        );

        if (empty($tickets)) {
            throw $this->createNotFoundException(
                'No hay tickets en el periodo seleccionado.'
            );
        }

        $html = $this->renderView(
            'admin_pro/ticket/pdf_trimestre.html.twig',
            [
                'tickets' => $tickets,
                'anio' => $anio,
                'trimestre' => $trimestre,
            ]
        );

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', true);

        $dompdf = new Dompdf($options);

        $dompdf->loadHtml($html, 'UTF-8');

        /*
        * Para enviar al asesor recomiendo A4.
        * Un ticket por página.
        */
        $dompdf->setPaper(
    [0, 0, 226.77, 500],
    'portrait'
);
        $dompdf->render();

        $nombreArchivo = $trimestre === 0
            ? sprintf('Tickets_Anual_%d.pdf', $anio)
            : sprintf('Tickets_%dT_%d.pdf', $trimestre, $anio);

        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',

                /*
                * attachment = descarga automática
                */
                'Content-Disposition' => sprintf(
                    'attachment; filename="%s"',
                    $nombreArchivo
                ),
            ]
        );
    }    



    #[Route('/resumen/{anio}/{trimestre}/pdf',name: 'admin_ticket_resumen_pdf', methods: ['GET'])]
    public function resumenPdf(
        int $anio,
        int $trimestre,
        DocumentoRepository $documentoRepository,

    ): Response {
        [$fechaDesde, $fechaHasta] = $this->obtenerPeriodoTrimestre(
            $anio,
            $trimestre
        );

        $tickets = $documentoRepository->findTicketsPorPeriodo(
            $fechaDesde,
            $fechaHasta
        );

        $resumen = $documentoRepository->getResumenTicketsPorPeriodo(
            $fechaDesde,
            $fechaHasta
        );

        $html = $this->renderView(
            'admin_pro/ticket/resumen_pdf.html.twig',
            [
                'tickets' => $tickets,
                'resumen' => $resumen,
                'anio' => $anio,
                'trimestre' => $trimestre,
                'esAnual' => $trimestre === 0,
                'fechaDesde' => $fechaDesde,
                'fechaHasta' => $fechaHasta->modify('-1 day'),
            ]
        );

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $nombre = $trimestre === 0
            ? sprintf('Resumen_Tickets_Anual_%d.pdf', $anio)
            : sprintf('Resumen_Tickets_%dT_%d.pdf', $trimestre, $anio);

        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => sprintf(
                    'attachment; filename="%s"',
                    $nombre
                ),
            ]
        );
    }    


    #[Route('/resumen/{anio}/{trimestre}/csv',name: 'admin_ticket_resumen_csv',methods: ['GET'])]
    public function resumenCsv(
        int $anio,
        int $trimestre,
        DocumentoRepository $documentoRepository
    ): StreamedResponse {
        [$fechaDesde, $fechaHasta] = $this->obtenerPeriodoTrimestre(
            $anio,
            $trimestre
        );

        $tickets = $documentoRepository->findTicketsPorPeriodo(
            $fechaDesde,
            $fechaHasta
        );

        $nombre = $trimestre === 0
            ? sprintf('Resumen_Tickets_Anual_%d.csv', $anio)
            : sprintf('Resumen_Tickets_%dT_%d.csv', $trimestre, $anio);

        $response = new StreamedResponse(
            function () use ($tickets): void {
                $salida = fopen('php://output', 'wb');

                if ($salida === false) {
                    throw new \RuntimeException(
                        'No se pudo abrir la salida CSV.'
                    );
                }

                /*
                * BOM UTF-8 para que Excel reconozca tildes y ñ.
                */
                fwrite($salida, "\xEF\xBB\xBF");

                fputcsv(
                    $salida,
                    [
                        'Número',
                        'Fecha',
                        'Base imponible',
                        'IVA',
                        'Total',
                        'Total cobrado',
                        'Estado',
                    ],
                    ','
                );

                foreach ($tickets as $ticket) {
                    $estado = $ticket->getTipoDocumento() === 'ticket_rectificativo'
                        ? 'Rectifica'
                        : ($ticket->getRectificativas()->isEmpty() ? $ticket->getEstadoCobro() : 'Rectificada');

                    fputcsv(
                        $salida,
                        [
                            $ticket->getNumeroFormateado(),
                            $ticket->getFechaEmision()?->format('d/m/Y'),
                            number_format(
                                (float) $ticket->getBaseImponible(),
                                2,
                                '.',
                                ''
                            ),
                            number_format(
                                (float) $ticket->getTotalIva(),
                                2,
                                '.',
                                ''
                            ),
                            number_format(
                                (float) $ticket->getTotal(),
                                2,
                                '.',
                                ''
                            ),
                            number_format(
                                (float) $ticket->getTotalCobrado(),
                                2,
                                '.',
                                ''
                            ),
                            $estado,
                        ],
                        ','
                    );
                }

                fclose($salida);
            }
        );

        $response->headers->set(
            'Content-Type',
            'text/csv; charset=UTF-8'
        );

        $response->headers->set(
            'Content-Disposition',
            sprintf('attachment; filename="%s"', $nombre)
        );

        return $response;
}    
}
