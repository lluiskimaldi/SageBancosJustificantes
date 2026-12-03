<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\SageModel;

use FacturaScripts\Plugins\SageCore\Lib\Db\SageDb;

/**
 * Las cuentas bancarias de la empresa en Sage (tabla BancosConta): de cada
 * cuenta contable de banco, su IBAN. Solo SELECT.
 */
class BancosConta
{
    /**
     * @return array<string, string> CodigoCuenta → IBAN, de las cuentas que empiezan por $prefijo
     */
    public static function ibanes(int $empresa, string $prefijo = '57', ?SageDb $db = null): array
    {
        $filas = ($db ?? new SageDb())->fetchAll(
            'SELECT CodigoCuenta, IBAN FROM BancosConta WHERE CodigoEmpresa = ? AND CodigoCuenta LIKE ? ORDER BY CodigoCuenta',
            [$empresa, preg_replace('/\D/', '', $prefijo) . '%']
        );
        $ibanes = [];
        foreach ($filas as $f) {
            $cuenta = trim((string) $f->CodigoCuenta);
            $iban = strtoupper((string) preg_replace('/\s+/', '', (string) $f->IBAN));
            // Una cuenta contable puede repetirse con IBAN vacío: manda la que lo tiene.
            if ($cuenta !== '' && ($iban !== '' || !isset($ibanes[$cuenta]))) {
                $ibanes[$cuenta] = $iban;
            }
        }
        return $ibanes;
    }
}
