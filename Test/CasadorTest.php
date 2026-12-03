<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Test;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Casador;
use PHPUnit\Framework\TestCase;

/**
 * Los casos salen de asientos reales de una copia de Sage (importes y
 * comentarios tal cual; los GUID son inventados).
 */
class CasadorTest extends TestCase
{
    private static function linea(string $mp, int $asiento, string $fecha, string $da, float $importe, string $comentario = '', string $cuenta = '572000000004', array $extra = []): array
    {
        return array_merge([
            'MovPosicion' => $mp,
            'Ejercicio' => 2026,
            'Asiento' => $asiento,
            'Fecha' => $fecha,
            'CodigoCuenta' => $cuenta,
            'CargoAbono' => $da,
            'Importe' => $importe,
            'ImporteDivisa' => 0,
            'CodigoDivisa' => '',
            'Comentario' => $comentario,
            'TipoEntrada' => 'PP',
            'documento' => '',
            'contrapartes' => [],
        ], $extra);
    }

    private static function op(string $fecha, float $importe, string $sentido = 'cargo', string $contraparte = ''): array
    {
        return ['fecha' => $fecha, 'importe' => $importe, 'sentido' => $sentido, 'divisa' => 'EUR', 'contraparte' => $contraparte];
    }

    public function testUnaLineaSolaMismoDia(): void
    {
        $lineas = [
            self::linea('A1', 14746, '2026-10-30', 'H', 217.80, 'Pago Prov. 900498 Fra.  2531'),
            self::linea('A2', 14746, '2026-10-30', 'H', 46.59, 'Pago Prov. 000319 Fra.  2581'),
            self::linea('A3', 14746, '2026-10-30', 'H', 456.50, 'Pago Prov. 000488 Fra.  2537'),
        ];
        $c = Casador::candidatos(self::op('2026-10-30', 217.80), $lineas);

        $this->assertCount(1, $c);
        $this->assertSame(Casador::LINEA, $c[0]['tipo']);
        $this->assertSame(['A1'], $c[0]['movposiciones']);
        $this->assertSame(100, $c[0]['puntuacion']);

        $d = Casador::decide($c);
        $this->assertSame(Casador::UNICO, $d['decision']);
        $this->assertTrue($d['automatico']);
    }

    public function testTransferenciaQuePagaDosFacturasEsElAsientoEntero(): void
    {
        // Asiento 14600: un solo cargo del banco de 48.364,82 por dos facturas.
        $lineas = [
            self::linea('B1', 14600, '2026-10-28', 'H', 551.25, 'Pago Prov. 000113 Fra.  0'),
            self::linea('B2', 14600, '2026-10-28', 'H', 47813.57, 'Pago Prov. 000113 Fra.  2329'),
        ];
        $c = Casador::candidatos(self::op('2026-10-28', 48364.82), $lineas);

        $this->assertCount(1, $c);
        $this->assertSame(Casador::ASIENTO, $c[0]['tipo']);
        $this->assertSame(['B1', 'B2'], $c[0]['movposiciones']);
        $this->assertSame(2, $c[0]['lineas']);
    }

    public function testAsientoQueMezclaProveedoresCasaPorTercero(): void
    {
        $lineas = [
            self::linea('C1', 500, '2026-10-20', 'H', 100.00, 'Pago Prov. 000111 Fra.  1'),
            self::linea('C2', 500, '2026-10-20', 'H', 200.00, 'Pago Prov. 000111 Fra.  2'),
            self::linea('C3', 500, '2026-10-20', 'H', 999.00, 'Pago Prov. 000222 Fra.  3'),
        ];
        $c = Casador::candidatos(self::op('2026-10-20', 300.00), $lineas);

        $this->assertCount(1, $c);
        $this->assertSame(Casador::TERCERO, $c[0]['tipo']);
        $this->assertSame(['C1', 'C2'], $c[0]['movposiciones']);
    }

    public function testElSentidoCuenta(): void
    {
        $lineas = [self::linea('D1', 14744, '2026-10-30', 'D', 2479.35, 'Cobro Efectos')];

        $this->assertSame([], Casador::candidatos(self::op('2026-10-30', 2479.35, 'cargo'), $lineas));
        $this->assertCount(1, Casador::candidatos(self::op('2026-10-30', 2479.35, 'abono'), $lineas));
    }

    public function testDebeNegativoEsUnCargo(): void
    {
        // Sage guarda algunos cobros devueltos como debe con importe negativo.
        $lineas = [self::linea('E1', 14594, '2026-10-28', 'D', -1753.64, 'Cobro Efectos')];

        $this->assertCount(1, Casador::candidatos(self::op('2026-10-28', 1753.64, 'cargo'), $lineas));
    }

    public function testLaFechaPuntuaYLaContraparteDesempata(): void
    {
        $lineas = [
            self::linea('F1', 1, '2026-10-01', 'H', 79.85, 'Pago Prov. 000500 Fra.  9', '572000000004', ['contrapartes' => ['Equifax Iberica, S.L.']]),
            self::linea('F2', 2, '2026-10-01', 'H', 79.85, 'Pago Prov. 000600 Fra.  7', '572000000004', ['contrapartes' => ['Otro Proveedor SA']]),
        ];
        $c = Casador::candidatos(self::op('2026-10-01', 79.85, 'cargo', 'EQUIFAX IBERICA S.L.'), $lineas);

        $this->assertCount(2, $c);
        $this->assertSame(['F1'], $c[0]['movposiciones']);
        $this->assertTrue($c[0]['coincide_contraparte']);
        $this->assertSame(120, $c[0]['puntuacion']);
        $this->assertSame(Casador::UNICO, Casador::decide($c)['decision']);
    }

    public function testDosIgualesSinPistaSonVarios(): void
    {
        $lineas = [
            self::linea('G1', 1, '2026-10-01', 'H', 50.00),
            self::linea('G2', 2, '2026-10-01', 'H', 50.00),
        ];
        $c = Casador::candidatos(self::op('2026-10-01', 50.00), $lineas);

        $this->assertCount(2, $c);
        $d = Casador::decide($c);
        $this->assertSame(Casador::VARIOS, $d['decision']);
        $this->assertFalse($d['automatico']);
    }

    public function testDosDiasDeDiferenciaNoEsAutomatico(): void
    {
        $c = Casador::candidatos(self::op('2026-10-01', 50.00), [self::linea('H1', 1, '2026-10-03', 'H', 50.00)]);

        $this->assertSame(80, $c[0]['puntuacion']);
        $d = Casador::decide($c, 1);
        $this->assertSame(Casador::UNICO, $d['decision']);
        $this->assertFalse($d['automatico']);
    }

    public function testLineaYaEnlazadaNoEsCandidataYConDocumentoAjenoNoEsAutomatica(): void
    {
        $enlazada = [self::linea('I1', 1, '2026-10-01', 'H', 50.00, '', '572000000004', ['documento' => Casador::DOC_ENLAZADA])];
        $this->assertSame([], Casador::candidatos(self::op('2026-10-01', 50.00), $enlazada));

        $ajena = [self::linea('I2', 1, '2026-10-01', 'H', 50.00, '', '572000000004', ['documento' => Casador::DOC_AJENO])];
        $c = Casador::candidatos(self::op('2026-10-01', 50.00), $ajena);
        $this->assertTrue($c[0]['ocupada']);
        $this->assertFalse(Casador::decide($c)['automatico']);
    }

    public function testUnGrupoConUnaLineaEnlazadaNoEsCandidato(): void
    {
        $lineas = [
            self::linea('J1', 7, '2026-10-01', 'H', 10.00, '', '572000000004', ['documento' => Casador::DOC_ENLAZADA]),
            self::linea('J2', 7, '2026-10-01', 'H', 20.00),
        ];
        $this->assertSame([], Casador::candidatos(self::op('2026-10-01', 30.00), $lineas));
    }

    public function testOtraDivisaUsaElImporteEnDivisa(): void
    {
        $lineas = [
            self::linea('K1', 1, '2026-10-01', 'H', 920.00, '', '572000000003', ['CodigoDivisa' => 'USD', 'ImporteDivisa' => 1000.00]),
            self::linea('K2', 2, '2026-10-01', 'H', 1000.00, '', '572000000004'),
        ];
        $op = self::op('2026-10-01', 1000.00);
        $op['divisa'] = 'USD';
        $c = Casador::candidatos($op, $lineas);

        $this->assertCount(1, $c);
        $this->assertSame(['K1'], $c[0]['movposiciones']);
    }

    public function testSinFechaOImporteNoHayCandidatos(): void
    {
        $lineas = [self::linea('L1', 1, '2026-10-01', 'H', 50.00)];
        $this->assertSame([], Casador::candidatos(self::op('', 50.00), $lineas));
        $this->assertSame([], Casador::candidatos(self::op('2026-10-01', 0), $lineas));
    }

    public function testPalabrasQuitaFormasJuridicasYAcentos(): void
    {
        $this->assertSame(['EVOLIS', 'CARD', 'PRINTER'], Casador::palabras('Evolis Card Printer S.A.S.'));
        $this->assertSame(['SBS', 'PAPERERIA'], Casador::palabras('SBS Paperería, S.L.'));
        $this->assertTrue(Casador::coincideNombre('Paperería SL', ['SBS PAPERERIA, S.L.']));
        $this->assertFalse(Casador::coincideNombre('Transferencia SEPA', ['Pago Prov. 000113 Fra. 2329']));
    }

    public function testTercero(): void
    {
        $this->assertSame('000113', Casador::tercero('Pago Prov. 000113 Fra.  2329'));
        $this->assertSame('', Casador::tercero('Cobro Efectos'));
    }

    public function testBloqueSeparaLosPagosDeUnAsientoConElMismoComentario(): void
    {
        // Asiento 2026/29: tres pagos de dividendo de 21.191,86, todos con «Pagament dividend s/acta 02/01/2026».
        $c = 'Pagament dividend s/acta 02/01/2026';
        $otras = [
            ['cuenta' => '526000000001', 'comentario' => $c, 'orden' => 1533828],
            ['cuenta' => '475100000000', 'comentario' => $c, 'orden' => 1533829],
            ['cuenta' => '526000000002', 'comentario' => $c, 'orden' => 1533831],
            ['cuenta' => '475100000000', 'comentario' => $c, 'orden' => 1533832],
            ['cuenta' => '526000000003', 'comentario' => $c, 'orden' => 1533834],
            ['cuenta' => '475100000000', 'comentario' => $c, 'orden' => 1533835],
            ['cuenta' => '526000000004', 'comentario' => $c, 'orden' => 1533837],
        ];
        $banco = [1533830, 1533833, 1533836];

        $this->assertSame(['526000000001', '475100000000'], array_column(Casador::bloque($otras, $banco, 1533830), 'cuenta'));
        $this->assertSame(['526000000002', '475100000000'], array_column(Casador::bloque($otras, $banco, 1533833), 'cuenta'));
        $this->assertSame(['526000000003', '475100000000'], array_column(Casador::bloque($otras, $banco, 1533836), 'cuenta'));
    }

    public function testManualJuntaLineasDeAsientosDistintos(): void
    {
        // Liquidación de servicios de CaixaBank (37,20): Sage la apunta en dos asientos.
        $lineas = [
            self::linea('B2', 116, '2026-01-01', 'H', 30.00, 'MANTENIMENT', '572000000004', ['Orden' => 2]),
            self::linea('B1', 115, '2026-01-01', 'H', 7.20, 'ADMINISTRACIÓ DIP.', '572000000004', ['Orden' => 1]),
        ];
        $c = Casador::manual(self::op('2026-01-02', 37.20), $lineas);

        $this->assertSame(Casador::MANUAL, $c['tipo']);
        $this->assertSame(['B1', 'B2'], $c['movposiciones']);
        $this->assertSame(['2026/115', '2026/116'], $c['asientos']);
        $this->assertSame(115, $c['detalle']['B1']['asiento']);
        $this->assertSame(30.0, $c['detalle']['B2']['importe']);
        $this->assertEqualsWithDelta(37.20, $c['importe'], 0.001);
        $this->assertTrue($c['cuadra']);
        $this->assertStringStartsWith('M:', $c['clave']);
        $this->assertSame(
            'Asientos 2026/115, 2026/116 · 2 líneas · 572000000004 · 01-01-2026',
            \FacturaScripts\Plugins\SageBancosJustificantes\Lib\Enlazador::resumen($c)
        );

        $this->assertFalse(Casador::manual(self::op('2026-01-02', 40.00), $lineas)['cuadra']);
    }

    public function testManualRechazaVariasCuentasOLineasYaEnlazadas(): void
    {
        $a = self::linea('C1', 1, '2026-01-01', 'H', 10.00);
        $b = self::linea('C2', 2, '2026-01-01', 'H', 10.00, '', '572000000009');
        $this->assertNull(Casador::manual(self::op('2026-01-01', 20.00), [$a, $b]));
        $this->assertNull(Casador::manual(self::op('2026-01-01', 10.00), [array_merge($a, ['documento' => Casador::DOC_ENLAZADA])]));
        $this->assertNull(Casador::manual(self::op('2026-01-01', 10.00), []));
    }

    public function testBloqueSinNadaDelanteMiraDetras(): void
    {
        $otras = [
            ['cuenta' => '400000000001', 'comentario' => '', 'orden' => 2],
            ['cuenta' => '400000000002', 'comentario' => '', 'orden' => 5],
        ];
        $this->assertSame(['400000000001'], array_column(Casador::bloque($otras, [1, 3], 1), 'cuenta'));
    }
}
