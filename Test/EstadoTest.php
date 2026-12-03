<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Test;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Estado;
use PHPUnit\Framework\TestCase;

class EstadoTest extends TestCase
{
    public function testTransiciones(): void
    {
        $this->assertTrue(Estado::puede(Estado::SUBIDO, Estado::PENDIENTE));
        $this->assertTrue(Estado::puede(Estado::PENDIENTE, Estado::ENLAZADO));
        $this->assertTrue(Estado::puede(Estado::ENLAZADO, Estado::PENDIENTE));
        $this->assertTrue(Estado::puede(Estado::BORRADO, Estado::SUBIDO));
        $this->assertFalse(Estado::puede(Estado::ENLAZADO, Estado::BORRADO));
        $this->assertFalse(Estado::puede(Estado::BORRADO, Estado::ENLAZADO));
    }

    public function testDerivado(): void
    {
        $this->assertSame(Estado::PENDIENTE, Estado::derivado([]));
        $this->assertSame(Estado::PENDIENTE, Estado::derivado([Estado::OP_ENLAZADA, Estado::OP_PENDIENTE]));
        $this->assertSame(Estado::ENLAZADO, Estado::derivado([Estado::OP_ENLAZADA, Estado::OP_DESCARTADA]));
        $this->assertSame(Estado::PENDIENTE, Estado::derivado([Estado::OP_DESCARTADA]));
    }
}
