<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

/**
 * Busca, entre las líneas de banco de Sage, la que corresponde a una operación
 * de un justificante. Puro: recibe la operación y las líneas ya leídas, y no
 * toca ni Sage ni la base de datos.
 *
 * Un movimiento del banco no siempre es una línea: una transferencia que paga
 * varias facturas son varias líneas 572 del mismo asiento, una por factura, y
 * una remesa o la Seguridad Social, igual. Por eso los candidatos son de tres
 * clases:
 *
 *   - `linea`: una línea sola;
 *   - `asiento`: todas las líneas del asiento en esa cuenta, sumadas;
 *   - `tercero`: las del asiento que son del mismo proveedor o cliente (el
 *     código que Sage pone en el comentario, «Pago Prov. 000113 Fra. 2329»),
 *     cuando el asiento mezcla varios.
 *
 * El importe ha de coincidir al céntimo, con el signo: un cargo del banco es
 * un haber de la 572 (o un debe negativo). La fecha puntúa: 100 el mismo día y
 * 10 menos por cada día de diferencia. Que la contraparte del justificante
 * aparezca en el asiento suma; que la línea tenga ya el documento de otro, resta.
 *
 * Las líneas que ya están enlazadas a otra operación nuestra no son candidatas.
 */
class Casador
{
    const TOLERANCIA = 0.005;

    const LINEA = 'linea';
    const ASIENTO = 'asiento';
    const TERCERO = 'tercero';
    const MANUAL = 'manual';

    const NINGUNO = 'ninguno';
    const UNICO = 'unico';
    const VARIOS = 'varios';

    /** Diferencia de puntuación con el segundo para dar el primero por bueno. */
    const VENTAJA = 20;

    const PUNTOS_CONTRAPARTE = 20;
    const PUNTOS_OCUPADA = -30;
    const PUNTOS_POR_DIA = 10;

    /** Línea con el documento de otro (no nuestro) en DocumentoAsociado. */
    const DOC_AJENO = 'ajeno';

    /** Línea ya enlazada a otra operación nuestra: no es candidata. */
    const DOC_ENLAZADA = 'enlazada';

    const MAX_CANDIDATOS = 20;

    /** Palabras que no distinguen a nadie: formas jurídicas y textos de Sage o del banco. */
    const PALABRAS_VACIAS = [
        'SL', 'SA', 'SLU', 'SAU', 'SLL', 'SC', 'CB', 'SCP', 'DE', 'DEL', 'LA', 'EL', 'LOS', 'LAS', 'Y', 'E', 'I',
        'CO', 'LTD', 'LIMITED', 'INC', 'GMBH', 'BV', 'SRL', 'SAS', 'SPA', 'AG', 'THE', 'AND', 'CIA', 'COMPANY',
        'SOCIEDAD', 'LIMITADA', 'ANONIMA', 'PAGO', 'PROV', 'FRA', 'COBRO', 'EFECTO', 'EFECTOS', 'TRANSFERENCIA',
        'RECIBO', 'ADEUDO', 'ABONO', 'CARGO', 'SEPA', 'BANCO', 'BANK', 'CUENTA', 'FACTURA', 'FACTURAS', 'NUM',
    ];

    /**
     * Los candidatos para una operación, del mejor al peor.
     *
     * @param array{fecha: string, importe: float, sentido: string, divisa?: string, contraparte?: string} $op
     * @param array<int, array<string, mixed>> $lineas líneas de banco normalizadas: MovPosicion, Ejercicio,
     *        Asiento, Fecha (Y-m-d), CodigoCuenta, CargoAbono (D/H), Importe, ImporteDivisa, CodigoDivisa,
     *        Comentario, TipoEntrada, documento ('' | ajeno | enlazada), contrapartes (string[])
     * @return array<int, array<string, mixed>>
     */
    public static function candidatos(array $op, array $lineas): array
    {
        $divisa = strtoupper((string) ($op['divisa'] ?? ''));
        $divisa = $divisa === '' ? 'EUR' : $divisa;
        $objetivo = self::netoOperacion((string) ($op['sentido'] ?? ''), (float) ($op['importe'] ?? 0));
        if (abs($objetivo) < self::TOLERANCIA || (string) ($op['fecha'] ?? '') === '') {
            return [];
        }

        // Las líneas que no se pueden comparar en la divisa de la operación, fuera.
        $utiles = [];
        foreach ($lineas as $l) {
            $neto = self::netoLinea($l, $divisa);
            if ($neto === null) {
                continue;
            }
            $l['_neto'] = $neto;
            $utiles[] = $l;
        }

        $candidatos = [];
        foreach (self::unidades($utiles) as $unidad) {
            if (abs($unidad['neto'] - $objetivo) > self::TOLERANCIA) {
                continue;
            }
            $c = self::candidato($unidad, $op);
            if ($c !== null) {
                $candidatos[$c['clave']] = $c;
            }
        }

        $candidatos = array_values($candidatos);
        usort($candidatos, function (array $a, array $b): int {
            return [$b['puntuacion'], $a['dias'], $a['lineas']] <=> [$a['puntuacion'], $b['dias'], $b['lineas']];
        });
        return array_slice($candidatos, 0, self::MAX_CANDIDATOS);
    }

    /**
     * El candidato de unas líneas elegidas a mano. Pueden ser de asientos
     * distintos (una liquidación de comisiones que el banco agrupa y Sage apunta
     * en un asiento por concepto), pero de una sola cuenta. Lleva el detalle de
     * cada línea (asiento, fecha, importe) para los Enlace, los asientos para el
     * literal y si la suma cuadra con la operación. No hace falta que cuadre:
     * eso lo pregunta la pantalla.
     *
     * @param array<int, array<string, mixed>> $lineas como en candidatos()
     * @return array<string, mixed>|null null sin líneas, de varias cuentas, en otra
     *         divisa o con alguna ya enlazada a otra operación nuestra
     */
    public static function manual(array $op, array $lineas): ?array
    {
        if ($lineas === [] || count(array_unique(array_column($lineas, 'CodigoCuenta'))) !== 1) {
            return null;
        }
        $divisa = strtoupper((string) ($op['divisa'] ?? ''));
        $divisa = $divisa === '' ? 'EUR' : $divisa;

        usort($lineas, function (array $a, array $b): int {
            return [$a['Fecha'], $a['Ejercicio'], $a['Asiento'], $a['Orden'] ?? 0]
                <=> [$b['Fecha'], $b['Ejercicio'], $b['Asiento'], $b['Orden'] ?? 0];
        });
        $detalle = [];
        $asientos = [];
        foreach ($lineas as &$l) {
            $neto = self::netoLinea($l, $divisa);
            if ($neto === null) {
                return null;
            }
            $l['_neto'] = $neto;
            $mp = strtoupper((string) $l['MovPosicion']);
            $asientos[] = (int) $l['Ejercicio'] . '/' . (int) $l['Asiento'];
            $detalle[$mp] = [
                'ejercicio' => (int) $l['Ejercicio'],
                'asiento' => (int) $l['Asiento'],
                'fecha' => (string) $l['Fecha'],
                'importe' => abs($neto),
                'comentario' => trim((string) ($l['Comentario'] ?? '')),
            ];
        }
        unset($l);

        $mps = array_keys($detalle);
        sort($mps);
        $c = self::candidato(self::unidad(self::MANUAL, 'M:' . substr(md5(implode(',', $mps)), 0, 16), $lineas), $op);
        if ($c === null) {
            return null;
        }
        $objetivo = self::netoOperacion((string) ($op['sentido'] ?? ''), (float) ($op['importe'] ?? 0));
        $neto = array_sum(array_column($lineas, '_neto'));
        $c['asientos'] = array_values(array_unique($asientos));
        $c['detalle'] = $detalle;
        $c['cuadra'] = abs($neto - $objetivo) <= self::TOLERANCIA;
        return $c;
    }

    /**
     * Qué hacer con los candidatos: ninguno, uno claro (el primero, si es el
     * único o saca VENTAJA al segundo) o varios. `automatico` dice si se puede
     * enlazar sin preguntar: uno claro, a $diasAutomatico días como mucho y sin
     * documento de otro en la línea.
     *
     * @param array<int, array<string, mixed>> $candidatos los de candidatos(), ya ordenados
     * @return array{decision: string, elegido: string, automatico: bool}
     */
    public static function decide(array $candidatos, int $diasAutomatico = 1): array
    {
        if ($candidatos === []) {
            return ['decision' => self::NINGUNO, 'elegido' => '', 'automatico' => false];
        }
        $primero = $candidatos[0];
        $claro = count($candidatos) === 1
            || ((int) $primero['puntuacion'] - (int) $candidatos[1]['puntuacion']) >= self::VENTAJA;
        if (!$claro) {
            return ['decision' => self::VARIOS, 'elegido' => '', 'automatico' => false];
        }
        return [
            'decision' => self::UNICO,
            'elegido' => (string) $primero['clave'],
            'automatico' => (int) $primero['dias'] <= $diasAutomatico && !$primero['ocupada'],
        ];
    }

    /** El importe con signo visto desde la cuenta del banco: lo que entra, positivo. */
    public static function netoOperacion(string $sentido, float $importe): float
    {
        return round($sentido === 'abono' ? abs($importe) : -abs($importe), 2);
    }

    /**
     * El importe con signo de una línea 572 en la divisa de la operación: un
     * debe suma (entra dinero) y un haber resta. En otra divisa, el importe en
     * divisa de la línea, si es de esa divisa; si no, no se puede comparar (null).
     */
    public static function netoLinea(array $l, string $divisa = 'EUR'): ?float
    {
        $signo = strtoupper((string) ($l['CargoAbono'] ?? '')) === 'D' ? 1 : -1;
        if ($divisa === 'EUR') {
            return round($signo * (float) ($l['Importe'] ?? 0), 2);
        }
        if (strtoupper(trim((string) ($l['CodigoDivisa'] ?? ''))) !== $divisa) {
            return null;
        }
        return round($signo * (float) ($l['ImporteDivisa'] ?? 0), 2);
    }

    /** El código de proveedor o cliente que Sage pone en el comentario («Pago Prov. 000113 Fra. 2329»), o vacío. */
    public static function tercero(string $comentario): string
    {
        return preg_match('/\b(?:Prov|Cli)\.?\s*(\d{3,})/i', $comentario, $m) ? $m[1] : '';
    }

    /**
     * Las contrapartidas de una línea de banco por su sitio en el asiento: las
     * que hay entre la línea de banco anterior y ella; si no hay ninguna, las
     * que hay entre ella y la siguiente. Para los asientos que repiten el mismo
     * comentario en todos los pagos (dividendos, nóminas hechas a mano).
     *
     * @param array<int, array{cuenta: string, comentario: string, orden: int}> $otras
     * @param int[] $ordenesBanco el orden de las líneas de banco del asiento
     * @return array<int, array{cuenta: string, comentario: string, orden: int}>
     */
    public static function bloque(array $otras, array $ordenesBanco, int $orden): array
    {
        $anterior = PHP_INT_MIN;
        $siguiente = PHP_INT_MAX;
        foreach ($ordenesBanco as $b) {
            if ($b < $orden && $b > $anterior) {
                $anterior = $b;
            }
            if ($b > $orden && $b < $siguiente) {
                $siguiente = $b;
            }
        }
        $antes = array_values(array_filter($otras, function ($o) use ($anterior, $orden) {
            return $o['orden'] > $anterior && $o['orden'] < $orden;
        }));
        if ($antes !== []) {
            return $antes;
        }
        return array_values(array_filter($otras, function ($o) use ($orden, $siguiente) {
            return $o['orden'] > $orden && $o['orden'] < $siguiente;
        }));
    }

    /**
     * ¿Comparten el nombre de la contraparte y alguno de los textos alguna
     * palabra que distinga (sin formas jurídicas ni textos genéricos)?
     *
     * @param string[] $textos
     */
    public static function coincideNombre(string $nombre, array $textos): bool
    {
        $buscadas = self::palabras($nombre);
        if ($buscadas === []) {
            return false;
        }
        foreach ($textos as $t) {
            if (array_intersect($buscadas, self::palabras((string) $t)) !== []) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] palabras de 3 letras o más, en mayúsculas y sin acentos, sin las vacías */
    public static function palabras(string $texto): array
    {
        $texto = strtr($texto, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e', 'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
            'ñ' => 'n', 'Ñ' => 'N', 'ç' => 'c', 'Ç' => 'C', '·' => '',
        ]);
        // «S.L.», «S.A.U.»: sin los puntos quedan como una palabra que se reconoce.
        $texto = strtoupper(str_replace('.', '', $texto));
        $palabras = preg_split('/[^A-Z0-9]+/', $texto, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $palabras = array_filter($palabras, function (string $p): bool {
            return strlen($p) >= 3 && !ctype_digit($p) && !in_array($p, self::PALABRAS_VACIAS, true);
        });
        return array_values(array_unique($palabras));
    }

    /**
     * Las unidades que se pueden casar: cada línea, cada asiento×cuenta con más
     * de una línea y, dentro de un asiento que mezcla terceros, cada tercero con
     * más de una línea.
     *
     * @return array<int, array{tipo: string, clave: string, lineas: array[], neto: float}>
     */
    private static function unidades(array $lineas): array
    {
        $unidades = [];
        $grupos = [];
        foreach ($lineas as $l) {
            $unidades[] = self::unidad(self::LINEA, 'L:' . strtoupper((string) $l['MovPosicion']), [$l]);
            $grupos[(int) $l['Ejercicio'] . '-' . (int) $l['Asiento'] . '-' . (string) $l['CodigoCuenta']][] = $l;
        }

        foreach ($grupos as $clave => $grupo) {
            if (count($grupo) < 2) {
                continue;
            }
            $unidades[] = self::unidad(self::ASIENTO, 'A:' . $clave, $grupo);

            $porTercero = [];
            foreach ($grupo as $l) {
                $porTercero[self::tercero((string) ($l['Comentario'] ?? ''))][] = $l;
            }
            if (count($porTercero) < 2) {
                continue;
            }
            foreach ($porTercero as $tercero => $sub) {
                if ($tercero !== '' && count($sub) > 1) {
                    $unidades[] = self::unidad(self::TERCERO, 'T:' . $clave . '-' . $tercero, $sub);
                }
            }
        }
        return $unidades;
    }

    private static function unidad(string $tipo, string $clave, array $lineas): array
    {
        $neto = 0.0;
        foreach ($lineas as $l) {
            $neto += (float) $l['_neto'];
        }
        return ['tipo' => $tipo, 'clave' => $clave, 'lineas' => $lineas, 'neto' => round($neto, 2)];
    }

    /** El candidato de una unidad que cuadra, o null si alguna línea ya está enlazada por nosotros. */
    private static function candidato(array $unidad, array $op): ?array
    {
        $ocupada = false;
        $fecha = '';
        $comentarios = [];
        $contrapartes = [];
        $tipos = [];
        foreach ($unidad['lineas'] as $l) {
            $doc = (string) ($l['documento'] ?? '');
            if ($doc === self::DOC_ENLAZADA) {
                return null;
            }
            $ocupada = $ocupada || $doc === self::DOC_AJENO;
            $fecha = max($fecha, (string) $l['Fecha']);
            $comentarios[] = trim((string) ($l['Comentario'] ?? ''));
            $tipos[] = trim((string) ($l['TipoEntrada'] ?? ''));
            foreach ((array) ($l['contrapartes'] ?? []) as $c) {
                $contrapartes[] = trim((string) $c);
            }
        }
        $comentarios = array_values(array_unique(array_filter($comentarios, 'strlen')));
        $contrapartes = array_values(array_unique(array_filter($contrapartes, 'strlen')));

        $dias = self::dias((string) $op['fecha'], $fecha);
        $coincide = self::coincideNombre((string) ($op['contraparte'] ?? ''), array_merge($contrapartes, $comentarios));
        $puntos = 100 - self::PUNTOS_POR_DIA * $dias
            + ($coincide ? self::PUNTOS_CONTRAPARTE : 0)
            + ($ocupada ? self::PUNTOS_OCUPADA : 0);

        $primera = $unidad['lineas'][0];
        return [
            'clave' => $unidad['clave'],
            'tipo' => $unidad['tipo'],
            'movposiciones' => array_map(function ($l) {
                return strtoupper((string) $l['MovPosicion']);
            }, $unidad['lineas']),
            'ejercicio' => (int) $primera['Ejercicio'],
            'asiento' => (int) $primera['Asiento'],
            'cuenta' => (string) $primera['CodigoCuenta'],
            'fecha' => $fecha,
            'dias' => $dias,
            'importe' => abs((float) $unidad['neto']),
            'lineas' => count($unidad['lineas']),
            'comentario' => implode(' · ', array_slice($comentarios, 0, 3)) . (count($comentarios) > 3 ? ' …' : ''),
            'tipo_entrada' => implode(',', array_unique(array_filter($tipos, 'strlen'))),
            'contrapartes' => $contrapartes,
            'coincide_contraparte' => $coincide,
            'ocupada' => $ocupada,
            'puntuacion' => $puntos,
        ];
    }

    private static function dias(string $a, string $b): int
    {
        $ta = strtotime(substr($a, 0, 10));
        $tb = strtotime(substr($b, 0, 10));
        if ($ta === false || $tb === false) {
            return 99;
        }
        return (int) round(abs($ta - $tb) / 86400);
    }
}
