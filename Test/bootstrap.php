<?php

/**
 * Arranque de los tests: el vendor propio (PHPUnit) y un autoloader PSR-4 para
 * este plugin y SageAIDocumentExtract. No se arranca FacturaScripts: solo se
 * prueban las piezas puras (Casador, Estado, Cuentas, el tipo de extracción).
 */

require_once __DIR__ . '/../vendor/autoload.php';

$plugins = dirname(__DIR__, 2);
if (is_file($plugins . '/SageAICore/vendor/autoload.php')) {
    require_once $plugins . '/SageAICore/vendor/autoload.php';
}

spl_autoload_register(function (string $clase) use ($plugins): void {
    $prefijos = [
        'FacturaScripts\\Plugins\\SageBancosJustificantes\\' => dirname(__DIR__),
        'FacturaScripts\\Plugins\\SageAIDocumentExtract\\' => $plugins . '/SageAIDocumentExtract',
        'FacturaScripts\\Plugins\\SageAICore\\' => $plugins . '/SageAICore',
        'FacturaScripts\\Plugins\\SageCore\\' => $plugins . '/SageCore',
    ];
    foreach ($prefijos as $prefijo => $base) {
        if (str_starts_with($clase, $prefijo)) {
            $fichero = $base . '/' . str_replace('\\', '/', substr($clase, strlen($prefijo))) . '.php';
            if (is_file($fichero)) {
                require_once $fichero;
            }
            return;
        }
    }
});
