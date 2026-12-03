<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Test;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Cuentas;
use PHPUnit\Framework\TestCase;

class CuentasTest extends TestCase
{
    /** IBAN de ejemplo válidos (no son cuentas reales). */
    private const IBANES = [
        '572000000001' => 'ES91 2100 0418 4502 0005 1332',
        '572000000004' => 'ES79 2100 0813 6101 2345 6789',
        '572000000010' => 'ES66 0182 0000 1000 0000 6789',
    ];

    public function testIbanEntero(): void
    {
        $this->assertSame('572000000001', Cuentas::resuelve('ES9121000418450200051332', '', self::IBANES));
        $this->assertSame('', Cuentas::resuelve('ES0000000000000000000000', '', self::IBANES));
    }

    public function testEnmascaradoConFinalUnico(): void
    {
        $this->assertSame('572000000001', Cuentas::resuelve('ES91 **** **** **** 1332', '', self::IBANES));
        $this->assertSame('572000000001', Cuentas::resuelve('', '1332', self::IBANES));
    }

    public function testFinalRepetidoNoResuelve(): void
    {
        $this->assertSame('', Cuentas::resuelve('', '6789', self::IBANES));
        // Con el prefijo del IBAN enmascarado sí se distinguen.
        $this->assertSame('572000000010', Cuentas::resuelve('ES66****6789', '', self::IBANES));
    }

    public function testEnmascara(): void
    {
        $this->assertSame('ES91 **** 1332', Cuentas::enmascara('ES91 2100 0418 4502 0005 1332'));
    }
}
