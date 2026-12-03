<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Model;

use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Core\Model\Base\ModelClass;
use FacturaScripts\Core\Model\Base\ModelTrait;

/**
 * Una línea de banco de Sage (MovPosicion de Movimientos) enlazada a una
 * operación de un justificante, con la ruta que escribimos en su
 * DocumentoAsociado. Una operación puede tener varias (una transferencia que
 * paga varias facturas); una línea, solo una operación (UNIQUE).
 */
class Enlace extends ModelClass
{
    use ModelTrait;

    /** @var int */
    public $id;

    /** @var string */
    public $creationdate;

    /** @var int */
    public $idoperacion;

    /** @var int */
    public $CodigoEmpresa;

    /** @var string GUID en mayúsculas, sin llaves */
    public $movposicion;

    /** @var int */
    public $ejercicio;

    /** @var int */
    public $asiento;

    /** @var string */
    public $codigocuenta;

    /** @var float */
    public $importe;

    /** @var string */
    public $fecha;

    /** @var string */
    public $comentario;

    /** @var string la ruta escrita en DocumentoAsociado: lo que dice que la fila de Sage es nuestra */
    public $ruta;

    public function clear()
    {
        parent::clear();
        $this->creationdate = date(self::DATETIME_STYLE);
        $this->importe = 0.0;
    }

    public static function primaryColumn(): string
    {
        return 'id';
    }

    public static function tableName(): string
    {
        return 'sagebancosjustificantes_enlaces';
    }

    /** @return self[] */
    public static function deOperacion(int $idoperacion): array
    {
        return (new self())->all([new DataBaseWhere('idoperacion', $idoperacion)], ['id' => 'ASC'], 0, 0);
    }

    /**
     * Qué operación tiene enlazada cada línea, para las que tengan alguna.
     *
     * @param string[] $movposiciones
     * @return array<string, int> MovPosicion → idoperacion
     */
    public static function operacionesDe(int $empresa, array $movposiciones): array
    {
        $mapa = [];
        foreach (array_chunk(array_values(array_unique($movposiciones)), 200) as $trozo) {
            $enlaces = (new self())->all([
                new DataBaseWhere('CodigoEmpresa', $empresa),
                new DataBaseWhere('movposicion', implode(',', $trozo), 'IN'),
            ], [], 0, 0);
            foreach ($enlaces as $e) {
                $mapa[(string) $e->movposicion] = (int) $e->idoperacion;
            }
        }
        return $mapa;
    }

    /**
     * De una empresa, para el vigilante, por id a partir de $despuesDe: el
     * vigilante borra enlaces mientras recorre, y con offset se saltaría filas.
     *
     * @return self[]
     */
    public static function deEmpresa(int $empresa, int $despuesDe = 0, int $limit = 500): array
    {
        return (new self())->all([
            new DataBaseWhere('CodigoEmpresa', $empresa),
            new DataBaseWhere('id', $despuesDe, '>'),
        ], ['id' => 'ASC'], 0, $limit);
    }
}
