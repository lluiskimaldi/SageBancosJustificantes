<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Test;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Clasificacion;
use PHPUnit\Framework\TestCase;

class ClasificacionTest extends TestCase
{
    private static function ops(int $n, string $paginas = '1'): array
    {
        return array_fill(0, $n, ['paginas' => $paginas]);
    }

    public function testLoQueDiceElModeloManda(): void
    {
        $this->assertSame(Clasificacion::EXTRACTO, Clasificacion::de(['clase_documento' => 'extracto', 'operaciones' => self::ops(1)], 1));
    }

    public function testUnJustificantePorPagina(): void
    {
        $this->assertSame(Clasificacion::JUSTIFICANTE, Clasificacion::de(['clase_documento' => 'justificante', 'operaciones' => self::ops(1)], 1));
        $this->assertSame(Clasificacion::JUSTIFICANTE, Clasificacion::de(['operaciones' => self::ops(10)], 10));
        // Dos en una página: un justificante de media hoja también existe.
        $this->assertSame(Clasificacion::JUSTIFICANTE, Clasificacion::de(['operaciones' => self::ops(2)], 1));
    }

    public function testMuchasOperacionesPorPaginaEsUnExtractoAunqueElModeloNoLoDiga(): void
    {
        // El caso real: 82 operaciones en 6 páginas.
        $this->assertSame(Clasificacion::EXTRACTO, Clasificacion::de(['clase_documento' => 'justificante', 'operaciones' => self::ops(82)], 6));
    }

    public function testSinPaginasSeDeducenDeLasOperaciones(): void
    {
        $ops = array_merge(self::ops(5, '1'), self::ops(5, '2-3'));
        $this->assertSame(3, Clasificacion::paginasDe(['operaciones' => $ops]));
        $this->assertSame(Clasificacion::EXTRACTO, Clasificacion::de(['operaciones' => $ops]));
        $this->assertSame(Clasificacion::JUSTIFICANTE, Clasificacion::de(['operaciones' => self::ops(3, '1-2')]));
    }
}
