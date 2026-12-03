<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Test;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\LimitesSubida;
use PHPUnit\Framework\TestCase;

class LimitesSubidaTest extends TestCase
{
    public function testBytes(): void
    {
        $this->assertSame(40 * 1024 * 1024, LimitesSubida::bytes('40M'));
        $this->assertSame(1024 * 1024 * 1024, LimitesSubida::bytes('1g'));
        $this->assertSame(512 * 1024, LimitesSubida::bytes('512K'));
        $this->assertSame(2048, LimitesSubida::bytes('2048'));
        $this->assertSame(0, LimitesSubida::bytes(''));
    }

    public function testElMasPequenoDeFicheroYLectura(): void
    {
        $l = LimitesSubida::calcula('20', '99M', '99M', 20 * 1024 * 1024);
        $this->assertSame(20, $l['ficheros']);
        $this->assertSame(20 * 1024 * 1024, $l['bytesFichero']);
        $this->assertSame(99 * 1024 * 1024, $l['bytesTotal']);

        $this->assertSame(8 * 1024 * 1024, LimitesSubida::calcula('20', '8M', '8M', 20 * 1024 * 1024)['bytesFichero']);
    }

    public function testEnvioDescartado(): void
    {
        $this->assertTrue(LimitesSubida::envioDescartado('POST', 100, 99));
        $this->assertFalse(LimitesSubida::envioDescartado('POST', 99, 99));
        $this->assertFalse(LimitesSubida::envioDescartado('GET', 100, 99));
        $this->assertFalse(LimitesSubida::envioDescartado('POST', 100, 0));
    }
}
