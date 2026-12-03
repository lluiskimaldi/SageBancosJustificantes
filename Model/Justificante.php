<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Model;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Core\Model\Base\ModelClass;
use FacturaScripts\Core\Model\Base\ModelTrait;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Estado;
use FacturaScripts\Plugins\SageCore\Model\SageDoc;

/**
 * Un PDF de justificantes bancarios: el fichero, lo que se ha leído y el
 * estado, que se deriva de sus operaciones (Operacion). `ruta_sage` es la
 * ruta que se ha escrito en el DocumentoAsociado de las líneas enlazadas: es
 * la misma para todas las operaciones del fichero.
 */
class Justificante extends ModelClass
{
    use ModelTrait;

    /** @var int */
    public $id;

    /** @var string */
    public $creationdate;

    /** @var int */
    public $CodigoEmpresa;

    /** @var string Estado::* */
    public $estado;

    /** @var int id del SageDoc que tiene el fichero */
    public $iddoc;

    /** @var string sha256 del fichero */
    public $hash;

    /** @var string */
    public $nombre_fichero;

    /** @var string quién lo ha subido */
    public $nick;

    // Lectura (desnormalizado para listar).
    public $banco;
    public $fecha;
    public $total;
    public $operaciones;
    public $confianza;
    public $escaneado;
    public $datos;
    public $avisos;
    public $idextraccion;
    public $error_extraccion;
    public $intentos_extraccion;

    /** @var string|null la ruta que hemos escrito en DocumentoAsociado de Sage */
    public $ruta_sage;

    public function clear()
    {
        parent::clear();
        $this->creationdate = date(self::DATETIME_STYLE);
        $this->estado = Estado::SUBIDO;
        $this->total = 0.0;
        $this->operaciones = 0;
        $this->confianza = 0.0;
        $this->escaneado = false;
        $this->intentos_extraccion = 0;
    }

    public static function primaryColumn(): string
    {
        return 'id';
    }

    public static function tableName(): string
    {
        return 'sagebancosjustificantes_justificantes';
    }

    public function test(): bool
    {
        $this->nombre_fichero = Tools::noHtml((string) $this->nombre_fichero);
        $this->banco = mb_substr(Tools::noHtml((string) $this->banco), 0, 100);
        if (!Estado::existe((string) $this->estado)) {
            Tools::log()->warning('sagebancosjustificantes-estado-invalido', ['%estado%' => (string) $this->estado]);
            return false;
        }
        return parent::test();
    }

    /**
     * Cambia de estado pasando por Estado::puede() y deja el evento. Si la
     * transición no se admite, no toca nada y devuelve false.
     */
    public function cambiaEstado(string $nuevo, string $nick, $detalle = ''): bool
    {
        $de = (string) $this->estado;
        if ($de === $nuevo) {
            return true;
        }
        if (!Estado::puede($de, $nuevo)) {
            Tools::log('SageBancosJustificantes')->warning('Transición no admitida: ' . $de . ' → ' . $nuevo . ' (justificante ' . $this->id . ')');
            return false;
        }
        $this->estado = $nuevo;
        if (!$this->save()) {
            return false;
        }
        $this->evento(Evento::ESTADO, $nick, $detalle, $de, $nuevo);
        return true;
    }

    /**
     * Pone el estado que toca según las operaciones (Estado::derivado()). Solo
     * para justificantes ya leídos: SUBIDO y BORRADO no se tocan.
     */
    public function recalcula(string $nick): bool
    {
        if (!in_array((string) $this->estado, [Estado::PENDIENTE, Estado::ENLAZADO], true)) {
            return true;
        }
        $estados = array_map(function (Operacion $o) {
            return (string) $o->estado;
        }, $this->operacionesArray());
        return $this->cambiaEstado(Estado::derivado($estados), $nick);
    }

    /** Deja un evento en el historial. El detalle puede ser texto o array (JSON). */
    public function evento(string $tipo, string $nick, $detalle = '', string $de = '', string $a = '', ?int $idoperacion = null): void
    {
        $e = new Evento();
        $e->idjustificante = (int) $this->id;
        $e->idoperacion = $idoperacion;
        $e->nick = $nick;
        $e->tipo = $tipo;
        $e->estado_de = $de;
        $e->estado_a = $a;
        $e->detalle = is_array($detalle) ? json_encode($detalle, JSON_UNESCAPED_UNICODE) : (string) $detalle;
        $e->save();
    }

    /** @return Operacion[] */
    public function operacionesArray(): array
    {
        return empty($this->id) ? [] : Operacion::deJustificante((int) $this->id);
    }

    /** @return array<int, array<string, string>> */
    public function avisosArray(): array
    {
        $a = json_decode((string) $this->avisos, true);
        return is_array($a) ? $a : [];
    }

    public function doc(): ?SageDoc
    {
        if (empty($this->iddoc)) {
            return null;
        }
        $doc = new SageDoc();
        return $doc->loadFromCode((int) $this->iddoc) ? $doc : null;
    }

    /** Ruta absoluta del fichero, o vacío. */
    public function rutaFichero(): string
    {
        $doc = $this->doc();
        return $doc === null ? '' : $doc->absPath();
    }

    /** URL completa del fichero con token (con FS_ROUTE), la da SageCore; las vistas la pintan tal cual. */
    public function urlFichero(): string
    {
        $doc = $this->doc();
        return $doc === null ? '' : $doc->fileUrl(true);
    }

    public function esPdf(): bool
    {
        $doc = $this->doc();
        return $doc === null || (string) $doc->mime === 'application/pdf';
    }

    public static function porHash(int $empresa, string $hash): ?self
    {
        $encontrados = (new self())->all([
            new DataBaseWhere('CodigoEmpresa', $empresa),
            new DataBaseWhere('hash', $hash),
        ], [], 0, 1);
        return $encontrados[0] ?? null;
    }

    /**
     * @return array<string, int> estado → número, con todos los estados presentes
     */
    public static function contadores(int $empresa): array
    {
        $c = array_fill_keys(Estado::todos(), 0);
        $sql = 'SELECT estado, COUNT(*) AS n FROM ' . self::tableName()
            . ' WHERE CodigoEmpresa = ' . $empresa . ' GROUP BY estado';
        foreach ((new DataBase())->select($sql) as $fila) {
            if (isset($c[$fila['estado']])) {
                $c[$fila['estado']] = (int) $fila['n'];
            }
        }
        return $c;
    }

    /** El primer pendiente de la empresa que no sea este, o null. */
    public static function siguientePendiente(int $empresa, int $exceptoId = 0): ?self
    {
        $encontrados = (new self())->all([
            new DataBaseWhere('CodigoEmpresa', $empresa),
            new DataBaseWhere('estado', Estado::PENDIENTE),
            new DataBaseWhere('id', $exceptoId, '!='),
        ], ['id' => 'ASC'], 0, 1);
        return $encontrados[0] ?? null;
    }

    /**
     * Borra también las operaciones, los eventos y el documento. El fichero
     * físico solo se borra si nunca se ha enlazado: el de un justificante con
     * ruta en Sage lo puede seguir abriendo Sage.
     */
    public function delete(): bool
    {
        foreach ($this->operacionesArray() as $o) {
            $o->delete();
        }
        foreach (Evento::deJustificante((int) $this->id, 0) as $e) {
            $e->delete();
        }
        $ruta = empty($this->ruta_sage) ? $this->rutaFichero() : '';
        $doc = $this->doc();
        if ($doc !== null && empty($this->ruta_sage)) {
            $doc->delete();
        }
        if (!parent::delete()) {
            return false;
        }
        if ($ruta !== '' && is_file($ruta)) {
            @unlink($ruta);
        }
        return true;
    }
}
