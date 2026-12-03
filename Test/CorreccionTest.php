<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Test;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Correccion;
use PHPUnit\Framework\TestCase;

class CorreccionTest extends TestCase
{
    private const ACTUAL = ['fecha' => '2026-11-27', 'importe' => 1250.5, 'sentido' => 'cargo', 'cuenta' => '572000000001'];

    public function testTodoCorregido(): void
    {
        $this->assertSame(
            ['fecha' => '2026-11-28', 'importe' => 99.99, 'sentido' => 'abono', 'cuenta' => '572000000004'],
            Correccion::valores(self::ACTUAL, ['fecha' => '2026-11-28', 'importe' => '99,99', 'sentido' => 'abono', 'codigocuenta' => '572000000004'])
        );
    }

    public function testLoQueNoValeDejaLoQueHabia(): void
    {
        $r = Correccion::valores(self::ACTUAL, ['fecha' => '28-11-2026', 'importe' => '-3', 'sentido' => 'debe', 'codigocuenta' => '572000000001']);
        $this->assertSame(self::ACTUAL, $r);
    }

    public function testCuentaVaciaEsTodasLasDelBanco(): void
    {
        $r = Correccion::valores(self::ACTUAL, ['fecha' => '2026-11-27', 'importe' => '1250.50', 'sentido' => 'cargo', 'codigocuenta' => '']);
        $this->assertNull($r['cuenta']);
        $this->assertSame(1250.5, $r['importe']);
    }

    public function testCuentaQueNoEsNumeroNoEntra(): void
    {
        $r = Correccion::valores(self::ACTUAL, ['codigocuenta' => "572' OR 1=1"]);
        $this->assertNull($r['cuenta']);
        $this->assertSame('2026-11-27', $r['fecha']);
    }
}
