<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Test;

use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\Aviso;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\ExtractCatalog\JustificanteBancario;
use PHPUnit\Framework\TestCase;

class JustificanteBancarioTest extends TestCase
{
    public function testEsquemaEstricto(): void
    {
        // OpenAI en modo estricto: cada objeto cierra additionalProperties y
        // declara required con todas sus propiedades.
        $this->assertSame([], self::problemas((new JustificanteBancario())->esquema(), '$'));
    }

    public function testValidaOperacionCorrecta(): void
    {
        $avisos = (new JustificanteBancario())->valida(self::datos([self::operacion()]));
        $codigos = array_map(function (Aviso $a) {
            return $a->toArray()['codigo'] ?? '';
        }, $avisos);
        $this->assertNotContains('sin_operaciones', $codigos);
        $this->assertNotContains('operacion_sin_importe', $codigos);
        $this->assertNotContains('operacion_iban_invalido', $codigos);
    }

    public function testValidaAvisos(): void
    {
        $op = self::operacion([
            'importe' => 0,
            'sentido' => '',
            'cuenta_iban' => 'ES0012345678901234567890',
            'detalle' => [['nombre' => 'A', 'referencia' => '1', 'importe' => 10]],
        ]);
        $codigos = array_map(function (Aviso $a) {
            return $a->toArray()['codigo'] ?? '';
        }, (new JustificanteBancario())->valida(self::datos([$op])));

        $this->assertContains('operacion_sin_importe', $codigos);
        $this->assertContains('operacion_sin_sentido', $codigos);
        $this->assertContains('operacion_iban_invalido', $codigos);
        $this->assertContains('operacion_detalle_descuadrado', $codigos);

        $sin = (new JustificanteBancario())->valida(self::datos([]));
        $this->assertTrue($sin[count($sin) - 1]->esBloqueante());
    }

    public function testIbanEnmascaradoNoSeValida(): void
    {
        $op = self::operacion(['cuenta_iban' => 'ES79****6789']);
        $codigos = array_map(function (Aviso $a) {
            return $a->toArray()['codigo'] ?? '';
        }, (new JustificanteBancario())->valida(self::datos([$op])));
        $this->assertNotContains('operacion_iban_invalido', $codigos);
    }

    private static function operacion(array $cambios = []): array
    {
        return array_merge([
            'tipo' => 'transferencia_emitida',
            'fecha_operacion' => date('Y-m-d'),
            'fecha_valor' => date('Y-m-d'),
            'importe' => 217.80,
            'divisa' => 'EUR',
            'sentido' => 'cargo',
            'cuenta_iban' => 'ES7921000813610123456789',
            'cuenta_ultimos' => '6789',
            'contraparte' => ['nombre' => 'Proveedor SL', 'nif' => '', 'iban' => '', 'bic' => ''],
            'concepto' => 'Factura 2531',
            'referencia' => '',
            'comisiones' => 0,
            'detalle' => [],
            'paginas' => '1',
        ], $cambios);
    }

    private static function datos(array $operaciones): array
    {
        return [
            'tipo_aparente' => JustificanteBancario::CLAVE,
            'numero_documento' => '',
            'fecha' => date('Y-m-d'),
            'fecha_vencimiento' => '',
            'emisor' => ['nombre' => 'Banco', 'nif' => '', 'codigo_pais' => 'ES', 'direccion' => '', 'codigo_postal' => '', 'municipio' => '', 'provincia' => '', 'iban' => '', 'telefono' => '', 'email' => ''],
            'receptor' => ['nombre' => 'Nosotros', 'nif' => '', 'codigo_pais' => 'ES', 'direccion' => '', 'codigo_postal' => '', 'municipio' => '', 'provincia' => '', 'iban' => '', 'telefono' => '', 'email' => ''],
            'divisa' => 'EUR',
            'total' => 217.80,
            'tipo_cambio' => 0,
            'idioma' => 'es',
            'confianza' => 0.9,
            'observaciones' => '',
            'banco' => 'Banco',
            'operaciones' => $operaciones,
        ];
    }

    /** @return string[] */
    private static function problemas(array $s, string $ruta): array
    {
        $p = [];
        if (($s['type'] ?? '') === 'object') {
            $props = array_keys($s['properties'] ?? []);
            if (($s['additionalProperties'] ?? null) !== false) {
                $p[] = $ruta . ': additionalProperties';
            }
            $req = $s['required'] ?? [];
            sort($props);
            sort($req);
            if ($props !== $req) {
                $p[] = $ruta . ': required';
            }
            foreach ($s['properties'] ?? [] as $k => $sub) {
                $p = array_merge($p, self::problemas($sub, $ruta . '.' . $k));
            }
        }
        if (($s['type'] ?? '') === 'array' && isset($s['items'])) {
            $p = array_merge($p, self::problemas($s['items'], $ruta . '[]'));
        }
        return $p;
    }
}
