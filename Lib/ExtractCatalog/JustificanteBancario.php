<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib\ExtractCatalog;

use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\Aviso;
use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\TipoBase;
use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\Validadores\Fechas;
use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\Validadores\Iban;
use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\Validadores\Importes;

/**
 * Justificante bancario: el comprobante que da el banco de una operación de
 * nuestra cuenta (transferencia emitida o recibida, recibo domiciliado,
 * comisión, cuota de préstamo, impuesto, remesa...). Un PDF puede traer varios
 * justificantes, uno por operación: se extraen todos en `operaciones`.
 *
 * Lo que importa para encontrar la línea del banco en Sage es nuestra cuenta
 * (IBAN), la fecha, el importe y el sentido (cargo o abono). La contraparte y
 * el concepto sirven para desempatar.
 *
 * SageAIDocumentExtract lo descubre solo en Lib/ExtractCatalog/ de este plugin;
 * la tarea de IA es sageaidocumentextract.justificante_bancario.
 */
class JustificanteBancario extends TipoBase
{
    const CLAVE = 'justificante_bancario';

    const TIPOS_OPERACION = [
        'transferencia_emitida', 'transferencia_recibida', 'recibo_domiciliado', 'pago_tarjeta',
        'comision', 'prestamo', 'impuesto', 'nomina', 'seguridad_social', 'remesa_pagos',
        'remesa_cobros', 'traspaso', 'cheque', 'divisas', 'otro',
    ];

    const CARGO = 'cargo';
    const ABONO = 'abono';

    /** Comprobante de una o varias operaciones concretas. */
    const CLASE_JUSTIFICANTE = 'justificante';

    /** Extracto, detalle o consulta de movimientos: un listado sin validez de justificante. */
    const CLASE_EXTRACTO = 'extracto';

    const CLASE_OTRO = 'otro';

    public function clave(): string
    {
        return self::CLAVE;
    }

    /** 2: clase_documento, para reconocer los extractos. */
    public function version(): int
    {
        return 2;
    }

    /** Los bancos juntan a veces un mes de justificantes en un solo PDF. */
    public function maxPaginas(): int
    {
        return 40;
    }

    protected function campos(): array
    {
        $texto = ['type' => 'string'];
        $fecha = ['type' => 'string', 'description' => 'YYYY-MM-DD; vacío si no consta'];

        $contraparte = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'nombre' => ['type' => 'string', 'description' => 'Beneficiario si pagamos nosotros; ordenante si cobramos; emisor del recibo en un adeudo'],
                'nif' => $texto,
                'iban' => ['type' => 'string', 'description' => 'IBAN o número de cuenta de la contraparte, tal como aparece'],
                'bic' => $texto,
            ],
            'required' => ['nombre', 'nif', 'iban', 'bic'],
        ];

        $detalle = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'nombre' => $texto,
                'referencia' => ['type' => 'string', 'description' => 'Factura, recibo o referencia de la línea'],
                'importe' => ['type' => 'number'],
            ],
            'required' => ['nombre', 'referencia', 'importe'],
        ];

        $operacion = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'tipo' => ['type' => 'string', 'enum' => self::TIPOS_OPERACION],
                'fecha_operacion' => ['type' => 'string', 'description' => 'YYYY-MM-DD. Fecha de ejecución, operación o cargo/abono en cuenta; si solo hay fecha de orden, esa'],
                'fecha_valor' => $fecha,
                'importe' => ['type' => 'number', 'description' => 'Importe de la operación en positivo, sin signo, sin comisiones aparte'],
                'divisa' => ['type' => 'string', 'description' => 'ISO 4217 del importe'],
                'sentido' => ['type' => 'string', 'enum' => [self::CARGO, self::ABONO], 'description' => 'Visto desde NUESTRA cuenta: cargo = sale dinero, abono = entra dinero'],
                'cuenta_iban' => ['type' => 'string', 'description' => 'IBAN de NUESTRA cuenta (la que se carga o se abona), sin espacios; si está enmascarado, tal cual con los asteriscos'],
                'cuenta_ultimos' => ['type' => 'string', 'description' => 'Las 4 últimas cifras de NUESTRA cuenta'],
                'contraparte' => $contraparte,
                'concepto' => ['type' => 'string', 'description' => 'Concepto u observaciones de la operación, completo'],
                'referencia' => ['type' => 'string', 'description' => 'Referencia o número de la operación que da el banco'],
                'comisiones' => ['type' => 'number', 'description' => 'Comisiones y gastos cobrados aparte por esta operación; 0 si no hay'],
                'detalle' => [
                    'type' => 'array',
                    'description' => 'Solo en remesas o pagos múltiples: una entrada por beneficiario o recibo; lista vacía si es una operación simple',
                    'items' => $detalle,
                ],
                'paginas' => ['type' => 'string', 'description' => 'Páginas del PDF donde está este justificante: «1», «2-3»'],
            ],
            'required' => [
                'tipo', 'fecha_operacion', 'fecha_valor', 'importe', 'divisa', 'sentido', 'cuenta_iban',
                'cuenta_ultimos', 'contraparte', 'concepto', 'referencia', 'comisiones', 'detalle', 'paginas',
            ],
        ];

        return [
            'clase_documento' => [
                'type' => 'string',
                'enum' => [self::CLASE_JUSTIFICANTE, self::CLASE_EXTRACTO, self::CLASE_OTRO],
                'description' => 'justificante = comprobante de una operación concreta (o varios comprobantes, uno por operación); '
                    . 'extracto = extracto, detalle de operaciones, consulta o listado de movimientos de la cuenta; otro = cualquier otra cosa',
            ],
            'banco' => ['type' => 'string', 'description' => 'Nombre de la entidad bancaria que emite el justificante'],
            'operaciones' => [
                'type' => 'array',
                'description' => 'Una entrada por justificante u operación del documento, en orden',
                'items' => $operacion,
            ],
        ];
    }

    public function instrucciones(): string
    {
        return 'Debería ser uno o varios justificantes bancarios (comprobante de transferencia, adeudo de recibo, aviso de cargo o de abono, liquidación de préstamo, pago de impuestos, remesa) '
            . 'emitidos por un banco sobre una cuenta de NUESTRA empresa, que es el titular de la cuenta. '
            . 'Antes de nada, di en \'clase_documento\' qué es: un extracto, «detalle de operaciones», «detall d\'operacions», consulta o listado de movimientos de la cuenta '
            . '(muchas operaciones seguidas, a menudo con columna de saldo y saldo anterior) es \'extracto\' y NO es un justificante, aunque lo emita el banco; '
            . 'un comprobante de una operación concreta es \'justificante\'. Extrae las operaciones igualmente en los dos casos. '
            . 'En la cabecera, el emisor es el banco y el receptor somos nosotros (el titular); el total es la suma de los importes de las operaciones; '
            . 'deja vacío el IBAN del emisor y del receptor de la cabecera: nuestra cuenta va en \'cuenta_iban\' de cada operación. '
            . 'Crea UNA entrada en \'operaciones\' por cada justificante u operación, en el orden del documento, sin fusionarlas ni repetirlas: '
            . 'si una página es la copia o el reverso de otra, no la dupliques. '
            . 'El \'sentido\' se mira SIEMPRE desde nuestra cuenta: una transferencia que ordenamos, un recibo que nos cargan, una comisión o una cuota son \'cargo\'; '
            . 'una transferencia que recibimos o un abono de remesa son \'abono\'. '
            . 'El \'importe\' es el de la operación, en positivo; si el banco cobra comisiones aparte, ponlas en \'comisiones\' y no las sumes al importe. '
            . 'La \'contraparte\' es el beneficiario cuando pagamos y el ordenante cuando cobramos; en un recibo domiciliado, el acreedor que lo emite. '
            . 'En \'cuenta_iban\' va el IBAN de nuestra cuenta, no el de la contraparte; si aparece enmascarado (ES12 **** **** 1234), cópialo con los asteriscos y pon las cuatro últimas cifras en \'cuenta_ultimos\'. '
            . 'En una remesa o pago múltiple, el importe es el total cargado o abonado y \'detalle\' lleva una entrada por beneficiario o recibo.';
    }

    protected function validaPropio(array $d): array
    {
        $avisos = [];
        if ((string) ($d['clase_documento'] ?? '') === self::CLASE_EXTRACTO) {
            $avisos[] = Aviso::peligro('es_extracto', 'Es un extracto o detalle de movimientos, no un justificante.');
        }
        $ops = is_array($d['operaciones'] ?? null) ? $d['operaciones'] : [];
        if ($ops === []) {
            $avisos[] = Aviso::peligro('sin_operaciones', 'No se ha extraído ninguna operación.');
            return $avisos;
        }

        foreach (array_values($ops) as $i => $op) {
            $n = 'Operación ' . ($i + 1) . ': ';
            $fecha = (string) ($op['fecha_operacion'] ?? '');
            if ($fecha === '' && (string) ($op['fecha_valor'] ?? '') === '') {
                $avisos[] = Aviso::peligro('operacion_sin_fecha', $n . 'sin fecha.');
            } elseif ($fecha !== '' && !Fechas::esIso($fecha)) {
                $avisos[] = Aviso::aviso('operacion_fecha_invalida', $n . 'la fecha «' . $fecha . '» no es YYYY-MM-DD.');
            }
            if ((float) ($op['importe'] ?? 0) <= 0) {
                $avisos[] = Aviso::peligro('operacion_sin_importe', $n . 'sin importe.');
            }
            if (!in_array((string) ($op['sentido'] ?? ''), [self::CARGO, self::ABONO], true)) {
                $avisos[] = Aviso::aviso('operacion_sin_sentido', $n . 'no se sabe si es cargo o abono.');
            }
            $iban = (string) ($op['cuenta_iban'] ?? '');
            if ($iban !== '' && strpos($iban, '*') === false && !Iban::esValido($iban)) {
                $avisos[] = Aviso::aviso('operacion_iban_invalido', $n . 'el IBAN de la cuenta no pasa el dígito de control.');
            }
            if ($iban === '' && (string) ($op['cuenta_ultimos'] ?? '') === '') {
                $avisos[] = Aviso::aviso('operacion_sin_cuenta', $n . 'no consta la cuenta.');
            }
            $detalle = is_array($op['detalle'] ?? null) ? $op['detalle'] : [];
            if ($detalle !== []) {
                $suma = array_sum(array_map(function ($l) {
                    return (float) ($l['importe'] ?? 0);
                }, $detalle));
                if (!Importes::iguales($suma, (float) ($op['importe'] ?? 0), 2)) {
                    $avisos[] = Aviso::aviso('operacion_detalle_descuadrado', $n . 'el detalle suma ' . number_format($suma, 2, ',', '.') . ' y el importe es ' . number_format((float) ($op['importe'] ?? 0), 2, ',', '.') . '.');
                }
            }
        }
        return $avisos;
    }
}
