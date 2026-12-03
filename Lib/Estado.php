<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

/**
 * Estados de un justificante (el fichero) y de cada una de sus operaciones.
 *
 * Justificante:
 *
 *   SUBIDO ──lectura IA──▶ PENDIENTE ──todas las operaciones resueltas──▶ ENLAZADO
 *     │                       ▲                                              │
 *     └──▶ BORRADO            └────────────── desenlace / vigilante ─────────┘
 *
 * El estado del justificante se deriva del de sus operaciones (derivado()): no
 * se elige. Una lectura fallida no es un estado: se queda SUBIDO con el error
 * y el cron reintenta.
 *
 * Operación: PENDIENTE (sin enlazar: ningún candidato o varios), ENLAZADA o
 * DESCARTADA (no se quiere enlazar: un duplicado, una operación anulada).
 */
class Estado
{
    const SUBIDO = 'SUBIDO';
    const PENDIENTE = 'PENDIENTE';
    const ENLAZADO = 'ENLAZADO';
    const BORRADO = 'BORRADO';

    const OP_PENDIENTE = 'PENDIENTE';
    const OP_ENLAZADA = 'ENLAZADA';
    const OP_DESCARTADA = 'DESCARTADA';

    /** @var array<string, string[]> de → adónde puede ir */
    const TRANSICIONES = [
        self::SUBIDO => [self::PENDIENTE, self::ENLAZADO, self::BORRADO],
        self::PENDIENTE => [self::ENLAZADO, self::BORRADO],
        self::ENLAZADO => [self::PENDIENTE],
        self::BORRADO => [self::SUBIDO],
    ];

    /** Estados que piden trabajo. */
    const PENDIENTES = [self::SUBIDO, self::PENDIENTE];

    const OPERACION = [self::OP_PENDIENTE, self::OP_ENLAZADA, self::OP_DESCARTADA];

    public static function puede(string $de, string $a): bool
    {
        return in_array($a, self::TRANSICIONES[$de] ?? [], true);
    }

    public static function existe(string $estado): bool
    {
        return isset(self::TRANSICIONES[$estado]);
    }

    public static function existeOperacion(string $estado): bool
    {
        return in_array($estado, self::OPERACION, true);
    }

    /** @return string[] */
    public static function todos(): array
    {
        return array_keys(self::TRANSICIONES);
    }

    /**
     * El estado que toca a un justificante leído según sus operaciones:
     * ENLAZADO si todas están enlazadas o descartadas y al menos una enlazada;
     * PENDIENTE en cualquier otro caso (también sin operaciones).
     *
     * @param string[] $estadosOperaciones
     */
    public static function derivado(array $estadosOperaciones): string
    {
        if ($estadosOperaciones === [] || in_array(self::OP_PENDIENTE, $estadosOperaciones, true)) {
            return self::PENDIENTE;
        }
        return in_array(self::OP_ENLAZADA, $estadosOperaciones, true) ? self::ENLAZADO : self::PENDIENTE;
    }

    /** Clave de traducción de la etiqueta del justificante. */
    public static function etiqueta(string $estado): string
    {
        return 'sagebancosjustificantes-estado-' . strtolower($estado);
    }

    /** Clave de traducción de la etiqueta de una operación. */
    public static function etiquetaOperacion(string $estado): string
    {
        return 'sagebancosjustificantes-operacion-' . strtolower($estado);
    }

    /** Clase Bootstrap del badge (sirve para los dos). */
    public static function color(string $estado): string
    {
        switch ($estado) {
            case self::PENDIENTE:
                return 'warning';
            case self::ENLAZADO:
            case self::OP_ENLAZADA:
                return 'success';
            case self::SUBIDO:
                return 'primary';
            default:
                return 'secondary';
        }
    }

    public static function icono(string $estado): string
    {
        switch ($estado) {
            case self::SUBIDO:
                return 'fas fa-hourglass-half text-primary';
            case self::PENDIENTE:
                return 'fas fa-user-edit text-warning';
            case self::ENLAZADO:
                return 'fas fa-check text-success';
            case self::BORRADO:
                return 'fas fa-trash text-secondary';
            default:
                return 'fas fa-circle text-muted';
        }
    }
}
