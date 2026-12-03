<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\ExtractCatalog\JustificanteBancario;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Evento;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Operacion;

/**
 * La corrección a mano de lo leído en una operación pendiente: fecha, importe,
 * sentido y cuenta del banco, que son lo que manda para buscar en Sage.
 */
class Correccion
{
    /**
     * Lo que queda después de corregir. Pura: un valor que no vale deja el que
     * había, salvo la cuenta, que vacía significa «todas las del banco».
     *
     * @param array{fecha: string, importe: float, sentido: string, cuenta: ?string} $actual
     * @param array<string, mixed> $entrada fecha (Y-m-d), importe, sentido, codigocuenta, tal como llegan del formulario
     * @return array{fecha: string, importe: float, sentido: string, cuenta: ?string}
     */
    public static function valores(array $actual, array $entrada): array
    {
        $nuevo = $actual;

        $fecha = (string) ($entrada['fecha'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            $nuevo['fecha'] = $fecha;
        }
        $importe = (float) str_replace(',', '.', (string) ($entrada['importe'] ?? '0'));
        if ($importe > 0) {
            $nuevo['importe'] = round($importe, 2);
        }
        $sentido = (string) ($entrada['sentido'] ?? '');
        if (in_array($sentido, [JustificanteBancario::CARGO, JustificanteBancario::ABONO], true)) {
            $nuevo['sentido'] = $sentido;
        }
        $cuenta = (string) ($entrada['codigocuenta'] ?? '');
        $nuevo['cuenta'] = ctype_digit($cuenta) ? $cuenta : null;

        return $nuevo;
    }

    /**
     * Guarda la corrección y deja el evento si algo ha cambiado. Una operación
     * enlazada no se corrige: primero se desenlaza.
     *
     * @param array<string, mixed> $entrada como en valores()
     */
    public static function aplica(Operacion $o, array $entrada, string $nick): bool
    {
        if ($o->esEnlazada()) {
            return false;
        }
        $antes = [
            'fecha' => $o->fechaIso(),
            'importe' => (float) $o->importe,
            'sentido' => (string) $o->sentido,
            'cuenta' => empty($o->codigocuenta) ? null : (string) $o->codigocuenta,
        ];
        $despues = self::valores($antes, $entrada);

        $o->fecha = $despues['fecha'] !== '' ? $despues['fecha'] : $o->fecha;
        $o->importe = $despues['importe'];
        $o->sentido = $despues['sentido'];
        $o->codigocuenta = $despues['cuenta'];
        if (!$o->save()) {
            return false;
        }

        $j = $antes != $despues ? $o->justificante() : null;
        if ($j !== null) {
            $j->evento(Evento::CORRECCION, $nick, ['antes' => $antes, 'despues' => $despues], '', '', (int) $o->id);
        }
        return true;
    }
}
