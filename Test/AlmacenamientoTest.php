<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Test;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Almacenamiento\AlmacenamientoCarpeta;
use PHPUnit\Framework\TestCase;

class AlmacenamientoTest extends TestCase
{
    const MP = '6BAA425B-1F4F-43EC-AE73-5FD3232F6EFE';

    public function testNombreDelFicheroEsElMovPosicion(): void
    {
        $this->assertSame(self::MP . '.pdf', AlmacenamientoCarpeta::nombre(self::MP, 22, '.pdf'));
        // Con llaves y en minúsculas, como puede venir de Sage.
        $this->assertSame(self::MP . '.jpg', AlmacenamientoCarpeta::nombre('{' . strtolower(self::MP) . '}', 22, '.jpg'));
        // Si ya hay un fichero con ese nombre, el id del justificante lo distingue.
        $this->assertSame(self::MP . '_22.pdf', AlmacenamientoCarpeta::nombre(self::MP, 22, '.pdf', true));
        // Sin MovPosicion, el id.
        $this->assertSame('justificante_7.pdf', AlmacenamientoCarpeta::nombre('', 7, '.pdf'));
    }
}
