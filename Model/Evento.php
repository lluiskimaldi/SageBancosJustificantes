<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Model;

use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Core\Model\Base\ModelClass;
use FacturaScripts\Core\Model\Base\ModelTrait;
use FacturaScripts\Core\Tools;

/**
 * Algo que le ha pasado a un justificante o a una de sus operaciones: un cambio
 * de estado, una lectura, una búsqueda en Sage, un enlace o un desenlace. Es el
 * historial de la ficha.
 */
class Evento extends ModelClass
{
    use ModelTrait;

    const ESTADO = 'ESTADO';
    const EXTRACCION = 'EXTRACCION';
    const BUSQUEDA = 'BUSQUEDA';
    const ENLACE = 'ENLACE';
    const DESENLACE = 'DESENLACE';
    const CORRECCION = 'CORRECCION';
    const SAGE = 'SAGE';

    /** @var int */
    public $id;

    /** @var string */
    public $creationdate;

    /** @var int */
    public $idjustificante;

    /** @var int|null */
    public $idoperacion;

    /** @var string */
    public $nick;

    /** @var string */
    public $tipo;

    /** @var string */
    public $estado_de;

    /** @var string */
    public $estado_a;

    /** @var string texto libre o JSON */
    public $detalle;

    public function clear()
    {
        parent::clear();
        $this->creationdate = date(self::DATETIME_STYLE);
    }

    public static function primaryColumn(): string
    {
        return 'id';
    }

    public static function tableName(): string
    {
        return 'sagebancosjustificantes_eventos';
    }

    public function test(): bool
    {
        $this->nick = Tools::noHtml($this->nick);
        $this->tipo = Tools::noHtml($this->tipo);
        return parent::test();
    }

    /** @return self[] del más reciente al más antiguo */
    public static function deJustificante(int $idjustificante, int $limit = 200): array
    {
        return (new self())->all([new DataBaseWhere('idjustificante', $idjustificante)], ['id' => 'DESC'], 0, $limit);
    }

    /** El detalle como array si era JSON, o vacío. */
    public function detalleArray(): array
    {
        $d = json_decode((string) $this->detalle, true);
        return is_array($d) ? $d : [];
    }
}
