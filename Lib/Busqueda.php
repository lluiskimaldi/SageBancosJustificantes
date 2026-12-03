<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Enlace;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Evento;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Operacion;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\BancosConta;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\DocumentoAsociado;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\Movimientos;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\PlanCuentas;

/**
 * Busca en Sage las líneas de banco de una operación: resuelve la cuenta por
 * el IBAN, lee las líneas del período, marca las que ya tienen documento
 * (nuestro o de otro), deja que el Casador elija y guarda los candidatos en la
 * operación. Si el candidato es claro y el ajuste lo permite, enlaza.
 *
 * Solo lee de Sage; escribir lo hace Enlazador.
 */
class Busqueda
{
    /**
     * Un PDF con más operaciones que estas no se enlaza nunca sin preguntar:
     * un listado que se escape a Clasificacion no puede ocupar líneas de Sage
     * por su cuenta.
     */
    const MAX_OPERACIONES_AUTOMATICO = 3;

    /**
     * Lo leído de Sage que no cambia de una operación a la siguiente dentro de
     * una pasada (cuentas del banco y líneas de un período): la cola busca
     * decenas de operaciones de las mismas cuentas y fechas. Qué línea tiene
     * documento no se guarda: eso sí cambia al enlazar. Se vacía al empezar
     * cada pasada (olvida()).
     *
     * @var array<string, array>
     */
    private static $memoria = [];

    public static function olvida(): void
    {
        self::$memoria = [];
    }

    /** @return array<string, string> CodigoCuenta → IBAN (BancosConta::ibanes()) */
    private static function ibanes(int $empresa): array
    {
        return self::$memoria['ibanes-' . $empresa] ?? (self::$memoria['ibanes-' . $empresa] = BancosConta::ibanes($empresa));
    }

    /**
     * @param string[] $cuentas
     * @return array<int, array<string, mixed>> Movimientos::lineasBanco()
     */
    private static function lineasBanco(int $empresa, array $cuentas, string $desde, string $hasta): array
    {
        $clave = 'lineas-' . $empresa . '-' . implode(',', $cuentas) . '-' . $desde . '-' . $hasta;
        return self::$memoria[$clave] ?? (self::$memoria[$clave] = Movimientos::lineasBanco($empresa, $cuentas, $desde, $hasta));
    }

    /**
     * @return array{decision: string, elegido: string, automatico: bool, candidatos: int, enlazada: bool}
     */
    public static function ejecuta(Operacion $o, string $nick, bool $permitirAutomatico = true): array
    {
        $vacio = ['decision' => Casador::NINGUNO, 'elegido' => '', 'automatico' => false, 'candidatos' => 0, 'enlazada' => false];
        if ($o->esEnlazada() || (string) $o->estado === Estado::OP_DESCARTADA) {
            return $vacio;
        }
        $empresa = (int) $o->CodigoEmpresa;

        $ibanes = self::ibanes($empresa);
        if (empty($o->codigocuenta)) {
            $cuenta = Cuentas::resuelve((string) $o->iban, (string) $o->cuenta_ultimos, $ibanes);
            if ($cuenta !== '') {
                $o->codigocuenta = $cuenta;
            }
        }

        $candidatos = self::candidatos($o, $empresa, array_keys($ibanes));
        $decision = Casador::decide($candidatos, Ajustes::diasAutomatico());

        $o->candidatos = json_encode($candidatos, JSON_UNESCAPED_UNICODE);
        $o->decision = $decision['decision'];
        $o->fecha_busqueda = date('Y-m-d H:i:s');
        $o->save();

        $resultado = $decision + ['candidatos' => count($candidatos), 'enlazada' => false];
        if ($permitirAutomatico && $decision['automatico'] && Ajustes::enlaceAutomatico() && self::pocasOperaciones($o)) {
            $r = Enlazador::enlaza($o, $decision['elegido'], $nick, false, true);
            $resultado['enlazada'] = $r === Enlazador::OK;
        }
        return $resultado;
    }

    /**
     * Los candidatos de Sage para la operación (Casador::candidatos()), con
     * documento y contrapartes rellenados.
     *
     * @param string[] $cuentasBanco cuentas de BancosConta, para buscar en todas si la operación no tiene
     * @return array<int, array<string, mixed>>
     */
    public static function candidatos(Operacion $o, int $empresa, array $cuentasBanco): array
    {
        $op = $o->paraCasador();
        if ($op['fecha'] === '' || $op['importe'] <= 0 || $op['sentido'] === '') {
            return [];
        }

        $margen = Ajustes::diasMargen();
        $desde = date('Y-m-d', strtotime($op['fecha'] . ' -' . $margen . ' days'));
        $hasta = date('Y-m-d', strtotime($op['fecha'] . ' +' . $margen . ' days'));
        $cuentas = empty($o->codigocuenta) ? $cuentasBanco : [(string) $o->codigocuenta];
        $lineas = self::lineasBanco($empresa, array_map('strval', $cuentas), $desde, $hasta);
        if ($lineas === []) {
            return [];
        }

        $lineas = self::marcaDocumentos($lineas, $empresa, (int) $o->id);

        $candidatos = Casador::candidatos($op, $lineas);
        if ($candidatos === []) {
            return [];
        }

        // Segunda pasada con los nombres de la contrapartida, solo de los asientos que cuadran.
        $asientos = [];
        foreach ($candidatos as $c) {
            $asientos[$c['ejercicio'] . '-' . $c['asiento']] = [$c['ejercicio'], $c['asiento']];
        }
        $contrapartidas = Movimientos::contrapartidas($empresa, array_values($asientos));
        $todas = [];
        foreach ($contrapartidas as $lineasAsiento) {
            $todas = array_merge($todas, array_column($lineasAsiento, 'cuenta'));
        }
        $nombres = PlanCuentas::nombres($empresa, $todas);
        $ordenesBanco = [];
        foreach ($lineas as $l) {
            $ordenesBanco[$l['Ejercicio'] . '-' . $l['Asiento']][] = (int) $l['Orden'];
        }
        foreach ($lineas as &$l) {
            $clave = $l['Ejercicio'] . '-' . $l['Asiento'];
            if (!isset($asientos[$clave])) {
                continue;
            }
            // En un asiento que paga a varios proveedores, a cada línea de banco le
            // toca la contrapartida con su mismo comentario («Pago Prov. 900498 Fra. 2531»).
            // Si el comentario no distingue y el asiento tiene varias líneas de banco
            // (dividendos, nóminas), las que la rodean; si no (cobros agrupados), todas.
            $otras = $contrapartidas[$clave] ?? [];
            $suyas = array_filter($otras, function ($o) use ($l) {
                return $l['Comentario'] !== '' && $o['comentario'] === $l['Comentario'];
            });
            if (($suyas === [] || count($suyas) === count($otras)) && count($ordenesBanco[$clave]) > 1) {
                $suyas = Casador::bloque($otras, $ordenesBanco[$clave], (int) $l['Orden']);
            }
            $cuentas = array_unique(array_column($suyas === [] ? $otras : $suyas, 'cuenta'));
            $l['contrapartes'] = array_values(array_unique(array_filter(array_map(function ($cuenta) use ($nombres) {
                return $nombres[$cuenta] ?? '';
            }, $cuentas), 'strlen')));
        }
        unset($l);

        return Casador::candidatos($op, $lineas);
    }

    /**
     * Las líneas de banco entre las que elegir a mano: las de la cuenta de la
     * operación (o de todas las del banco si no la tiene), $dias alrededor de su
     * fecha y del mismo sentido, con el documento marcado y el importe con signo
     * en `_neto`.
     *
     * @param string[] $cuentasBanco
     * @return array<int, array<string, mixed>>
     */
    public static function lineasParaElegir(Operacion $o, int $empresa, array $cuentasBanco, int $dias): array
    {
        $op = $o->paraCasador();
        if ($op['fecha'] === '' || $op['sentido'] === '') {
            return [];
        }
        $divisa = strtoupper($op['divisa']) ?: 'EUR';
        $entra = Casador::netoOperacion($op['sentido'], 1.0) > 0;
        $desde = date('Y-m-d', strtotime($op['fecha'] . ' -' . $dias . ' days'));
        $hasta = date('Y-m-d', strtotime($op['fecha'] . ' +' . $dias . ' days'));
        $cuentas = empty($o->codigocuenta) ? $cuentasBanco : [(string) $o->codigocuenta];

        $lineas = [];
        foreach (Movimientos::lineasBanco($empresa, $cuentas, $desde, $hasta) as $l) {
            // Fuera los asientos de apertura y cierre del ejercicio.
            if (in_array($l['TipoEntrada'], ['00', '99'], true)) {
                continue;
            }
            $neto = Casador::netoLinea($l, $divisa);
            if ($neto === null || abs($neto) < Casador::TOLERANCIA || ($neto > 0) !== $entra) {
                continue;
            }
            $l['_neto'] = $neto;
            $lineas[] = $l;
        }
        return $lineas === [] ? [] : self::marcaDocumentos($lineas, $empresa, (int) $o->id);
    }

    /**
     * Guarda en la operación el candidato de unas líneas elegidas a mano (leídas
     * de nuevo de Sage) y devuelve su clave, para enlazarlo como cualquier otro.
     * Vacío si no valen: no existen, no son de una cuenta del banco, son de
     * varias cuentas o alguna ya está enlazada a otra operación.
     *
     * @param string[] $movposiciones
     * @param string[] $cuentasBanco
     */
    public static function candidatoManual(Operacion $o, array $movposiciones, array $cuentasBanco): string
    {
        $empresa = (int) $o->CodigoEmpresa;
        $lineas = array_values(Movimientos::porPosicion($empresa, $movposiciones));
        if ($lineas === [] || count($lineas) !== count(array_unique($movposiciones))) {
            return '';
        }
        // array_keys() de BancosConta::ibanes() da enteros: se comparan como texto.
        $cuentasBanco = array_map('strval', $cuentasBanco);
        foreach ($lineas as $l) {
            if (!in_array($l['CodigoCuenta'], $cuentasBanco, true)) {
                return '';
            }
        }
        $c = Casador::manual($o->paraCasador(), self::marcaDocumentos($lineas, $empresa, (int) $o->id));
        if ($c === null) {
            return '';
        }

        // Al principio de la lista, en lugar de otra elección a mano anterior.
        $otros = array_filter($o->candidatosArray(), function ($x) {
            return ($x['tipo'] ?? '') !== Casador::MANUAL;
        });
        $o->candidatos = json_encode(array_merge([$c], array_values($otros)), JSON_UNESCAPED_UNICODE);
        $o->save();
        return (string) $c['clave'];
    }

    /**
     * El documento de cada línea: enlazada por otra operación nuestra, o con el
     * de otro en DocumentoAsociado.
     */
    private static function marcaDocumentos(array $lineas, int $empresa, int $idoperacion): array
    {
        $mps = array_column($lineas, 'MovPosicion');
        $nuestras = Enlace::operacionesDe($empresa, $mps);
        $rutas = DocumentoAsociado::rutas($mps);
        foreach ($lineas as &$l) {
            $mp = $l['MovPosicion'];
            if (isset($nuestras[$mp]) && $nuestras[$mp] !== $idoperacion) {
                $l['documento'] = Casador::DOC_ENLAZADA;
            } elseif (isset($rutas[$mp]) && $rutas[$mp] !== '') {
                $l['documento'] = Casador::DOC_AJENO;
            }
        }
        unset($l);
        return $lineas;
    }

    /** ¿El justificante de la operación tiene pocas operaciones (MAX_OPERACIONES_AUTOMATICO)? */
    private static function pocasOperaciones(Operacion $o): bool
    {
        $j = $o->justificante();
        return $j !== null && count($j->operacionesArray()) <= self::MAX_OPERACIONES_AUTOMATICO;
    }

    /** Vuelve a buscar una operación a mano y deja el evento. */
    public static function manual(Operacion $o, string $nick): array
    {
        // Quien pulsa «Buscar» quiere lo que hay ahora en Sage.
        self::olvida();
        $r = self::ejecuta($o, $nick, false);
        $j = $o->justificante();
        if ($j !== null) {
            $j->evento(Evento::BUSQUEDA, $nick, ['decision' => $r['decision'], 'candidatos' => $r['candidatos']], '', '', (int) $o->id);
        }
        Tools::log('SageBancosJustificantes')->info('Búsqueda manual (operación ' . $o->id . '): ' . $r['decision']);
        return $r;
    }
}
