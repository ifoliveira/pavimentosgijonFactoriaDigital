<?php

namespace App\Tests\Service;

use App\Entity\Clientes;
use App\Entity\Documento;
use App\Entity\Proyecto;
use App\Repository\ClientesRepository;
use App\Repository\DocumentoRepository;
use App\Service\Documento\DocumentoCabeceraService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class DocumentoCabeceraClienteTest extends TestCase
{
    public function testAsignarClienteAlPresupuestoActualizaElProyectoPendiente(): void
    {
        $proyecto = (new Proyecto())->setNombre('Reforma pendiente, calle Corrida 12');
        $presupuesto = (new Documento())
            ->setTipoDocumento('presupuesto')
            ->setProyecto($proyecto);
        $cliente = (new Clientes())->setNombreCl('Ana');

        $documentos = $this->createMock(DocumentoRepository::class);
        $documentos->method('find')->with(27)->willReturn($presupuesto);
        $clientes = $this->createMock(ClientesRepository::class);
        $clientes->method('find')->with(9)->willReturn($cliente);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        (new DocumentoCabeceraService($documentos, $clientes, $em))->guardarCabecera(27, [
            'clienteId' => 9,
        ]);

        self::assertSame($cliente, $presupuesto->getCliente());
        self::assertSame($cliente, $proyecto->getCliente());
    }

    public function testActualizaLosDatosDelClienteSinCambiarElProyecto(): void
    {
        $proyecto = (new Proyecto())->setNombre('Reforma calle Uría');
        $cliente = (new Clientes())
            ->setNombreCl('Ana')
            ->setTelefono1Cl('600000000');
        $presupuesto = (new Documento())
            ->setTipoDocumento('presupuesto')
            ->setProyecto($proyecto)
            ->setCliente($cliente);

        $documentos = $this->createMock(DocumentoRepository::class);
        $documentos->method('find')->with(28)->willReturn($presupuesto);
        $clientes = $this->createMock(ClientesRepository::class);
        $clientes->method('find')->with(9)->willReturn($cliente);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        (new DocumentoCabeceraService($documentos, $clientes, $em))->guardarCabecera(28, [
            'clienteId' => 9,
            'cliente' => [
                'nombre' => 'Ana María',
                'apellidos' => 'García',
                'telefono1' => '611 222 333',
                'telefono2' => '',
                'direccion' => 'Calle Uría 10',
                'ciudad' => 'Oviedo',
                'email' => 'ana@example.com',
            ],
        ]);

        self::assertSame($proyecto, $presupuesto->getProyecto());
        self::assertSame('Ana María', $cliente->getNombreCl());
        self::assertSame('García', $cliente->getApellidosCl());
        self::assertSame('611 222 333', $cliente->getTelefono1Cl());
        self::assertNull($cliente->getTelefono2Cl());
        self::assertSame('Calle Uría 10', $cliente->getDireccionCl());
        self::assertSame('Oviedo', $cliente->getCiudadCl());
        self::assertSame('ana@example.com', $cliente->getEmailCl());
    }

    public function testCreaUnClienteNuevoYLoAsignaAlPresupuestoYAlProyecto(): void
    {
        $proyecto = (new Proyecto())->setNombre('Reforma sin cliente');
        $presupuesto = (new Documento())
            ->setTipoDocumento('presupuesto')
            ->setProyecto($proyecto);

        $documentos = $this->createMock(DocumentoRepository::class);
        $documentos->method('find')->with(29)->willReturn($presupuesto);
        $clientes = $this->createMock(ClientesRepository::class);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with(self::isInstanceOf(Clientes::class));
        $em->expects(self::once())->method('flush');

        (new DocumentoCabeceraService($documentos, $clientes, $em))->guardarCabecera(29, [
            'modoCliente' => 'nuevo',
            'nuevoCliente' => [
                'nombre' => 'Lucía',
                'apellidos' => 'Fernández',
                'telefono1' => '699 111 222',
                'direccion' => 'Calle Instituto 4',
                'ciudad' => 'Gijón',
                'email' => 'lucia@example.com',
            ],
        ]);

        $clienteCreado = $presupuesto->getCliente();
        self::assertInstanceOf(Clientes::class, $clienteCreado);
        self::assertSame('Lucía', $clienteCreado->getNombreCl());
        self::assertSame('699 111 222', $clienteCreado->getTelefono1Cl());
        self::assertSame($clienteCreado, $proyecto->getCliente());
    }
}
