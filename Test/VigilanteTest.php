<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Test;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Vigilante;
use PHPUnit\Framework\TestCase;

class VigilanteTest extends TestCase
{
    private const GUARDADO = ['ejercicio' => 2026, 'asiento' => 13141, 'fecha' => '2026-09-30', 'cuenta' => '572000000001'];

    private static function sage(array $cambios = []): array
    {
        return array_merge([
            'Ejercicio' => 2026,
            'Asiento' => 13141,
            'Fecha' => '2026-09-30',
            'CodigoCuenta' => '572000000001',
        ], $cambios);
    }

    public function testSinCambios(): void
    {
        $this->assertSame([], Vigilante::diferencias(self::GUARDADO, self::sage()));
    }

    public function testRenumeracion(): void
    {
        $this->assertSame(['asiento' => '13141 → 12987'], Vigilante::diferencias(self::GUARDADO, self::sage(['Asiento' => 12987])));
    }

    public function testFrenoPorVolumen(): void
    {
        // Pocas líneas: nunca frena (3 de 10 pueden ser asientos rehechos).
        $this->assertFalse(Vigilante::demasiadasPerdidas(10, 10));
        $this->assertFalse(Vigilante::demasiadasPerdidas(19, 19));
        // A partir de 20, hasta el 20 % pasa; más, no.
        $this->assertFalse(Vigilante::demasiadasPerdidas(20, 4));
        $this->assertTrue(Vigilante::demasiadasPerdidas(20, 5));
        $this->assertFalse(Vigilante::demasiadasPerdidas(500, 100));
        $this->assertTrue(Vigilante::demasiadasPerdidas(500, 101));
        $this->assertFalse(Vigilante::demasiadasPerdidas(0, 0));
    }

    public function testFechaYCuenta(): void
    {
        $c = Vigilante::diferencias(self::GUARDADO, self::sage(['Fecha' => '2026-10-01', 'CodigoCuenta' => '572000000004']));
        $this->assertSame(['fecha' => '2026-09-30 → 2026-10-01', 'cuenta' => '572000000001 → 572000000004'], $c);
    }
}
