<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\SageModel;

use FacturaScripts\Plugins\SageCore\Lib\Db\SageDb;

/**
 * Los nombres de las cuentas contables de Sage (tabla PlanCuentas). Solo SELECT.
 */
class PlanCuentas
{
    /**
     * @param string[] $cuentas
     * @return array<string, string> CodigoCuenta → nombre
     */
    public static function nombres(int $empresa, array $cuentas, ?SageDb $db = null): array
    {
        $nombres = [];
        $cuentas = array_values(array_unique(array_filter(array_map('trim', $cuentas), 'strlen')));
        foreach (array_chunk($cuentas, 200) as $trozo) {
            $filas = ($db ?? new SageDb())->fetchAll(
                'SELECT CodigoCuenta, Cuenta FROM PlanCuentas WHERE CodigoEmpresa = ?'
                . ' AND CodigoCuenta IN (' . implode(',', array_fill(0, count($trozo), '?')) . ')',
                array_merge([$empresa], $trozo)
            );
            foreach ($filas as $f) {
                $nombres[trim((string) $f->CodigoCuenta)] = trim((string) $f->Cuenta);
            }
        }
        return $nombres;
    }
}
