<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Plugins\SageBancosJustificantes\Lib\ExtractCatalog\JustificanteBancario;

/**
 * ¿El documento leído es de verdad un justificante? Un extracto o detalle de
 * movimientos de la cuenta lista decenas de operaciones con su saldo, pero no
 * es el comprobante de ninguna: no tiene validez y no se enlaza.
 *
 * Dos pistas, y basta una:
 *   - lo que dice el modelo (`clase_documento`);
 *   - una que no depende de él: un justificante ocupa como mínimo media
 *     página; con más de OPERACIONES_POR_PAGINA operaciones por página, es un
 *     listado.
 *
 * Puro: recibe los datos de la extracción y las páginas del fichero.
 */
class Clasificacion
{
    const OPERACIONES_POR_PAGINA = 2;

    const JUSTIFICANTE = 'justificante';
    const EXTRACTO = 'extracto';

    /**
     * @param array<string, mixed> $datos datos de la extracción
     * @param int $paginas páginas del fichero; 0 = se deducen de las operaciones
     * @return string JUSTIFICANTE o EXTRACTO
     */
    public static function de(array $datos, int $paginas = 0): string
    {
        if ((string) ($datos['clase_documento'] ?? '') === JustificanteBancario::CLASE_EXTRACTO) {
            return self::EXTRACTO;
        }
        $ops = is_array($datos['operaciones'] ?? null) ? count($datos['operaciones']) : 0;
        $paginas = $paginas > 0 ? $paginas : self::paginasDe($datos);
        if ($ops > self::OPERACIONES_POR_PAGINA * max(1, $paginas)) {
            return self::EXTRACTO;
        }
        return self::JUSTIFICANTE;
    }

    /** La página más alta citada por las operaciones («2-3» → 3), o 1. */
    public static function paginasDe(array $datos): int
    {
        $max = 1;
        foreach (is_array($datos['operaciones'] ?? null) ? $datos['operaciones'] : [] as $op) {
            if (preg_match_all('/\d+/', (string) ($op['paginas'] ?? ''), $m)) {
                $max = max($max, ...array_map('intval', $m[0]));
            }
        }
        return $max;
    }
}
