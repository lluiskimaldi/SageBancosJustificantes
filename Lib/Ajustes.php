<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageCore\Lib\Storage\DocStore;

/**
 * Los ajustes del plugin (Panel de control → SageBancosJustificantes), con
 * sus valores por defecto.
 */
class Ajustes
{
    const GRUPO = 'sagebancosjustificantes';

    const DEFECTOS = [
        'enlace_automatico' => true,
        'dias_margen' => 3,
        'dias_automatico' => 1,
        'url_base' => '',
    ];

    /** Enlazar sin preguntar cuando hay un candidato claro (Casador::decide). */
    public static function enlaceAutomatico(): bool
    {
        return (bool) self::valor('enlace_automatico');
    }

    /** Días antes y después de la fecha del justificante en que se buscan líneas. */
    public static function diasMargen(): int
    {
        return max(0, min(15, (int) self::valor('dias_margen')));
    }

    /** Días de diferencia como mucho para enlazar sin preguntar. */
    public static function diasAutomatico(): int
    {
        return max(0, min(self::diasMargen(), (int) self::valor('dias_automatico')));
    }

    /**
     * La ruta de red con la que Sage abre los ficheros del archivo de documentos:
     * el setting `sage.docs_network_root` de SageCore (DocStore). Vacía, se usa la URL.
     */
    public static function rutaSage(): string
    {
        return DocStore::networkRoot();
    }

    /**
     * Dirección de esta instalación vista desde los puestos de Sage
     * (http://servidor/SageConnected): Sage abre el fichero por URL con token.
     * Vacía, por la ruta de red (rutaSage()). Sin ninguna de las dos, no se
     * puede enlazar.
     */
    public static function urlBase(): string
    {
        return rtrim(trim((string) self::valor('url_base')), '/');
    }

    /** ¿Hay alguna forma de que Sage abra el fichero? */
    public static function hayRutaSage(): bool
    {
        return self::rutaSage() !== '' || self::urlBase() !== '';
    }

    private static function valor(string $clave)
    {
        $v = Tools::settings(self::GRUPO, $clave);
        // En los de texto, vacío es un valor; en los demás, vuelve al de por defecto.
        return $v === null || ($v === '' && !is_string(self::DEFECTOS[$clave])) ? self::DEFECTOS[$clave] : $v;
    }

    /** Pone los valores por defecto que falten (Init::update()). */
    public static function garantiza(): void
    {
        $cambios = false;
        foreach (self::DEFECTOS as $clave => $valor) {
            if (Tools::settings(self::GRUPO, $clave) === null) {
                Tools::settingsSet(self::GRUPO, $clave, $valor);
                $cambios = true;
            }
        }
        if ($cambios) {
            Tools::settingsSave();
        }
    }
}
