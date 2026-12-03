<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Enlace;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Evento;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Operacion;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\DocumentoAsociado;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\Movimientos;
use RuntimeException;
use Throwable;

/**
 * Relee Sage para las operaciones enlazadas:
 *
 *   - si alguna de sus líneas ya no existe (el asiento se ha borrado o se ha
 *     rehecho: el MovPosicion cambia), la operación se desenlaza y se vuelve a
 *     buscar;
 *   - si la línea sigue (mismo MovPosicion) pero ha cambiado el asiento, la
 *     fecha o la cuenta (renumeración, corrección del asiento), el enlace se
 *     queda y se actualizan los datos guardados y el literal de la operación;
 *   - si una línea ha perdido el documento (alguien lo ha quitado en Sage), se
 *     vuelve a escribir; si tiene el de otro, se deja y queda el evento
 *     (avisaDocumentoAjeno(), una vez).
 */
class Vigilante
{
    const LOTE = 500;

    /** Con menos líneas en el lote no hay freno: en una instalación que empieza, 3 de 10 pueden ser asientos rehechos. */
    const MIN_PARA_FRENO = 20;

    /** Parte de las líneas de un lote que pueden faltar en Sage sin sospechar. */
    const MAX_PERDIDAS = 0.2;

    /**
     * Sin rango de fechas: todos los enlaces de la empresa. Un año de líneas de
     * banco (5.000) se revisa en unos 200 ms contra Sage (2026-12-03).
     *
     * @param int|null $soloEmpresa la del botón «Comprobar en Sage»; null = todas (cron)
     * @return array{revisadas: int, desenlazadas: int, actualizadas: int, reparadas: int, errores: int, ocupada: bool, frenado: bool}
     *         `frenado`: faltaban demasiadas líneas a la vez (demasiadasPerdidas()) y no se ha desenlazado nada
     */
    public static function ejecuta(string $nick = 'cron', ?int $soloEmpresa = null): array
    {
        $n = ['revisadas' => 0, 'desenlazadas' => 0, 'actualizadas' => 0, 'reparadas' => 0, 'errores' => 0, 'ocupada' => false, 'frenado' => false];
        Busqueda::olvida();

        // El botón y el cron no pueden revisar a la vez: los dos desenlazarían y buscarían lo mismo.
        $db = new DataBase();
        if (!Cola::bloquea($db, 'vigilante')) {
            $n['ocupada'] = true;
            return $n;
        }
        try {
            $empresas = $soloEmpresa === null ? self::empresas() : [$soloEmpresa];
            self::recorre($empresas, $nick, $n);
        } finally {
            Cola::libera($db, 'vigilante');
        }
        return $n;
    }

    /**
     * @param int[] $empresas
     * @param array<string, int|bool> $n
     */
    private static function recorre(array $empresas, string $nick, array &$n): void
    {
        foreach ($empresas as $empresa) {
            for ($despuesDe = 0; ;) {
                $enlaces = Enlace::deEmpresa($empresa, $despuesDe, self::LOTE);
                if ($enlaces === []) {
                    break;
                }
                $despuesDe = (int) end($enlaces)->id;
                try {
                    self::revisa($empresa, $enlaces, $nick, $n);
                } catch (Throwable $e) {
                    $n['errores']++;
                    Tools::log('SageBancosJustificantes')->error('Vigilante (empresa ' . $empresa . '): ' . $e->getMessage());
                    break;
                }
                if (count($enlaces) < self::LOTE) {
                    break;
                }
            }
        }
    }

    /** @param Enlace[] $enlaces */
    private static function revisa(int $empresa, array $enlaces, string $nick, array &$n): void
    {
        $mps = array_map(function (Enlace $e) {
            return (string) $e->movposicion;
        }, $enlaces);
        $enSage = Movimientos::porPosicion($empresa, $mps);
        $faltan = count(array_diff($mps, array_keys($enSage)));
        if (self::demasiadasPerdidas(count($mps), $faltan)) {
            // Tantas líneas desaparecidas a la vez no son asientos rehechos: es la empresa
            // equivocada o una copia antigua de Sage. No se desenlaza nada.
            $n['frenado'] = true;
            throw new RuntimeException('faltan en Sage ' . $faltan . ' de ' . count($mps) . ' líneas enlazadas: no se desenlaza nada.');
        }
        $rutas = DocumentoAsociado::rutas($mps);

        $perdidas = [];
        $cambiadas = [];
        foreach ($enlaces as $e) {
            $n['revisadas']++;
            $mp = (string) $e->movposicion;
            if (!isset($enSage[$mp])) {
                $perdidas[(int) $e->idoperacion] = true;
                continue;
            }
            $cambios = self::diferencias(self::guardado($e), $enSage[$mp]);
            if ($cambios !== []) {
                $e->ejercicio = (int) $enSage[$mp]['Ejercicio'];
                $e->asiento = (int) $enSage[$mp]['Asiento'];
                $e->fecha = (string) $enSage[$mp]['Fecha'];
                $e->codigocuenta = (string) $enSage[$mp]['CodigoCuenta'];
                $e->save();
                foreach ($cambios as $campo => $de) {
                    $cambiadas[(int) $e->idoperacion][$campo] = $de;
                }
            }
            if (!isset($rutas[$mp]) || $rutas[$mp] === '') {
                try {
                    DocumentoAsociado::escribe($empresa, $mp, (string) $e->ruta, (string) $e->ruta, 'SageBancosJustificantes ' . date('d-m-Y'), false);
                    $n['reparadas']++;
                } catch (Throwable $ex) {
                    $n['errores']++;
                    Tools::log('SageBancosJustificantes')->warning('Vigilante, reparar ' . $mp . ': ' . $ex->getMessage());
                }
            } elseif (!DocumentoAsociado::mismaRuta($rutas[$mp], (string) $e->ruta)) {
                self::avisaUnaVez($e, 'documento_ajeno', $rutas[$mp], 'La línea ' . $mp . ' tiene ahora otro documento en Sage: ' . $rutas[$mp], $nick);
            }
            // El importe de la línea ha cambiado en Sage (asiento corregido): el enlace se
            // queda, pero que conste. Los enlaces de un asiento entero no guardan el de cada línea (0).
            $importe = round((float) $e->importe, 2);
            if ($importe > 0
                && abs(abs((float) $enSage[$mp]['Importe']) - $importe) > Casador::TOLERANCIA
                && abs(abs((float) $enSage[$mp]['ImporteDivisa']) - $importe) > Casador::TOLERANCIA) {
                $ahora = number_format(abs((float) $enSage[$mp]['Importe']), 2, ',', '.');
                self::avisaUnaVez($e, 'importe_sage', $ahora, 'El importe de la línea ' . $mp . ' ha cambiado en Sage: '
                    . number_format($importe, 2, ',', '.') . ' → ' . $ahora . '. Revisa si el justificante sigue siendo el suyo.', $nick);
            }
        }

        // Las que se desenlazan ya no tienen literal que actualizar.
        foreach (array_diff_key($cambiadas, $perdidas) as $idoperacion => $cambios) {
            if (self::actualizaResumen((int) $idoperacion, $cambios, $nick)) {
                $n['actualizadas']++;
            }
        }

        foreach (array_keys($perdidas) as $idoperacion) {
            $o = new Operacion();
            if (!$o->loadFromCode($idoperacion) || !Enlazador::desenlaza($o, $nick, 'el asiento ya no está en Sage')) {
                continue;
            }
            $n['desenlazadas']++;
            $j = $o->justificante();
            if ($j !== null) {
                $j->evento(Evento::SAGE, $nick, 'Una línea enlazada ya no existe en Sage: se vuelve a buscar.', '', '', $idoperacion);
            }
            try {
                Busqueda::ejecuta($o, $nick);
            } catch (Throwable $ex) {
                $n['errores']++;
            }
        }
    }

    /**
     * Qué ha cambiado entre lo guardado al enlazar y la línea de Sage de ahora.
     * Pura: compara ejercicio, asiento, fecha (Y-m-d) y cuenta.
     *
     * @param array{ejercicio: int, asiento: int, fecha: string, cuenta: string} $guardado
     * @param array<string, mixed> $sage línea normalizada de Movimientos
     * @return array<string, string> campo → «antes → ahora», solo de los que cambian
     */
    public static function diferencias(array $guardado, array $sage): array
    {
        $ahora = [
            'ejercicio' => (string) (int) $sage['Ejercicio'],
            'asiento' => (string) (int) $sage['Asiento'],
            'fecha' => substr((string) $sage['Fecha'], 0, 10),
            'cuenta' => trim((string) $sage['CodigoCuenta']),
        ];
        $antes = [
            'ejercicio' => (string) (int) $guardado['ejercicio'],
            'asiento' => (string) (int) $guardado['asiento'],
            'fecha' => (string) $guardado['fecha'],
            'cuenta' => trim((string) $guardado['cuenta']),
        ];
        $cambios = [];
        foreach ($ahora as $campo => $valor) {
            if ($antes[$campo] !== $valor) {
                $cambios[$campo] = $antes[$campo] . ' → ' . $valor;
            }
        }
        return $cambios;
    }

    /** Lo guardado en un Enlace, con la fecha en Y-m-d (el modelo la carga como d-m-Y). */
    private static function guardado(Enlace $e): array
    {
        $t = empty($e->fecha) ? false : strtotime((string) $e->fecha);
        return [
            'ejercicio' => (int) $e->ejercicio,
            'asiento' => (int) $e->asiento,
            'fecha' => $t === false ? '' : date('Y-m-d', $t),
            'cuenta' => (string) $e->codigocuenta,
        ];
    }

    /**
     * Rehace el literal de una operación enlazada con los datos de Sage ya
     * guardados en sus Enlace, y deja el evento con lo que ha cambiado.
     *
     * @param array<string, string> $cambios campo → «antes → ahora»
     */
    private static function actualizaResumen(int $idoperacion, array $cambios, string $nick): bool
    {
        $o = new Operacion();
        if (!$o->loadFromCode($idoperacion) || !$o->esEnlazada()) {
            return false;
        }
        $enlaces = $o->enlaces();
        if ($enlaces === []) {
            return false;
        }
        $primero = self::guardado($enlaces[0]);
        $o->enlace_resumen = mb_substr(Enlazador::resumen([
            'ejercicio' => $primero['ejercicio'],
            'asiento' => $primero['asiento'],
            'asientos' => array_map(function (Enlace $e) {
                return (int) $e->ejercicio . '/' . (int) $e->asiento;
            }, $enlaces),
            'lineas' => count($enlaces),
            'cuenta' => $primero['cuenta'],
            'fecha' => $primero['fecha'],
        ]), 0, 255);
        $o->codigocuenta = $primero['cuenta'];
        if (!$o->save()) {
            return false;
        }
        $j = $o->justificante();
        if ($j !== null) {
            $j->evento(Evento::SAGE, $nick, ['cambios' => $cambios, 'resumen' => $o->enlace_resumen], '', '', $idoperacion);
        }
        return true;
    }

    /**
     * ¿Faltan en Sage demasiadas líneas de un lote para creer que son asientos
     * borrados? Pura: a partir de MIN_PARA_FRENO líneas, más de MAX_PERDIDAS.
     */
    public static function demasiadasPerdidas(int $total, int $perdidas): bool
    {
        return $total >= self::MIN_PARA_FRENO && $perdidas > $total * self::MAX_PERDIDAS;
    }

    /**
     * Algo ha cambiado en Sage en una línea enlazada (otro documento, otro
     * importe) que no se arregla solo: no se toca, y queda el evento en la
     * ficha. Una sola vez por línea, motivo ($clave) y valor.
     */
    private static function avisaUnaVez(Enlace $e, string $clave, string $valor, string $resumen, string $nick): void
    {
        $o = new Operacion();
        $j = $o->loadFromCode((int) $e->idoperacion) ? $o->justificante() : null;
        if ($j === null) {
            return;
        }
        $mp = (string) $e->movposicion;
        foreach (Evento::deJustificante((int) $j->id, 0) as $ev) {
            $d = $ev->detalleArray();
            if ((string) $ev->tipo === Evento::SAGE && ($d['linea'] ?? '') === $mp && ($d[$clave] ?? '') === $valor) {
                return;
            }
        }
        $j->evento(Evento::SAGE, $nick, ['resumen' => $resumen, 'linea' => $mp, $clave => $valor], '', '', (int) $o->id);
        Tools::log('SageBancosJustificantes')->warning('Vigilante (operación ' . $o->id . '): ' . $resumen);
    }

    /** @return int[] empresas con algún enlace */
    private static function empresas(): array
    {
        new Enlace();
        $db = new DataBase();
        $filas = $db->select('SELECT DISTINCT CodigoEmpresa FROM ' . Enlace::tableName());
        return array_map('intval', array_column($filas, 'CodigoEmpresa'));
    }
}
