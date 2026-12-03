<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib\Almacenamiento;

use FacturaScripts\Core\Base\MyFilesToken;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Ajustes;
use FacturaScripts\Plugins\SageCore\Lib\Storage\DocStore;
use FacturaScripts\Plugins\SageCore\Lib\Storage\MyFilesPath;
use FacturaScripts\Plugins\SageCore\Model\SageDoc;

/**
 * Dónde va el justificante al enlazarlo y con qué ruta lo abre Sage. La carpeta es
 * el espacio de trabajo del plugin en DocStore, por año, junto a `pendientes/`:
 * `MyFiles/SageConnected/EMPxxxx/SageBancosJustificantes/{año}/{MovPosicion}.pdf`. El nombre es el
 * MovPosicion de la primera línea de Sage enlazada: no dice nada de quién paga ni
 * de cuánto, así que no se puede buscar en la carpeta (privacidad), y desde Sage
 * se llega igual por el documento asociado. Cómo lo abre Sage: por URL de esta
 * instalación con token permanente (`url_base`), porque la carpeta de Windows puede
 * tener permisos restringidos; si no la hay, por ruta de red (`DocStore::networkPath()`,
 * setting `sage.docs_network_root`). Sin ninguna de las dos, no se puede enlazar.
 */
class AlmacenamientoCarpeta
{
    /** Espacio de trabajo del plugin en DocStore (EMPxxxx/<PLUGIN>/). */
    const PLUGIN = 'SageBancosJustificantes';

    /**
     * Ruta relativa a FS_FOLDER del fichero de este justificante. Si ya hay un
     * fichero con ese nombre (la línea tuvo antes otro justificante, que se quedó
     * donde estaba al desenlazarlo), se le añade el id del justificante.
     */
    public static function rutaDestino(SageDoc $doc, int $empresa, string $movPosicion, string $fecha, int $idJustificante): string
    {
        $anyo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) ? substr($fecha, 0, 4) : date('Y');
        $ext = self::extensionDe((string) $doc->mime);
        $ruta = DocStore::workspace($empresa, self::PLUGIN, $anyo, self::nombre($movPosicion, $idJustificante, $ext));
        if (MyFilesPath::available($ruta)) {
            $ruta = DocStore::workspace($empresa, self::PLUGIN, $anyo, self::nombre($movPosicion, $idJustificante, $ext, true));
        }
        return $ruta;
    }

    /** `{MovPosicion}.ext`, o `{MovPosicion}_{id}.ext` si hay que distinguirlo; sin MovPosicion, `justificante_{id}.ext`. */
    public static function nombre(string $movPosicion, int $idJustificante, string $ext, bool $conId = false): string
    {
        $mp = strtoupper(preg_replace('/[^0-9A-Fa-f-]/', '', $movPosicion));
        if ($mp === '') {
            return 'justificante_' . $idJustificante . $ext;
        }
        return $mp . ($conId ? '_' . $idJustificante : '') . $ext;
    }

    /**
     * Ruta con la que Sage abre el fichero: la URL de esta instalación (`url_base`)
     * con el token permanente de MyFiles, que no depende de los permisos de la
     * carpeta de Windows; si no hay `url_base`, la ruta de red (`docs_network_root`).
     * Vacío si no hay ninguna o el SageDoc no tiene fichero.
     */
    public static function rutaParaSage(SageDoc $doc): string
    {
        $rel = (string) $doc->internal_name;
        if ($rel === '') {
            return '';
        }
        $url = Ajustes::urlBase();
        if ($url !== '') {
            return self::url($url, $rel);
        }
        return DocStore::networkPath($rel);
    }

    /** `{url_base}/MyFiles/...?myft={token permanente}`. */
    public static function url(string $urlBase, string $rel): string
    {
        $rel = MyFilesPath::normalize($rel);
        return rtrim($urlBase, '/') . '/' . $rel . '?myft=' . MyFilesToken::get($rel, true);
    }

    /** Extensión con punto según el MIME; PDF si no se reconoce. */
    public static function extensionDe(string $mime): string
    {
        return ['application/pdf' => '.pdf', 'image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp', 'image/gif' => '.gif'][$mime] ?? '.pdf';
    }
}
