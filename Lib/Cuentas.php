<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

/**
 * De la cuenta que dice el justificante (IBAN entero, enmascarado, o solo las
 * cuatro últimas cifras) a la cuenta contable del banco en Sage. Puro: recibe
 * el mapa CodigoCuenta → IBAN de BancosConta.
 *
 * Solo devuelve una cuenta si no hay duda; con dos cuentas que acaban igual,
 * nada (y el casador busca en todas).
 */
class Cuentas
{
    /**
     * @param array<string, string> $ibanes CodigoCuenta → IBAN (de BancosConta)
     */
    public static function resuelve(string $iban, string $ultimos, array $ibanes): string
    {
        $iban = self::limpia($iban);
        $ultimos = self::limpia($ultimos);

        // IBAN entero: igualdad exacta.
        if ($iban !== '' && strpos($iban, '*') === false) {
            foreach ($ibanes as $cuenta => $suyo) {
                if (self::limpia($suyo) === $iban) {
                    return (string) $cuenta;
                }
            }
        }

        // Enmascarado (ES12****1234) o solo las últimas cifras: las cifras del final.
        $cola = $ultimos;
        if ($cola === '' && $iban !== '' && preg_match('/(\d{4,})$/', $iban, $m)) {
            $cola = $m[1];
        }
        if (strlen($cola) < 4) {
            return '';
        }
        $prefijo = ($iban !== '' && preg_match('/^([A-Z]{2}\d{2})/', $iban, $m)) ? $m[1] : '';

        $encontradas = [];
        foreach ($ibanes as $cuenta => $suyo) {
            $suyo = self::limpia($suyo);
            if ($suyo === '' || substr($suyo, -strlen($cola)) !== $cola) {
                continue;
            }
            if ($prefijo !== '' && strpos($suyo, $prefijo) !== 0) {
                continue;
            }
            $encontradas[] = (string) $cuenta;
        }
        return count($encontradas) === 1 ? $encontradas[0] : '';
    }

    public static function limpia(string $iban): string
    {
        return strtoupper((string) preg_replace('/[\s\-\.]+/', '', $iban));
    }

    /** IBAN con solo las 4 últimas cifras a la vista, para pantallas. */
    public static function enmascara(string $iban): string
    {
        $iban = self::limpia($iban);
        if (strlen($iban) <= 8) {
            return $iban;
        }
        return substr($iban, 0, 4) . ' **** ' . substr($iban, -4);
    }
}
