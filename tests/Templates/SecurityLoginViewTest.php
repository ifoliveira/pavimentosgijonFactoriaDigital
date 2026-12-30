<?php

namespace App\Tests\Templates;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Twig\Environment;

final class SecurityLoginViewTest extends KernelTestCase
{
    public function testMuestraAvisoCuandoElUsuarioNoExiste(): void
    {
        $html = $this->renderLogin(new CustomUserMessageAuthenticationException('Usuario no encontrado.'));

        self::assertStringContainsString('Usuario no encontrado.', $html);
        self::assertStringContainsString('role="alert"', $html);
    }

    public function testMuestraAvisoCuandoLaContrasenaNoEsCorrecta(): void
    {
        $html = $this->renderLogin(new BadCredentialsException());

        self::assertStringContainsString('La contraseña no es correcta.', $html);
        self::assertStringNotContainsString('Recover Password', $html);
        self::assertStringNotContainsString('>Reset<', $html);
    }

    private function renderLogin(object $error): string
    {
        self::bootKernel();

        $request = Request::create('/login');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = self::getContainer()->get(RequestStack::class);
        $requestStack->push($request);

        try {
            return self::getContainer()->get(Environment::class)->render('security/login.html.twig', [
                'last_username' => 'usuario-prueba',
                'error' => $error,
            ]);
        } finally {
            $requestStack->pop();
        }
    }
}
