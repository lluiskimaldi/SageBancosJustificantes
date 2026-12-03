<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\SageModel;

use FacturaScripts\Plugins\SageCore\Lib\Db\SageDb;
use FacturaScripts\Plugins\SageGateway\Lib\Db\Operations\DocumentosAsociados\SageDocumentoAsociado;
use RuntimeException;

/**
 * El documento asociado a una línea de asiento de Sage (tabla
 * DocumentoAsociado): lo que hace que Sage muestre «Ver Documento» en la línea
 * del banco y abra el justificante.
 *
 * La clave primaria es solo MovPosicion: una línea, un documento. Lo que dice
 * que una fila es nuestra es la ruta que escribimos, no el tipo (se escribe
 * vacío, como la mayoría de las que hace la pantalla de Sage).
 *
 * **Escribir va por SageGateway** (`SageDocumentoAsociado`, claves
 * `DocumentosAsociados.enlazar`, `.enlazar.sustituir` y `.desenlazar`): aquí
 * solo se lee y se traduce la respuesta del gateway. Importar siempre por este
 * namespace: SageCore y otros plugins tienen clases con el mismo nombre.
 */
class DocumentoAsociado
{
    const INSERTA = 'inserta';
    const ACTUALIZA = 'actualiza';
    const NADA = 'nada';
    const OCUPADA = 'ocupada';

    /** CodigoTipoDocumento de las filas que escribimos: sin tipo (el catálogo no tiene uno de banco). */
    const TIPO = '';

    private const DECISIONES = [
        'insertado' => self::INSERTA,
        'actualizado' => self::ACTUALIZA,
        'sin_cambios' => self::NADA,
        'ocupado' => self::OCUPADA,
    ];

    /**
     * Las rutas que tienen estas líneas, para las que tengan documento.
     *
     * @param string[] $movposiciones
     * @return array<string, string> MovPosicion (mayúsculas) → PathUbicacion
     */
    public static function rutas(array $movposiciones, ?SageDb $db = null): array
    {
        $rutas = [];
        foreach (array_chunk(array_values(array_unique($movposiciones)), 200) as $trozo) {
            $filas = ($db ?? new SageDb())->fetchAll(
                'SELECT MovPosicion, PathUbicacion FROM DocumentoAsociado'
                . ' WHERE MovPosicion IN (' . implode(',', array_fill(0, count($trozo), '?')) . ')',
                $trozo
            );
            foreach ($filas as $f) {
                $rutas[strtoupper((string) $f->MovPosicion)] = trim((string) $f->PathUbicacion);
            }
        }
        return $rutas;
    }

    /**
     * Escribe la ruta en la línea por SageGateway. Si hay la de otro, solo la
     * sustituye con permiso ($sustituir). Devuelve la decisión aplicada: con
     * OCUPADA no se ha tocado nada.
     *
     * @throws RuntimeException si el gateway rechaza la operación
     */
    public static function escribe(int $empresa, string $movPosicion, string $ruta, string $rutaNuestra, string $parrafo, bool $sustituir): string
    {
        $res = (new SageDocumentoAsociado($empresa))
            ->enlazar($movPosicion, $ruta, $rutaNuestra, $parrafo, self::TIPO, $sustituir);

        $decision = self::DECISIONES[$res['accion'] ?? ''] ?? null;
        if ($decision === null || ($res['ok'] === false && $decision !== self::OCUPADA)) {
            throw new RuntimeException((string) $res['message']);
        }
        return $decision;
    }

    /**
     * Quita la fila por SageGateway, solo si todavía es la nuestra. Devuelve si
     * se ha borrado.
     *
     * @throws RuntimeException si el gateway rechaza la operación
     */
    public static function quita(int $empresa, string $movPosicion, string $rutaNuestra): bool
    {
        if ($rutaNuestra === '') {
            return false;
        }
        $res = (new SageDocumentoAsociado($empresa))->desenlazar($movPosicion, $rutaNuestra);
        if ($res['ok'] === false) {
            throw new RuntimeException((string) $res['message']);
        }
        return ($res['accion'] ?? '') === 'borrado';
    }

    /** Las rutas de red no distinguen mayúsculas ni el sentido de la barra. */
    public static function mismaRuta(string $a, string $b): bool
    {
        $norm = function (string $r): string {
            return strtolower(str_replace('/', '\\', trim($r)));
        };
        return $norm($a) !== '' && $norm($a) === $norm($b);
    }
}
