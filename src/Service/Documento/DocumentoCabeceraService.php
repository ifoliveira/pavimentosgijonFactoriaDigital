<?php

namespace App\Service\Documento;

use App\Entity\Clientes;
use App\Entity\Documento;
use App\Entity\DocumentoLinea;
use App\Repository\ClientesRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\Repository\DocumentoRepository;

class DocumentoCabeceraService
{
    public function __construct(
        private DocumentoRepository $documentoRepository,
        private ClientesRepository $clientesRepository,
        private EntityManagerInterface $em
    ) {
    }

    public function guardarCabecera(int $documentoId, array $data): void
    {
        $documento = $this->documentoRepository->find($documentoId);

        if (!$documento) {
            throw new \RuntimeException('Documento no encontrado.');
        }

        $cliente = $documento->getCliente();
        if (($data['modoCliente'] ?? null) === 'nuevo') {
            $datosNuevoCliente = is_array($data['nuevoCliente'] ?? null) ? $data['nuevoCliente'] : [];
            $nombre = trim((string) ($datosNuevoCliente['nombre'] ?? ''));
            if ($nombre === '') {
                throw new \RuntimeException('El nombre del nuevo cliente es obligatorio.');
            }

            $cliente = (new Clientes())
                ->setNombreCl($nombre)
                ->setApellidosCl($this->textoOpcional($datosNuevoCliente['apellidos'] ?? null))
                ->setTelefono1Cl($this->textoOpcional($datosNuevoCliente['telefono1'] ?? null))
                ->setTelefono2Cl($this->textoOpcional($datosNuevoCliente['telefono2'] ?? null))
                ->setDireccionCl($this->textoOpcional($datosNuevoCliente['direccion'] ?? null))
                ->setCiudadCl($this->textoOpcional($datosNuevoCliente['ciudad'] ?? null))
                ->setEmailCl($this->textoOpcional($datosNuevoCliente['email'] ?? null));
            $this->em->persist($cliente);
        } elseif (!empty($data['clienteId'])) {
            $cliente = $this->clientesRepository->find($data['clienteId']);
            if (!$cliente) {
                throw new \RuntimeException('Cliente no encontrado.');
            }
        } elseif (!$cliente instanceof Clientes) {
            throw new \RuntimeException('Selecciona un cliente o crea uno nuevo.');
        }

        $documento->setCliente($cliente);
        if (array_key_exists('notas', $data)) {
            $documento->setNotas($data['notas']);
        }

        if ($cliente instanceof Clientes && isset($data['cliente']) && is_array($data['cliente'])) {
            $datosCliente = $data['cliente'];
            $nombre = trim((string) ($datosCliente['nombre'] ?? ''));
            if ($nombre === '') {
                throw new \RuntimeException('El nombre del cliente es obligatorio.');
            }

            $cliente
                ->setNombreCl($nombre)
                ->setApellidosCl($this->textoOpcional($datosCliente['apellidos'] ?? null))
                ->setTelefono1Cl($this->textoOpcional($datosCliente['telefono1'] ?? null))
                ->setTelefono2Cl($this->textoOpcional($datosCliente['telefono2'] ?? null))
                ->setDireccionCl($this->textoOpcional($datosCliente['direccion'] ?? null))
                ->setCiudadCl($this->textoOpcional($datosCliente['ciudad'] ?? null))
                ->setEmailCl($this->textoOpcional($datosCliente['email'] ?? null));
        }

        // Al identificar desde el presupuesto una obra que aún no tenía
        // cliente, mantenemos ambos registros alineados. No sobrescribimos
        // nunca un cliente ya asignado al proyecto.
        if ($cliente instanceof Clientes
            && $documento->getProyecto() !== null
            && $documento->getProyecto()->getCliente() === null) {
            $documento->getProyecto()->setCliente($cliente);
        }

        if (!empty($data['fechaEmision'])) {
            $documento->setFechaEmision(new \DateTime($data['fechaEmision']));
        }

        $this->em->flush();
    }

    private function textoOpcional(mixed $valor): ?string
    {
        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }
}
