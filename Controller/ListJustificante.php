<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Controller;

use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Ajustes;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Cola;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Entrada;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Estado;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\LimitesSubida;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Vigilante;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Justificante;
use FacturaScripts\Plugins\SageCore\Lib\SagePanelController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;

/**
 * Los justificantes de la empresa: subida de PDF, «Procesar ahora» (la cola
 * que también vacía el cron), contadores por estado y el listado con filtros.
 */
class ListJustificante extends SagePanelController
{
    /** «Procesar ahora» deja de empezar lecturas pasado este tiempo: el resto lo lee el cron a los 5 minutos. */
    const SEGUNDOS_LECTURA = 40;

    /** @var Justificante[] */
    public $justificantes = [];

    /** @var array<string, int> estado → número */
    public $contadores = [];

    /** @var array<string, array<string, int>>|null resultado de «Procesar ahora» */
    public $resultadoAccion = null;

    /** @var array<string, int|bool>|null resultado de «Comprobar en Sage» (Vigilante) */
    public $resultadoVigilante = null;

    /** @var string */
    public $busqueda = '';

    /** @var string */
    public $estado = '';

    /** @var string */
    public $desde = '';

    /** @var string */
    public $hasta = '';

    /** @var bool */
    public $sinUrlBase = false;

    /** @var array{ficheros: int, bytesFichero: int, bytesTotal: int} límites de PHP para la subida */
    public $limites = ['ficheros' => 0, 'bytesFichero' => 0, 'bytesTotal' => 0];

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'Bancos';
        $data['title'] = 'sagebancosjustificantes-justificantes';
        $data['icon'] = 'fas fa-receipt';
        $data['ordernum'] = 10;
        return $data;
    }

    public function createViews(): void
    {
        $this->addHtmlView('ListJustificante', 'ListJustificante', 'ModelAuxSage', 'sagebancosjustificantes-justificantes', 'fas fa-receipt');
    }

    public function execPreviousAction($action): void
    {
        parent::execPreviousAction($action);

        // Un envío más grande que post_max_size llega vacío, sin acción ni ficheros: se avisa.
        $this->limites = LimitesSubida::actuales();
        if (LimitesSubida::envioDescartado($this->request->getMethod(), (int) $this->request->server->get('CONTENT_LENGTH', 0), $this->limites['bytesTotal'])) {
            Tools::log()->warning('sagebancosjustificantes-subida-demasiado-grande', ['%mb%' => (string) LimitesSubida::mb($this->limites['bytesTotal'])]);
        }

        // Los formularios llevan formToken(): un F5 después de subir no vuelve a subir nada.
        if (in_array((string) $action, ['subir', 'procesar', 'comprobar'], true) && $this->validateFormToken()) {
            if ($action === 'subir') {
                $this->subir();
            } elseif ($action === 'procesar') {
                $this->procesar();
            } else {
                $this->comprobar();
            }
        }

        $this->busqueda = trim((string) $this->filtro('busqueda'));
        $this->estado = (string) $this->filtro('estado');
        $this->desde = (string) $this->filtro('desde', date('Y-m-01', strtotime('-1 month')));
        $this->hasta = (string) $this->filtro('hasta', '');
        $this->filter = $this->busqueda !== '' || $this->estado !== '';

        $limite = (int) Tools::settings('sage', 'slqlimit', 0);
        $this->justificantes = (new Justificante())->all($this->where(), ['creationdate' => 'DESC', 'id' => 'DESC'], 0, $limite);
        $this->views['ListJustificante']->count = count($this->justificantes);
        $this->contadores = Justificante::contadores((int) $this->CodigoEmpresa);
        $this->sinUrlBase = !Ajustes::hayRutaSage();
    }

    private function subir(): void
    {
        $ficheros = $this->request->files->get('files', []);
        $ficheros = array_values(array_filter(is_array($ficheros) ? $ficheros : [$ficheros]));
        if ($ficheros === []) {
            Tools::log()->warning('sagebancosjustificantes-ningun-fichero');
            return;
        }

        // PHP descarta en silencio lo que pasa de max_file_uploads: solo llegan los primeros.
        if ($this->limites['ficheros'] > 0 && count($ficheros) >= $this->limites['ficheros']) {
            Tools::log()->warning('sagebancosjustificantes-maximo-ficheros', ['%n%' => (string) $this->limites['ficheros']]);
        }

        $ok = 0;
        foreach ($ficheros as $fichero) {
            if (!$fichero instanceof UploadedFile) {
                continue;
            }
            // Más grande que upload_max_filesize (llega con error) o que lo que el extractor puede leer.
            $grande = in_array($fichero->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                || ($fichero->isValid() && $this->limites['bytesFichero'] > 0 && (int) $fichero->getSize() > $this->limites['bytesFichero']);
            if ($grande) {
                Tools::log()->warning('sagebancosjustificantes-fichero-demasiado-grande', [
                    '%fichero%' => $fichero->getClientOriginalName(),
                    '%mb%' => (string) LimitesSubida::mb($this->limites['bytesFichero']),
                ]);
                continue;
            }
            $r = Entrada::desdeUpload($fichero, (int) $this->CodigoEmpresa, $this->user->nick);
            if ($r['justificante'] !== null) {
                $ok++;
            } elseif ($r['duplicado'] !== null) {
                Tools::log()->warning('sagebancosjustificantes-duplicado-de', [
                    '%fichero%' => $fichero->getClientOriginalName(),
                    '%id%' => (string) $r['duplicado']->id,
                ]);
            } else {
                Tools::log()->warning($r['error'], ['%fichero%' => $fichero->getClientOriginalName()]);
            }
        }
        if ($ok > 0) {
            Tools::log()->notice('sagebancosjustificantes-subidos', ['%n%' => (string) $ok]);
        }
    }

    private function procesar(): void
    {
        try {
            // Lee lo subido y vuelve a buscar ahora las pendientes, sin esperar las 6 horas del cron.
            $this->resultadoAccion = [
                'lectura' => Cola::extrae(20, $this->user->nick, self::SEGUNDOS_LECTURA),
                'busqueda' => Cola::busca(100, $this->user->nick, 'now'),
            ];
            if ($this->resultadoAccion['lectura']['ocupada'] || $this->resultadoAccion['busqueda']['ocupada']) {
                Tools::log()->warning('sagebancosjustificantes-cola-ocupada');
            }
        } catch (Throwable $e) {
            Tools::log()->error($e->getMessage());
        }
    }

    /**
     * Lo mismo que el vigilante de la madrugada, ahora y para esta empresa: si
     * alguien ha borrado y rehecho un asiento en Sage, desenlaza y vuelve a buscar.
     */
    private function comprobar(): void
    {
        try {
            $this->resultadoVigilante = Vigilante::ejecuta($this->user->nick, (int) $this->CodigoEmpresa);
            if ($this->resultadoVigilante['ocupada']) {
                Tools::log()->warning('sagebancosjustificantes-vigilante-ocupado');
            }
            if ($this->resultadoVigilante['frenado']) {
                Tools::log()->warning('sagebancosjustificantes-vigilante-frenado');
            }
        } catch (Throwable $e) {
            Tools::log()->error($e->getMessage());
        }
    }

    /** Valor de un filtro: el del formulario (POST) manda sobre el del enlace (GET). */
    private function filtro(string $nombre, string $defecto = ''): string
    {
        return (string) $this->sageInput($nombre, $this->sageInputGet($nombre, $defecto));
    }

    /** @return DataBaseWhere[] */
    private function where(): array
    {
        $where = [new DataBaseWhere('CodigoEmpresa', (int) $this->CodigoEmpresa)];
        if (Estado::existe($this->estado)) {
            $where[] = new DataBaseWhere('estado', $this->estado);
        } else {
            $where[] = new DataBaseWhere('estado', Estado::BORRADO, '!=');
        }
        if ($this->busqueda !== '') {
            $where[] = new DataBaseWhere('nombre_fichero|banco', $this->busqueda, 'LIKE');
        }
        // El período mira la fecha de subida: los justificantes sin leer también tienen.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->desde)) {
            $where[] = new DataBaseWhere('creationdate', $this->desde . ' 00:00:00', '>=');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->hasta)) {
            $where[] = new DataBaseWhere('creationdate', $this->hasta . ' 23:59:59', '<=');
        }
        return $where;
    }

    // ---- ayudas para la vista --------------------------------------------

    /** @return string[] */
    public function estados(): array
    {
        return Estado::todos();
    }

    public function etiquetaEstado(string $estado): string
    {
        return Estado::etiqueta($estado);
    }

    public function colorEstado(string $estado): string
    {
        return Estado::color($estado);
    }

    public function iconoEstado(string $estado): string
    {
        return Estado::icono($estado);
    }
}
