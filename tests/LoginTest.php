
<?php

use PHPUnit\Framework\TestCase;

class LoginTest extends TestCase
{
    public function testCorreoValido(): void
    {
        $correo = "cliente@sabora.com";

        $this->assertNotEmpty($correo);
        $this->assertMatchesRegularExpression(
            '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
            $correo
        );
    }

    public function testCorreoInvalido(): void
    {
        $correo = "cliente-sin-correo";

        $this->assertDoesNotMatchRegularExpression(
            '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
            $correo
        );
    }
}
