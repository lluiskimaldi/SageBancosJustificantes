<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Plugins\SageAIDocumentExtract\Lib\Preparador;

/**
 * Los límites de una subida, que pone PHP y no el plugin, y que cambian de una
 * instalación a otra (php.ini, .htaccess):
 *
 *   - max_file_uploads: ficheros por envío. Los que pasan, PHP los descarta en
 *     silencio y solo llegan los primeros.
 *   - upload_max_filesize: tamaño de cada fichero; el que pasa llega con error.
 *   - post_max_size: el envío entero. Si se pasa, PHP no entrega NADA (ni
 *     ficheros ni formulario): sin aviso, la pantalla parece no hacer nada.
 *
 * A eso se suma el límite del extractor por fichero (Preparador::MAX_BYTES):
 * un fichero más grande se sube pero no se puede leer.
 */
class LimitesSubida
{
    /** @return array{ficheros: int, bytesFichero: int, bytesTotal: int} los de esta instalación */
    public static function actuales(): array
    {
        return self::calcula(
            (string) ini_get('max_file_uploads'),
            (string) ini_get('upload_max_filesize'),
            (string) ini_get('post_max_size'),
            Preparador::MAX_BYTES
        );
    }

    /**
     * @return array{ficheros: int, bytesFichero: int, bytesTotal: int} 0 = sin límite
     */
    public static function calcula(string $maxFicheros, string $maxFichero, string $maxPost, int $maxLectura): array
    {
        $porFichero = self::bytes($maxFichero);
        if ($maxLectura > 0) {
            $porFichero = $porFichero > 0 ? min($porFichero, $maxLectura) : $maxLectura;
        }
        return [
            'ficheros' => max(0, (int) $maxFicheros),
            'bytesFichero' => $porFichero,
            'bytesTotal' => self::bytes($maxPost),
        ];
    }

    /** «40M», «1G», «512K», «2048» → bytes (0 = sin límite o no consta). */
    public static function bytes(string $valor): int
    {
        $valor = trim($valor);
        if (!preg_match('/^(\d+)\s*([KMG]?)/i', $valor, $m)) {
            return 0;
        }
        $n = (int) $m[1];
        switch (strtoupper($m[2])) {
            case 'G':
                return $n * 1024 * 1024 * 1024;
            case 'M':
                return $n * 1024 * 1024;
            case 'K':
                return $n * 1024;
            default:
                return $n;
        }
    }

    /** Bytes en MB enteros, para pantallas. */
    public static function mb(int $bytes): int
    {
        return (int) floor($bytes / 1024 / 1024);
    }

    /**
     * ¿Ha llegado un envío más grande que post_max_size? PHP lo vacía entero:
     * solo queda la cabecera Content-Length para saberlo.
     */
    public static function envioDescartado(string $metodo, int $contentLength, int $bytesTotal): bool
    {
        return strtoupper($metodo) === 'POST' && $bytesTotal > 0 && $contentLength > $bytesTotal;
    }
}
