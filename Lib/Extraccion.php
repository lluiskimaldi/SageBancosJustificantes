<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageAICore\Lib\AiException;
use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\ExtractException;
use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\Extractor;
use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\Preparador;
use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\ResultadoExtraccion;
use FacturaScripts\Plugins\SageAIDocumentExtract\Model\Extraccion as ExtraccionCache;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\ExtractCatalog\JustificanteBancario;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Evento;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Justificante;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Operacion;
use FacturaScripts\Plugins\SageCore\Model\SageEmpresa;
use Throwable;

/**
 * Lee el PDF con SageAIDocumentExtract, crea una Operacion por cada
 * justificante que trae y las busca en Sage (Busqueda), que las enlaza solas
 * cuando el candidato es claro.
 *
 * Volver a leer rehace las operaciones solo si ninguna está enlazada: lo
 * enlazado no se toca. Una lectura fallida deja el justificante SUBIDO con el
 * error, y el cron lo reintenta hasta MAX_INTENTOS.
 */
class Extraccion
{
    const MAX_INTENTOS = 3;

    const MOTIVO_EXTRACTO = 'No es un justificante: extracto o detalle de movimientos de la cuenta.';

    public static function ejecuta(Justificante $j, bool $forzar = false, string $nick = 'cron', ?Extractor $extractor = null): bool
    {
        // Un justificante lo lee un solo proceso a la vez: «Releer» en la ficha mientras
        // la cola lee el mismo fichero rehacía las operaciones dos veces.
        $db = new DataBase();
        $bloqueo = 'justificante_' . (int) $j->id;
        if (!Cola::bloquea($db, $bloqueo)) {
            $j->error_extraccion = 'Ya se está leyendo en otro proceso.';
            return false;
        }
        try {
            return self::lee($j, $forzar, $nick, $extractor);
        } finally {
            Cola::libera($db, $bloqueo);
        }
    }

    private static function lee(Justificante $j, bool $forzar, string $nick, ?Extractor $extractor): bool
    {
        $ruta = $j->rutaFichero();
        if ($ruta === '' || !is_file($ruta)) {
            return self::fallida($j, ExtractException::NO_ENCONTRADO, 'No se encuentra el fichero del justificante.', $nick);
        }

        try {
            $doc = Preparador::desde($ruta, (string) $j->nombre_fichero);
            $r = ($extractor ?? new Extractor())->extrae($doc, JustificanteBancario::CLAVE, [
                'receptor' => self::receptor((int) $j->CodigoEmpresa),
                'forzar' => $forzar,
                'ref' => ['model' => 'Justificante', 'idmodel' => (int) $j->id, 'CodigoEmpresa' => (int) $j->CodigoEmpresa],
            ]);
        } catch (ExtractException $e) {
            return self::fallida($j, $e->codigo(), $e->getMessage(), $nick);
        } catch (AiException $e) {
            return self::fallida($j, $e->codigo(), $e->getMessage(), $nick);
        } catch (Throwable $e) {
            return self::fallida($j, 'ERROR', $e->getMessage(), $nick);
        }

        return self::aplica($j, $r, $nick, (int) $doc->paginas);
    }

    /**
     * Deja el resultado en el justificante, rehace las operaciones si se puede y
     * las busca en Sage. Un extracto (Clasificacion) no crea operaciones: queda
     * BORRADO con el motivo.
     *
     * @param int $paginas páginas del fichero (0 = se deducen de lo leído)
     */
    public static function aplica(Justificante $j, ResultadoExtraccion $r, string $nick = 'cron', int $paginas = 0): bool
    {
        // La lectura tarda segundos: entretanto otra petición puede haber enlazado
        // o borrado. El estado y la ruta de Sage no son de la lectura: mandan los
        // de la base de datos, no los del objeto que se cargó antes de leer.
        $fresco = new Justificante();
        if (!empty($j->id) && $fresco->loadFromCode($j->id)) {
            $j->estado = $fresco->estado;
            $j->ruta_sage = $fresco->ruta_sage;
        }

        $d = $r->datos;
        $ops = array_values(array_filter(is_array($d['operaciones'] ?? null) ? $d['operaciones'] : [], 'is_array'));

        $j->datos = json_encode($d, JSON_UNESCAPED_UNICODE);
        $j->avisos = json_encode(array_map(function ($a) {
            return $a->toArray();
        }, $r->avisos), JSON_UNESCAPED_UNICODE);
        $j->banco = (string) ($d['banco'] ?? ($d['emisor']['nombre'] ?? ''));
        $j->confianza = $r->confianza();
        $j->escaneado = $r->escaneado;
        $j->error_extraccion = null;
        $j->idextraccion = self::idCache((string) $j->hash, $r->tipo, (int) $r->versionEsquema);
        $j->operaciones = count($ops);
        $j->total = round(array_sum(array_map(function ($o) {
            return abs((float) ($o['importe'] ?? 0));
        }, $ops)), 2);
        $j->fecha = self::fecha($ops[0]['fecha_operacion'] ?? '') ?? self::fecha($ops[0]['fecha_valor'] ?? '') ?? self::fecha($d['fecha'] ?? '');

        $detalle = [
            'proveedor' => $r->proveedor,
            'model' => $r->model,
            'tokens' => $r->tokens,
            'cache' => $r->desdeCache,
            'confianza' => $r->confianza(),
            'operaciones' => count($ops),
        ];

        $actuales = $j->operacionesArray();
        $hayEnlazadas = array_filter($actuales, function (Operacion $o) {
            return $o->esEnlazada();
        }) !== [];
        if ($hayEnlazadas && empty($j->ruta_sage)) {
            // Una lectura anterior a esta corrección la pudo dejar vacía: la de las líneas enlazadas.
            $j->ruta_sage = self::rutaDeEnlaces($actuales);
        }
        if (!$j->save()) {
            // Sin esto se quedaría «por leer» y el cron lo reintentaría sin fin: cuenta como intento fallido.
            $guardado = new Justificante();
            return $guardado->loadFromCode($j->id)
                ? self::fallida($guardado, 'ERROR', 'No se ha podido guardar la lectura.', $nick)
                : false;
        }
        $esExtracto = Clasificacion::de($d, $paginas) === Clasificacion::EXTRACTO;
        $detalle['clase'] = $esExtracto ? Clasificacion::EXTRACTO : Clasificacion::JUSTIFICANTE;
        if ($hayEnlazadas) {
            // Lo enlazado no se toca al releer; si ahora resulta ser un extracto, que lo decida una persona.
            $detalle['operaciones_conservadas'] = true;
            $j->evento(Evento::EXTRACCION, $nick, $detalle);
            if ($esExtracto) {
                Tools::log()->warning('sagebancosjustificantes-extracto-enlazado');
            }
            // Con operaciones enlazadas no puede quedarse «por leer».
            if ((string) $j->estado === Estado::SUBIDO) {
                $j->cambiaEstado(Estado::derivado(array_map(function (Operacion $o) {
                    return (string) $o->estado;
                }, $actuales)), $nick);
            }
            return true;
        }

        foreach ($actuales as $o) {
            $o->delete();
        }
        if ($esExtracto) {
            $j->evento(Evento::EXTRACCION, $nick, $detalle);
            if (in_array((string) $j->estado, Estado::PENDIENTES, true)) {
                $j->cambiaEstado(Estado::BORRADO, $nick, self::MOTIVO_EXTRACTO);
            }
            return true;
        }
        foreach ($ops as $i => $leida) {
            self::creaOperacion($j, $i + 1, $leida);
        }
        $j->evento(Evento::EXTRACCION, $nick, $detalle);

        if ((string) $j->estado === Estado::SUBIDO) {
            $j->cambiaEstado(Estado::PENDIENTE, $nick);
        }

        // Buscar en Sage no forma parte de la lectura: si Sage no responde, la
        // lectura queda hecha y el cron vuelve a buscar.
        foreach ($j->operacionesArray() as $o) {
            try {
                Busqueda::ejecuta($o, $nick);
            } catch (Throwable $e) {
                Tools::log('SageBancosJustificantes')->warning('Búsqueda tras la lectura (operación ' . $o->id . '): ' . $e->getMessage());
            }
        }
        return true;
    }

    private static function creaOperacion(Justificante $j, int $orden, array $l): void
    {
        $o = new Operacion();
        $o->idjustificante = (int) $j->id;
        $o->CodigoEmpresa = (int) $j->CodigoEmpresa;
        $o->orden = $orden;
        $o->estado = Estado::OP_PENDIENTE;
        $o->tipo = (string) ($l['tipo'] ?? '');
        $o->fecha = self::fecha($l['fecha_operacion'] ?? '') ?? self::fecha($l['fecha_valor'] ?? '');
        $o->fecha_valor = self::fecha($l['fecha_valor'] ?? '');
        $o->importe = abs((float) ($l['importe'] ?? 0));
        $o->divisa = strtoupper((string) ($l['divisa'] ?? '')) ?: 'EUR';
        $o->sentido = in_array($l['sentido'] ?? '', [JustificanteBancario::CARGO, JustificanteBancario::ABONO], true) ? $l['sentido'] : '';
        $o->iban = (string) ($l['cuenta_iban'] ?? '');
        $o->cuenta_ultimos = (string) ($l['cuenta_ultimos'] ?? '');
        $o->contraparte_nombre = (string) ($l['contraparte']['nombre'] ?? '');
        $o->contraparte_nif = (string) ($l['contraparte']['nif'] ?? '');
        $o->contraparte_iban = (string) ($l['contraparte']['iban'] ?? '');
        $o->concepto = (string) ($l['concepto'] ?? '');
        $o->referencia = (string) ($l['referencia'] ?? '');
        $o->paginas = (string) ($l['paginas'] ?? '');
        $o->save();
    }

    /** @param Operacion[] $operaciones */
    private static function rutaDeEnlaces(array $operaciones): ?string
    {
        foreach ($operaciones as $o) {
            foreach ($o->enlaces() as $e) {
                if ((string) $e->ruta !== '') {
                    return (string) $e->ruta;
                }
            }
        }
        return null;
    }

    private static function fallida(Justificante $j, string $codigo, string $mensaje, string $nick): bool
    {
        $j->intentos_extraccion = (int) $j->intentos_extraccion + 1;
        $j->error_extraccion = $codigo . ': ' . $mensaje;
        Tools::log('SageBancosJustificantes')->warning('Extracción fallida (justificante ' . $j->id . '): ' . $j->error_extraccion);
        $j->save();
        $j->evento(Evento::EXTRACCION, $nick, ['error' => $j->error_extraccion]);
        return false;
    }

    /** Quiénes somos nosotros: el titular de la cuenta, para que el modelo no lo confunda con la contraparte. */
    private static function receptor(int $empresa): array
    {
        $e = new SageEmpresa();
        if ($empresa > 0 && $e->loadFromCode($empresa)) {
            return ['nombre' => (string) $e->empresa, 'nif' => (string) $e->cifdni];
        }
        return ['nombre' => '', 'nif' => ''];
    }

    private static function idCache(string $hash, string $tipo, int $version): ?int
    {
        if ($hash === '') {
            return null;
        }
        $fila = ExtraccionCache::porClave($hash, $tipo, $version);
        return $fila === null ? null : (int) $fila->id;
    }

    private static function fecha($v): ?string
    {
        $v = (string) $v;
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }
}
