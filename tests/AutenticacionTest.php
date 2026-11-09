
<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Autenticacion.php';

class AutenticacionTest extends TestCase
{
    public function testClientePuedeIngresarConRolCliente(): void
    {
        $this->assertTrue(coincideRol('cliente', 'cliente'));
    }

    public function testAdministradorNoPuedeIngresarComoCliente(): void
    {
        $this->assertFalse(coincideRol('cliente', 'administrador'));
    }

    public function testClienteNoPuedeIngresarComoAdministrador(): void
    {
        $this->assertFalse(coincideRol('administrador', 'cliente'));
    }

    public function testComparaRolesSinDistinguirMayusculas(): void
    {
        $this->assertTrue(coincideRol('CLIENTE', 'cliente'));
    }

    public function testIgnoraEspaciosAlrededorDelRol(): void
    {
        $this->assertTrue(coincideRol(' cliente ', 'cliente'));
    }

    public function testRechazaRolesDiferentes(): void
    {
        $this->assertFalse(coincideRol('cajero', 'contador'));
    }
}
