
<?php

use PHPUnit\Framework\TestCase;

final class PruebaUnitTests extends TestCase
{
    public function testCalcularTotalDeProductos(): void
    {
        $precio = 10000;
        $cantidad = 3;

        $total = $precio * $cantidad;

        $this->assertSame(30000, $total);
    }

    public function testRechazarCantidadCero(): void
    {
        $cantidad = 0;

        $this->assertFalse($cantidad > 0);
    }
}
