<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\SageModel;

use FacturaScripts\Plugins\SageCore\Lib\Db\SageDb;

/**
 * Las líneas de asiento de Sage (tabla Movimientos) que hacen falta para
 * casar justificantes: las de las cuentas de banco en un período, las
 * contrapartidas de unos asientos y si unas líneas siguen existiendo.
 *
 * Solo SELECT y solo movimientos normales (TipoMov = 0).
 */
class Movimientos
{
    const COLUMNAS = 'MovPosicion, Ejercicio, Asiento, FechaAsiento, CodigoCuenta, CargoAbono, ImporteAsiento,'
        . ' ImporteDivisa, CodigoDivisa, Comentario, TipoEntrada, OrdenMovimientos';

    /**
     * Las líneas de estas cuentas entre dos fechas. Sin cuentas, las de todas
     * las cuentas que empiezan por $prefijo.
     *
     * @param string[] $cuentas
     * @return array<int, array<string, mixed>> normalizadas para el Casador (sin documento ni contrapartes)
     */
    public static function lineasBanco(int $empresa, array $cuentas, string $desde, string $hasta, string $prefijo = '572', ?SageDb $db = null): array
    {
        $parametros = [$empresa, $desde, $hasta . ' 23:59:59'];
        $cuentas = array_values(array_filter($cuentas, function ($c) {
            return ctype_digit((string) $c);
        }));
        if ($cuentas !== []) {
            $filtro = 'CodigoCuenta IN (' . implode(',', array_fill(0, count($cuentas), '?')) . ')';
            $parametros = array_merge($parametros, $cuentas);
        } else {
            $filtro = 'CodigoCuenta LIKE ?';
            $parametros[] = preg_replace('/\D/', '', $prefijo) . '%';
        }

        $filas = ($db ?? new SageDb())->fetchAll(
            'SELECT ' . self::COLUMNAS . ' FROM Movimientos'
            . ' WHERE CodigoEmpresa = ? AND TipoMov = 0 AND FechaAsiento BETWEEN ? AND ? AND ' . $filtro
            . ' ORDER BY FechaAsiento, Asiento, OrdenMovimientos',
            $parametros
        );
        return array_map([self::class, 'normaliza'], $filas);
    }

    /**
     * Las cuentas de las otras líneas (no de banco) de unos asientos: la
     * contrapartida del pago o del cobro (proveedor, cliente, gasto), con el
     * comentario de la línea, que en los pagos y cobros de Sage es el mismo que
     * el de su línea de banco. Con el orden de la línea dentro del asiento, para
     * cuando el comentario no distingue (Casador::bloque()).
     *
     * @param array<int, array{0: int, 1: int}> $asientos pares [ejercicio, asiento]
     * @return array<string, array<int, array{cuenta: string, comentario: string, orden: int}>> "ejercicio-asiento" → líneas
     */
    public static function contrapartidas(int $empresa, array $asientos, string $prefijoBanco = '57', ?SageDb $db = null): array
    {
        $resultado = [];
        $porEjercicio = [];
        foreach ($asientos as $a) {
            $porEjercicio[(int) $a[0]][(int) $a[1]] = true;
        }
        foreach ($porEjercicio as $ejercicio => $numeros) {
            foreach (array_chunk(array_keys($numeros), 200) as $trozo) {
                $filas = ($db ?? new SageDb())->fetchAll(
                    'SELECT Ejercicio, Asiento, CodigoCuenta, Comentario, OrdenMovimientos FROM Movimientos'
                    . ' WHERE CodigoEmpresa = ? AND Ejercicio = ? AND TipoMov = 0 AND CodigoCuenta NOT LIKE ?'
                    . ' AND Asiento IN (' . implode(',', array_fill(0, count($trozo), '?')) . ')'
                    . ' ORDER BY Asiento, OrdenMovimientos',
                    array_merge([$empresa, $ejercicio, $prefijoBanco . '%'], $trozo)
                );
                foreach ($filas as $f) {
                    $resultado[(int) $f->Ejercicio . '-' . (int) $f->Asiento][] = [
                        'cuenta' => trim((string) $f->CodigoCuenta),
                        'comentario' => trim((string) $f->Comentario),
                        'orden' => (int) $f->OrdenMovimientos,
                    ];
                }
            }
        }
        return $resultado;
    }

    /**
     * Estas líneas tal como están ahora en Sage, las que siguen existiendo: el
     * asiento, la fecha o la cuenta pueden haber cambiado (renumeración,
     * corrección del asiento) sin que cambie el MovPosicion.
     *
     * @param string[] $movposiciones
     * @return array<string, array<string, mixed>> MovPosicion (mayúsculas) → línea normalizada
     */
    public static function porPosicion(int $empresa, array $movposiciones, ?SageDb $db = null): array
    {
        $lineas = [];
        foreach (array_chunk(array_values(array_unique($movposiciones)), 200) as $trozo) {
            $filas = ($db ?? new SageDb())->fetchAll(
                'SELECT ' . self::COLUMNAS . ' FROM Movimientos WHERE CodigoEmpresa = ?'
                . ' AND MovPosicion IN (' . implode(',', array_fill(0, count($trozo), '?')) . ')',
                array_merge([$empresa], $trozo)
            );
            foreach ($filas as $f) {
                $l = self::normaliza($f);
                $lineas[$l['MovPosicion']] = $l;
            }
        }
        return $lineas;
    }

    /** Una fila de Movimientos como la quiere el Casador. */
    public static function normaliza(object $f): array
    {
        return [
            'MovPosicion' => strtoupper(trim((string) $f->MovPosicion, '{} ')),
            'Ejercicio' => (int) $f->Ejercicio,
            'Asiento' => (int) $f->Asiento,
            'Fecha' => substr((string) $f->FechaAsiento, 0, 10),
            'CodigoCuenta' => trim((string) $f->CodigoCuenta),
            'CargoAbono' => strtoupper(trim((string) $f->CargoAbono)),
            'Importe' => (float) $f->ImporteAsiento,
            'ImporteDivisa' => (float) $f->ImporteDivisa,
            'CodigoDivisa' => strtoupper(trim((string) $f->CodigoDivisa)),
            'Comentario' => trim((string) $f->Comentario),
            'TipoEntrada' => trim((string) $f->TipoEntrada),
            'Orden' => (int) $f->OrdenMovimientos,
            'documento' => '',
            'contrapartes' => [],
        ];
    }
}
