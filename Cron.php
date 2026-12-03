<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes;

use FacturaScripts\Core\Template\CronClass;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Cola;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Vigilante;

/**
 * Tres trabajos de fondo:
 *  - lectura: lee los justificantes SUBIDOS (y reintenta los fallidos), y busca sus operaciones;
 *  - búsqueda: vuelve a buscar en Sage las operaciones pendientes;
 *  - vigilante: comprueba que las líneas enlazadas siguen en Sage con su documento.
 */
class Cron extends CronClass
{
    public function run(): void
    {
        $this->job('sagebancosjustificantes-lectura')
            ->every('5 minutes')
            ->run(function () {
                $n = Cola::extrae(20);
                if ($n['leidos'] + $n['fallidos'] > 0) {
                    Tools::log('SageBancosJustificantes')->notice('Lectura: ' . json_encode($n));
                }
            });

        $this->job('sagebancosjustificantes-busqueda')
            ->every('1 hour')
            ->run(function () {
                $n = Cola::busca(50);
                if ($n['enlazadas'] + $n['errores'] > 0) {
                    Tools::log('SageBancosJustificantes')->notice('Búsqueda: ' . json_encode($n));
                }
            });

        $this->job('sagebancosjustificantes-vigilante')
            ->everyDayAt(4)
            ->run(function () {
                $n = Vigilante::ejecuta();
                if ($n['desenlazadas'] + $n['actualizadas'] + $n['reparadas'] + $n['errores'] > 0) {
                    Tools::log('SageBancosJustificantes')->notice('Vigilante: ' . json_encode($n));
                }
            });
    }
}
