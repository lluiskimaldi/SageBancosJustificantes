<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Model;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Core\Model\Base\ModelClass;
use FacturaScripts\Core\Model\Base\ModelTrait;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Estado;

/**
 * Una operación de un justificante (un PDF puede traer varias): lo leído, la
 * cuenta del banco en Sage, los candidatos de la última búsqueda y, si está
 * enlazada, qué se enlazó. Las líneas de Sage enlazadas están en Enlace.
 *
 * fecha, importe, sentido y codigocuenta son lo que manda para buscar: salen
 * de la lectura y quien gestiona los puede corregir.
 */
class Operacion extends ModelClass
{
    use ModelTrait;

    /** @var int */
    public $id;

    /** @var string */
    public $creationdate;

    /** @var int */
    public $idjustificante;

    /** @var int */
    public $CodigoEmpresa;

    /** @var int posición en el documento, desde 1 */
    public $orden;

    /** @var string Estado::OP_* */
    public $estado;

    // Lo leído (y corregible).
    public $tipo;
    public $fecha;
    public $fecha_valor;
    public $importe;
    public $divisa;
    public $sentido;
    public $iban;
    public $cuenta_ultimos;
    public $codigocuenta;
    public $contraparte_nombre;
    public $contraparte_nif;
    public $contraparte_iban;
    public $concepto;
    public $referencia;
    public $paginas;

    // Búsqueda en Sage.
    /** @var string|null Casador::NINGUNO | UNICO | VARIOS */
    public $decision;

    /** @var string|null JSON con los candidatos de la última búsqueda */
    public $candidatos;

    /** @var string|null */
    public $fecha_busqueda;

    // Enlace.
    /** @var string|null clave del candidato enlazado */
    public $enlace_clave;

    /** @var string|null «Asiento 2026/14600 · 2 líneas · 572000000004» */
    public $enlace_resumen;

    /** @var string|null */
    public $fecha_enlace;

    /** @var string|null */
    public $nick_enlace;

    public function clear()
    {
        parent::clear();
        $this->creationdate = date(self::DATETIME_STYLE);
        $this->estado = Estado::OP_PENDIENTE;
        $this->importe = 0.0;
        $this->orden = 0;
    }

    public static function primaryColumn(): string
    {
        return 'id';
    }

    public static function tableName(): string
    {
        return 'sagebancosjustificantes_operaciones';
    }

    public function test(): bool
    {
        foreach (['tipo', 'divisa', 'sentido', 'iban', 'cuenta_ultimos', 'codigocuenta', 'contraparte_nombre',
            'contraparte_nif', 'contraparte_iban', 'concepto', 'referencia', 'paginas'] as $campo) {
            $this->{$campo} = Tools::noHtml((string) $this->{$campo});
        }
        $this->contraparte_nombre = mb_substr((string) $this->contraparte_nombre, 0, 150);
        $this->referencia = mb_substr((string) $this->referencia, 0, 100);
        $this->iban = mb_substr((string) $this->iban, 0, 50);
        $this->contraparte_iban = mb_substr((string) $this->contraparte_iban, 0, 50);
        $this->contraparte_nif = mb_substr((string) $this->contraparte_nif, 0, 30);
        $this->cuenta_ultimos = mb_substr((string) $this->cuenta_ultimos, 0, 10);
        $this->tipo = mb_substr((string) $this->tipo, 0, 30);
        $this->paginas = mb_substr((string) $this->paginas, 0, 20);
        $this->divisa = strtoupper(mb_substr((string) $this->divisa, 0, 3));

        if (!Estado::existeOperacion((string) $this->estado)) {
            Tools::log()->warning('sagebancosjustificantes-estado-invalido', ['%estado%' => (string) $this->estado]);
            return false;
        }
        return parent::test();
    }

    /** @return array<int, array<string, mixed>> */
    public function candidatosArray(): array
    {
        $c = json_decode((string) $this->candidatos, true);
        return is_array($c) ? $c : [];
    }

    /** El candidato con esta clave de la última búsqueda, o null. */
    public function candidato(string $clave): ?array
    {
        foreach ($this->candidatosArray() as $c) {
            if ((string) ($c['clave'] ?? '') === $clave) {
                return $c;
            }
        }
        return null;
    }

    /**
     * La fecha de la operación en Y-m-d (o la de valor si no hay), o vacío. El
     * modelo la carga como d-m-Y (DATE_STYLE de FacturaScripts).
     */
    public function fechaIso(): string
    {
        $fecha = (string) ($this->fecha ?: $this->fecha_valor);
        $t = $fecha === '' ? false : strtotime($fecha);
        return $t === false ? '' : date('Y-m-d', $t);
    }

    /** La operación tal como la quiere el Casador. */
    public function paraCasador(): array
    {
        return [
            'fecha' => $this->fechaIso(),
            'importe' => (float) $this->importe,
            'sentido' => (string) $this->sentido,
            'divisa' => (string) $this->divisa,
            'contraparte' => (string) $this->contraparte_nombre,
        ];
    }

    public function justificante(): ?Justificante
    {
        $j = new Justificante();
        return $j->loadFromCode((int) $this->idjustificante) ? $j : null;
    }

    /** @return Enlace[] */
    public function enlaces(): array
    {
        return empty($this->id) ? [] : Enlace::deOperacion((int) $this->id);
    }

    public function esEnlazada(): bool
    {
        return (string) $this->estado === Estado::OP_ENLAZADA;
    }

    /** @return self[] de un justificante, en el orden del documento */
    public static function deJustificante(int $idjustificante): array
    {
        return (new self())->all([new DataBaseWhere('idjustificante', $idjustificante)], ['orden' => 'ASC', 'id' => 'ASC'], 0, 0);
    }

    /**
     * Pendientes de enlazar cuya última búsqueda es anterior a $antesDe (o no
     * se han buscado nunca), de justificantes que no están borrados.
     *
     * @param array{0: string, 1: string}|null $antiguas [creada antes de, última búsqueda antes de] (strtotime):
     *        las operaciones creadas antes de la primera solo entran si su última búsqueda es
     *        anterior a la segunda. null = todas igual
     * @return self[]
     */
    public static function porBuscar(string $antesDe, int $limit, ?array $antiguas = null): array
    {
        $model = new self();
        $momento = function (string $cuando): string {
            return "'" . date('Y-m-d H:i:s', strtotime($cuando)) . "'";
        };
        $sql = 'SELECT o.id FROM ' . self::tableName() . ' o'
            . ' JOIN ' . Justificante::tableName() . ' j ON j.id = o.idjustificante'
            . " WHERE o.estado = '" . Estado::OP_PENDIENTE . "'"
            . " AND j.estado = '" . Estado::PENDIENTE . "'"
            . ' AND (o.fecha_busqueda IS NULL OR o.fecha_busqueda < ' . $momento($antesDe) . ')'
            . ($antiguas === null ? '' : ' AND (o.fecha_busqueda IS NULL OR o.creationdate >= ' . $momento($antiguas[0])
                . ' OR o.fecha_busqueda < ' . $momento($antiguas[1]) . ')')
            . ' ORDER BY o.fecha_busqueda ASC, o.id ASC';
        $ids = array_column((new DataBase())->selectLimit($sql, $limit), 'id');
        if ($ids === []) {
            return [];
        }
        return $model->all([new DataBaseWhere('id', implode(',', $ids), 'IN')], ['id' => 'ASC'], 0, 0);
    }

    /** Borra también sus enlaces locales (los de Sage los quita Enlazador antes). */
    public function delete(): bool
    {
        foreach ($this->enlaces() as $e) {
            $e->delete();
        }
        return parent::delete();
    }
}
