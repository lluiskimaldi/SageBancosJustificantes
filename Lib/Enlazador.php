<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Almacenamiento\AlmacenamientoCarpeta;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Enlace;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Evento;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Justificante;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Operacion;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\DocumentoAsociado;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\Movimientos;
use FacturaScripts\Plugins\SageCore\Lib\Storage\DocStore;
use Throwable;

/**
 * El acto de enlazar una operación con sus líneas de banco de Sage: el PDF al
 * archivo definitivo (solo la primera vez: después, Sage ya lo abre desde
 * allí), la ruta escrita en el DocumentoAsociado de CADA línea del candidato, y
 * las filas de Enlace. También desenlazar, descartar y recuperar.
 *
 * Todas las líneas o ninguna: si una falla o tiene el documento de otro, se
 * quitan las que ya se habían escrito.
 */
class Enlazador
{
    const OK = 'ok';
    const OCUPADA = 'ocupada';
    const ERROR = 'error';

    /**
     * @param string $clave     clave del candidato (Operacion::candidato())
     * @param bool   $sustituir sustituir el documento de otro en la línea
     * @param bool   $silencioso desde la búsqueda automática: sin avisos en pantalla
     * @return string OK, OCUPADA (alguna línea tiene el documento de otro; no se ha tocado nada) o ERROR
     */
    public static function enlaza(Operacion $o, string $clave, string $nick, bool $sustituir = false, bool $silencioso = false): string
    {
        $avisa = function (string $clave, array $params = []) use ($silencioso): void {
            if (!$silencioso) {
                Tools::log()->warning($clave, $params);
            }
        };

        if ($o->esEnlazada()) {
            $avisa('sagebancosjustificantes-ya-enlazada');
            return self::ERROR;
        }
        if ((string) $o->estado === Estado::OP_DESCARTADA) {
            return self::ERROR;
        }
        $c = $o->candidato($clave);
        $j = $o->justificante();
        if ($c === null || $j === null) {
            $avisa('sagebancosjustificantes-candidato-no-encontrado');
            return self::ERROR;
        }
        // Un justificante borrado no escribe en Sage: primero se recupera.
        if ((string) $j->estado === Estado::BORRADO) {
            $avisa('sagebancosjustificantes-justificante-borrado');
            return self::ERROR;
        }
        $empresa = (int) $o->CodigoEmpresa;

        // Que ninguna de las líneas la tenga ya otra operación nuestra (puede haber cambiado desde la búsqueda).
        $nuestras = Enlace::operacionesDe($empresa, $c['movposiciones']);
        if ($nuestras !== []) {
            $avisa('sagebancosjustificantes-linea-ya-enlazada');
            return self::ERROR;
        }

        $origen = '';
        $ruta = self::preparaFichero($j, $empresa, (string) ($c['movposiciones'][0] ?? ''), (string) $c['fecha'], $origen);
        if ($ruta === '') {
            $avisa('sagebancosjustificantes-sin-ruta-sage');
            return self::ERROR;
        }

        $parrafo = 'SageBancosJustificantes ' . date('d-m-Y') . ' · ' . (string) $j->nombre_fichero;
        $escritas = [];
        foreach ($c['movposiciones'] as $mp) {
            try {
                $decision = DocumentoAsociado::escribe($empresa, $mp, $ruta, (string) $j->ruta_sage, $parrafo, $sustituir);
            } catch (Throwable $e) {
                self::deshace($empresa, $escritas, $ruta, [], $j, $origen);
                Tools::log('SageBancosJustificantes')->error('Enlace (operación ' . $o->id . ', línea ' . $mp . '): ' . $e->getMessage());
                $avisa('sagebancosjustificantes-error-sage', ['%motivo%' => $e->getMessage()]);
                $j->evento(Evento::SAGE, $nick, ['error' => $e->getMessage(), 'linea' => $mp], '', '', (int) $o->id);
                return self::ERROR;
            }
            if ($decision === DocumentoAsociado::OCUPADA) {
                self::deshace($empresa, $escritas, $ruta, [], $j, $origen);
                return self::OCUPADA;
            }
            $escritas[] = $mp;
        }

        // Las filas locales: una por línea, con lo que se ve en Sage. Las elegidas a
        // mano traen el detalle de cada una (pueden ser de asientos distintos). Si
        // alguna no se guarda (otra petición ha enlazado la línea entretanto), se
        // deshace todo: Sage no puede quedar con un documento que aquí no consta.
        $porMp = [];
        $creados = [];
        $falloLocal = function (string $que) use ($empresa, $escritas, $ruta, &$creados, $j, $origen, $o, $nick, $avisa): string {
            self::deshace($empresa, $escritas, $ruta, $creados, $j, $origen);
            Tools::log('SageBancosJustificantes')->error('Enlace (operación ' . $o->id . '): no se ha podido guardar ' . $que . '; deshecho en Sage.');
            $j->evento(Evento::SAGE, $nick, ['error' => 'No se ha podido guardar ' . $que . '; enlace deshecho.'], '', '', (int) $o->id);
            $avisa('sagebancosjustificantes-enlace-no-guardado');
            return self::ERROR;
        };
        foreach ($c['movposiciones'] as $mp) {
            $d = $c['detalle'][$mp] ?? null;
            $e = new Enlace();
            $e->idoperacion = (int) $o->id;
            $e->CodigoEmpresa = $empresa;
            $e->movposicion = $mp;
            $e->ejercicio = (int) ($d['ejercicio'] ?? $c['ejercicio']);
            $e->asiento = (int) ($d['asiento'] ?? $c['asiento']);
            $e->codigocuenta = (string) $c['cuenta'];
            $e->importe = $d !== null ? (float) $d['importe'] : (count($c['movposiciones']) === 1 ? (float) $c['importe'] : 0.0);
            $e->fecha = (string) ($d['fecha'] ?? $c['fecha']);
            $e->comentario = mb_substr((string) ($d['comentario'] ?? $c['comentario']), 0, 100);
            $e->ruta = $ruta;
            if (!$e->save()) {
                return $falloLocal('el enlace de la línea ' . $mp);
            }
            $creados[] = $e;
            $porMp[] = $mp;
        }

        $antes = [$o->estado, $o->enlace_clave, $o->enlace_resumen, $o->codigocuenta, $o->fecha_enlace, $o->nick_enlace];
        $o->estado = Estado::OP_ENLAZADA;
        $o->enlace_clave = $clave;
        $o->enlace_resumen = mb_substr(self::resumen($c), 0, 255);
        $o->codigocuenta = (string) $c['cuenta'];
        $o->fecha_enlace = date('Y-m-d H:i:s');
        $o->nick_enlace = $nick;
        if (!$o->save()) {
            [$o->estado, $o->enlace_clave, $o->enlace_resumen, $o->codigocuenta, $o->fecha_enlace, $o->nick_enlace] = $antes;
            return $falloLocal('la operación');
        }

        $j->ruta_sage = $ruta;
        if (!$j->save()) {
            // El enlace está hecho y consta en Enlace: la ruta la repara la próxima lectura (Extraccion::aplica()).
            Tools::log('SageBancosJustificantes')->warning('Enlace (operación ' . $o->id . '): no se ha podido guardar la ruta en el justificante ' . $j->id . '.');
        }
        $j->evento(Evento::ENLACE, $nick, [
            'resumen' => $o->enlace_resumen,
            'lineas' => $porMp,
            'sustituye' => $sustituir,
            'automatico' => $silencioso,
        ], '', '', (int) $o->id);
        $j->recalcula($nick);
        return self::OK;
    }

    /**
     * Desenlaza: quita la ruta de las líneas de Sage si todavía es la nuestra
     * (si la línea ya no existe, no hay nada que quitar), borra los Enlace y la
     * operación vuelve a PENDIENTE. El fichero se queda donde está: otras
     * operaciones del mismo PDF lo pueden tener enlazado.
     */
    public static function desenlaza(Operacion $o, string $nick, string $motivo = 'manual'): bool
    {
        if (!$o->esEnlazada()) {
            return false;
        }
        $j = $o->justificante();
        $empresa = (int) $o->CodigoEmpresa;
        $errores = [];
        foreach ($o->enlaces() as $e) {
            try {
                DocumentoAsociado::quita($empresa, (string) $e->movposicion, (string) $e->ruta);
            } catch (Throwable $ex) {
                // El gateway rechaza una línea que ya no existe: esa no tiene documento
                // que quitar. Cualquier otro fallo (Sage caído, operación no habilitada)
                // deja el documento en Sage: el enlace se queda, para no perderle la pista.
                if (self::lineaExiste($empresa, (string) $e->movposicion)) {
                    Tools::log('SageBancosJustificantes')->error('Desenlace (operación ' . $o->id . ', línea ' . $e->movposicion . '): ' . $ex->getMessage());
                    if ($j !== null) {
                        $j->evento(Evento::SAGE, $nick, ['error' => $ex->getMessage(), 'linea' => (string) $e->movposicion], '', '', (int) $o->id);
                    }
                    return false;
                }
                $errores[] = $ex->getMessage();
            }
            $e->delete();
        }

        $o->estado = Estado::OP_PENDIENTE;
        $o->enlace_clave = null;
        $o->enlace_resumen = null;
        $o->fecha_enlace = null;
        $o->nick_enlace = null;
        $o->save();

        if ($j !== null) {
            $j->evento(Evento::DESENLACE, $nick, ['motivo' => $motivo, 'errores' => $errores], '', '', (int) $o->id);
            $j->recalcula($nick);
        }
        return true;
    }

    /**
     * Borra un justificante: primero desenlaza todas sus operaciones (quita de
     * Sage solo las rutas que escribimos nosotros) y después lo deja BORRADO.
     * Si alguna no se puede desenlazar, no se borra.
     */
    public static function borra(Justificante $j, string $nick): bool
    {
        foreach ($j->operacionesArray() as $o) {
            if ($o->esEnlazada() && !self::desenlaza($o, $nick, 'borrado del justificante')) {
                return false;
            }
        }
        $j->loadFromCode($j->id);
        return $j->cambiaEstado(Estado::BORRADO, $nick);
    }

    /** Líneas de Sage enlazadas por las operaciones de un justificante. */
    public static function lineasEnlazadas(Justificante $j): int
    {
        $n = 0;
        foreach ($j->operacionesArray() as $o) {
            $n += count($o->enlaces());
        }
        return $n;
    }

    /** Descarta una operación pendiente: no se va a enlazar (duplicada, anulada, de otra empresa). */
    public static function descarta(Operacion $o, string $nick): bool
    {
        if ((string) $o->estado !== Estado::OP_PENDIENTE) {
            return false;
        }
        $o->estado = Estado::OP_DESCARTADA;
        $o->save();
        $j = $o->justificante();
        if ($j !== null) {
            $j->evento(Evento::ESTADO, $nick, 'Operación ' . $o->orden . ' descartada.', Estado::OP_PENDIENTE, Estado::OP_DESCARTADA, (int) $o->id);
            $j->recalcula($nick);
        }
        return true;
    }

    public static function recupera(Operacion $o, string $nick): bool
    {
        if ((string) $o->estado !== Estado::OP_DESCARTADA) {
            return false;
        }
        $o->estado = Estado::OP_PENDIENTE;
        $o->save();
        $j = $o->justificante();
        if ($j !== null) {
            $j->evento(Evento::ESTADO, $nick, 'Operación ' . $o->orden . ' recuperada.', Estado::OP_DESCARTADA, Estado::OP_PENDIENTE, (int) $o->id);
            $j->recalcula($nick);
        }
        return true;
    }

    /**
     * «Asiento 2026/14600 · 2 líneas · 572000000004 · 28-10-2026», o
     * «Asientos 2026/115, 2026/116 · 2 líneas · …» si `asientos` trae más de uno.
     */
    public static function resumen(array $c): string
    {
        $asientos = array_values(array_unique((array) ($c['asientos'] ?? [])));
        $partes = count($asientos) > 1
            ? ['Asientos ' . implode(', ', $asientos)]
            : ['Asiento ' . (int) $c['ejercicio'] . '/' . (int) $c['asiento']];
        if ((int) $c['lineas'] > 1) {
            $partes[] = (int) $c['lineas'] . ' líneas';
        }
        $partes[] = (string) $c['cuenta'];
        $partes[] = date('d-m-Y', strtotime((string) $c['fecha']));
        return implode(' · ', $partes);
    }

    /**
     * El fichero en su sitio y la ruta con que lo abrirá Sage. La primera vez
     * lo mueve de la carpeta temporal al archivo definitivo; después, nunca más
     * (las líneas ya enlazadas apuntan allí). Vacío si el almacenamiento no sabe
     * dar ruta para Sage: entonces no se mueve nada.
     */
    private static function preparaFichero(Justificante $j, int $empresa, string $movPosicion, string $fecha, string &$origen): string
    {
        $origen = '';
        $doc = $j->doc();
        if ($doc === null) {
            return '';
        }
        if (!Entrada::esTemporal($doc)) {
            return trim(AlmacenamientoCarpeta::rutaParaSage($doc));
        }

        $destino = AlmacenamientoCarpeta::rutaDestino($doc, $empresa, $movPosicion, $fecha, (int) $j->id);
        $previsto = clone $doc;
        $previsto->internal_name = $destino;
        if (trim(AlmacenamientoCarpeta::rutaParaSage($previsto)) === '') {
            return '';
        }
        $temporal = (string) $doc->internal_name;
        if (!DocStore::moveFile($doc, $destino)) {
            return '';
        }
        // Si el enlace no llega a hacerse, el fichero vuelve aquí (devuelveFichero()).
        $origen = $temporal;
        return trim(AlmacenamientoCarpeta::rutaParaSage($doc));
    }

    /** ¿La línea sigue en Sage? Si no se puede saber, se da por existente: no se suelta el enlace. */
    private static function lineaExiste(int $empresa, string $movPosicion): bool
    {
        try {
            return Movimientos::porPosicion($empresa, [$movPosicion]) !== [];
        } catch (Throwable $e) {
            return true;
        }
    }

    /**
     * Deshace un enlace a medias: quita de Sage lo escrito, borra los Enlace ya
     * creados y devuelve el fichero a la carpeta de pendientes si se movió ahora.
     *
     * @param string[] $escritas
     * @param Enlace[] $creados
     */
    private static function deshace(int $empresa, array $escritas, string $ruta, array $creados, Justificante $j, string $origen): void
    {
        self::deshaceEscritas($empresa, $escritas, $ruta);
        foreach ($creados as $e) {
            $e->delete();
        }
        self::devuelveFichero($j, $origen);
    }

    /** El fichero, de vuelta a donde estaba antes de este intento de enlace (vacío = no se movió). */
    private static function devuelveFichero(Justificante $j, string $origen): void
    {
        $doc = $origen === '' ? null : $j->doc();
        if ($doc !== null && (string) $doc->internal_name !== $origen && !DocStore::moveFile($doc, $origen)) {
            Tools::log('SageBancosJustificantes')->warning('No se ha podido devolver el fichero del justificante ' . $j->id . ' a ' . $origen);
        }
    }

    /** @param string[] $movposiciones */
    private static function deshaceEscritas(int $empresa, array $movposiciones, string $ruta): void
    {
        foreach ($movposiciones as $mp) {
            try {
                DocumentoAsociado::quita($empresa, $mp, $ruta);
            } catch (Throwable $e) {
                Tools::log('SageBancosJustificantes')->error('No se ha podido deshacer el documento de la línea ' . $mp . ': ' . $e->getMessage());
            }
        }
    }
}
