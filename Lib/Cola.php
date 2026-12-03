<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Justificante;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Operacion;
use Throwable;

/**
 * Las colas que vacía el cron (y el botón «Procesar ahora»): los justificantes
 * por leer y las operaciones por buscar en Sage. Cada elemento va con su
 * try/catch: uno que falla no detiene los demás.
 *
 * Cada cola la vacía un solo proceso a la vez (GET_LOCK de MySQL, sin esperar):
 * leer 20 PDFs tarda minutos, y un segundo «Procesar» o el cron en medio
 * volvían a leer los mismos ficheros y pisaban el estado de los ya enlazados
 * (2026-12-03). Si el proceso muere, el bloqueo se suelta solo.
 */
class Cola
{
    /** Una operación pendiente no se vuelve a buscar hasta pasado este tiempo. */
    const ESPERA_BUSQUEDA = '-6 hours';

    /** Una pendiente subida hace más que esto se busca menos a menudo (ESPERA_ANTIGUAS). */
    const ANTIGUA = '-30 days';

    /** Cada cuánto se vuelve a buscar una pendiente antigua: lo normal es que ya no llegue su asiento. */
    const ESPERA_ANTIGUAS = '-24 hours';

    /**
     * @param int $segundos tiempo para empezar lecturas (0 = sin límite): la pantalla no puede
     *        esperar 20 lecturas de IA; lo que no dé tiempo lo lee el cron
     * @return array{leidos: int, fallidos: int, ocupada: bool}
     */
    public static function extrae(int $max = 20, string $nick = 'cron', int $segundos = 0): array
    {
        $n = ['leidos' => 0, 'fallidos' => 0, 'ocupada' => false];
        $db = new DataBase();
        if (!self::bloquea($db, 'lectura')) {
            $n['ocupada'] = true;
            return $n;
        }
        Busqueda::olvida();
        $inicio = microtime(true);

        try {
            $subidos = (new Justificante())->all([
                new DataBaseWhere('estado', Estado::SUBIDO),
                new DataBaseWhere('intentos_extraccion', Extraccion::MAX_INTENTOS, '<'),
            ], ['intentos_extraccion' => 'ASC', 'id' => 'ASC'], 0, $max);

            foreach ($subidos as $j) {
                if ($segundos > 0 && microtime(true) - $inicio > $segundos) {
                    break;
                }
                // La lista se ha leído al empezar: alguien puede haberlo leído o borrado desde la ficha.
                if (!$j->loadFromCode($j->id) || (string) $j->estado !== Estado::SUBIDO) {
                    continue;
                }
                try {
                    Extraccion::ejecuta($j, false, $nick) ? $n['leidos']++ : $n['fallidos']++;
                } catch (Throwable $e) {
                    $n['fallidos']++;
                    Tools::log('SageBancosJustificantes')->error('Cola de lectura (justificante ' . $j->id . '): ' . $e->getMessage());
                }
            }
        } finally {
            self::libera($db, 'lectura');
        }
        return $n;
    }

    /**
     * Vuelve a buscar en Sage las operaciones pendientes: el asiento del pago
     * suele contabilizarse días después de bajar el justificante.
     *
     * @return array{buscadas: int, enlazadas: int, errores: int, ocupada: bool}
     */
    public static function busca(int $max = 50, string $nick = 'cron', string $esperaBusqueda = self::ESPERA_BUSQUEDA): array
    {
        $n = ['buscadas' => 0, 'enlazadas' => 0, 'errores' => 0, 'ocupada' => false];
        $db = new DataBase();
        if (!self::bloquea($db, 'busqueda')) {
            $n['ocupada'] = true;
            return $n;
        }

        Busqueda::olvida();

        try {
            // «Procesar ahora» ('now') las busca todas; el cron espacia las antiguas.
            $antiguas = $esperaBusqueda === 'now' ? null : [self::ANTIGUA, self::ESPERA_ANTIGUAS];
            foreach (Operacion::porBuscar($esperaBusqueda, $max, $antiguas) as $o) {
                try {
                    $r = Busqueda::ejecuta($o, $nick);
                    $n['buscadas']++;
                    if ($r['enlazada']) {
                        $n['enlazadas']++;
                    }
                } catch (Throwable $e) {
                    $n['errores']++;
                    Tools::log('SageBancosJustificantes')->error('Cola de búsqueda (operación ' . $o->id . '): ' . $e->getMessage());
                }
            }
        } finally {
            self::libera($db, 'busqueda');
        }
        return $n;
    }

    /** Coge un bloqueo (las colas lectura, busqueda y vigilante; justificante_{id} al leer uno) sin esperar. */
    public static function bloquea(DataBase $db, string $cola): bool
    {
        $filas = $db->select('SELECT GET_LOCK(' . $db->var2str(self::nombreBloqueo($cola)) . ', 0) AS l;');
        return (int) ($filas[0]['l'] ?? 0) === 1;
    }

    public static function libera(DataBase $db, string $cola): void
    {
        $db->select('SELECT RELEASE_LOCK(' . $db->var2str(self::nombreBloqueo($cola)) . ') AS l;');
    }

    private static function nombreBloqueo(string $cola): string
    {
        return 'sagebancosjustificantes_' . $cola;
    }
}
