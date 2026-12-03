<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Controller;

use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Ajustes;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Busqueda;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Correccion;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Cuentas;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Enlazador;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Estado;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Extraccion;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Evento;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Justificante;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Operacion;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\BancosConta;
use FacturaScripts\Plugins\SageBancosJustificantes\SageModel\PlanCuentas;
use FacturaScripts\Plugins\SageCore\Lib\SagePanelController;
use Throwable;

/**
 * La ficha de un justificante: el PDF a la izquierda y, a la derecha, cada
 * operación con lo leído, los candidatos de Sage y los botones de enlazar,
 * desenlazar, volver a buscar, corregir y descartar.
 */
class EditJustificante extends SagePanelController
{
    /** @var Justificante|null */
    public $justificante = null;

    /** @var Operacion[] */
    public $operaciones = [];

    /** @var array<string, array{nombre: string, iban: string}> cuentas del banco para el selector */
    public $cuentas = [];

    /** @var Evento[] */
    public $eventos = [];

    /** @var array[] avisos de la lectura */
    public $avisos = [];

    /** @var string */
    public $urlPdf = '';

    /** @var bool */
    public $esPdf = true;

    /** @var int id de la operación con un candidato ocupado por el documento de otro (se pregunta si sustituir) */
    public $ocupadaOperacion = 0;

    /** @var string clave del candidato ocupado */
    public $ocupadaClave = '';

    /** @var int líneas de Sage enlazadas: borrar las desenlaza (se dice en la confirmación) */
    public $lineasEnlazadas = 0;

    /** @var int operación con el panel de elegir líneas a mano abierto (?manual=id) */
    public $manualOperacion = 0;

    /** @var int días alrededor de la fecha de la operación en ese panel */
    public $manualDias = 0;

    /** @var array[] líneas de banco entre las que elegir (Busqueda::lineasParaElegir()) */
    public $manualLineas = [];

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'Bancos';
        $data['title'] = 'sagebancosjustificantes-justificante';
        $data['icon'] = 'fas fa-receipt';
        $data['showonmenu'] = false;
        $data['ordernum'] = 100;
        return $data;
    }

    public function createViews(): void
    {
        $this->addHtmlView('EditJustificante', 'EditJustificante', 'ModelAuxSage', 'sagebancosjustificantes-justificante', 'fas fa-receipt');
    }

    public function execPreviousAction($action): void
    {
        parent::execPreviousAction($action);

        $code = (int) $this->request->get('code', 0);
        $j = new Justificante();
        if ($code <= 0 || !$j->loadFromCode($code)) {
            Tools::log()->warning('sagebancosjustificantes-no-encontrado');
            return;
        }
        if ((int) $j->CodigoEmpresa !== (int) $this->CodigoEmpresa) {
            Tools::log()->warning('sagebancosjustificantes-otra-empresa');
            return;
        }
        $this->justificante = $j;

        if ($action !== '' && $action !== null && $this->validateFormToken() && $this->accion((string) $action)) {
            return;
        }
        $this->carga();
    }

    /** @return bool true si ya hay respuesta (redirección) */
    private function accion(string $action): bool
    {
        $j = $this->justificante;
        $nick = $this->user->nick;

        switch ($action) {
            case 'releer':
                // Uno borrado no se lee: volvería a buscar y a enlazar. Primero se recupera.
                if ((string) $j->estado === Estado::BORRADO) {
                    Tools::log()->warning('sagebancosjustificantes-justificante-borrado');
                    return false;
                }
                if (Extraccion::ejecuta($j, (bool) $this->sageInput('forzar', false), $nick)) {
                    Tools::log()->notice('sagebancosjustificantes-releido');
                } else {
                    Tools::log()->warning('sagebancosjustificantes-lectura-fallida', ['%motivo%' => (string) $j->error_extraccion]);
                }
                return $this->recarga();

            case 'borrar':
                // Desenlaza todo antes (quita de Sage solo lo que escribimos) y lo deja BORRADO.
                if (!Enlazador::borra($j, $nick)) {
                    Tools::log()->warning('sagebancosjustificantes-no-borrable');
                    return false;
                }
                Tools::log()->notice('sagebancosjustificantes-borrado');
                return $this->siguiente();

            case 'recuperar':
                $j->intentos_extraccion = 0;
                $j->error_extraccion = null;
                $j->cambiaEstado(Estado::SUBIDO, $nick);
                return $this->recarga();
        }

        $o = $this->operacion();
        if ($o === null) {
            return false;
        }

        switch ($action) {
            case 'buscar':
                try {
                    $r = Busqueda::manual($o, $nick);
                    Tools::log()->notice('sagebancosjustificantes-busqueda-' . $r['decision'], ['%n%' => (string) $r['candidatos']]);
                } catch (Throwable $e) {
                    Tools::log()->error('sagebancosjustificantes-error-sage', ['%motivo%' => $e->getMessage()]);
                }
                return $this->recarga();

            case 'enlazar':
                return $this->enlaza($o, (string) $this->sageInput('clave', ''));

            case 'enlazar-manual':
                // Las líneas marcadas pasan a ser un candidato más y se enlazan como él.
                $mps = array_values(array_filter(array_map(function ($mp) {
                    return strtoupper(trim((string) $mp, '{} '));
                }, (array) ($this->request->request->all()['movposiciones'] ?? [])), function ($mp) {
                    return (bool) preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/', $mp);
                }));
                try {
                    $clave = $mps === [] ? '' : Busqueda::candidatoManual($o, $mps, array_keys(BancosConta::ibanes((int) $this->CodigoEmpresa)));
                } catch (Throwable $e) {
                    Tools::log()->error('sagebancosjustificantes-error-sage', ['%motivo%' => $e->getMessage()]);
                    return false;
                }
                if ($clave === '') {
                    Tools::log()->warning('sagebancosjustificantes-manual-invalido');
                    return false;
                }
                return $this->enlaza($o, $clave);

            case 'desenlazar':
                if (!$o->esEnlazada()) {
                    return $this->recarga();
                }
                if (!Enlazador::desenlaza($o, $nick)) {
                    Tools::log()->warning('sagebancosjustificantes-desenlace-fallido');
                    return false;
                }
                Tools::log()->notice('sagebancosjustificantes-desenlazada');
                return $this->recarga();

            case 'descartar':
                Enlazador::descarta($o, $nick);
                return $this->recarga();

            case 'recuperar-operacion':
                Enlazador::recupera($o, $nick);
                return $this->recarga();

            case 'corregir':
                $this->corrige($o, $nick);
                return $this->recarga();
        }
        return false;
    }

    /** Enlaza el candidato; si alguna línea tiene el documento de otro, repinta con la pregunta de sustituir. */
    private function enlaza(Operacion $o, string $clave): bool
    {
        $j = $this->justificante;
        $sustituir = (bool) $this->sageInput('sustituir', false);
        $r = Enlazador::enlaza($o, $clave, $this->user->nick, $sustituir);
        if ($r === Enlazador::OK) {
            Tools::log()->notice('sagebancosjustificantes-enlazada');
            $j->loadFromCode($j->id);
            return (string) $j->estado === Estado::ENLAZADO ? $this->siguiente() : $this->recarga();
        }
        if ($r === Enlazador::OCUPADA) {
            Tools::log()->warning('sagebancosjustificantes-linea-ocupada');
            $this->ocupadaOperacion = (int) $o->id;
            $this->ocupadaClave = $clave;
        }
        return false;
    }

    /** Fecha, importe, sentido y cuenta corregidos a mano (Correccion), y búsqueda nueva. */
    private function corrige(Operacion $o, string $nick): void
    {
        $entrada = [];
        foreach (['fecha', 'importe', 'sentido', 'codigocuenta'] as $campo) {
            $entrada[$campo] = $this->sageInput($campo, '');
        }
        if (!Correccion::aplica($o, $entrada, $nick)) {
            return;
        }
        try {
            Busqueda::manual($o, $nick);
        } catch (Throwable $e) {
            Tools::log()->error('sagebancosjustificantes-error-sage', ['%motivo%' => $e->getMessage()]);
        }
    }

    /** La operación del formulario, si es de este justificante. */
    private function operacion(): ?Operacion
    {
        $o = new Operacion();
        $id = (int) $this->sageInput('idoperacion', 0);
        if ($id <= 0 || !$o->loadFromCode($id) || (int) $o->idjustificante !== (int) $this->justificante->id) {
            return null;
        }
        return $o;
    }

    private function carga(): void
    {
        $j = $this->justificante;
        $this->operaciones = $j->operacionesArray();
        foreach ($this->operaciones as $o) {
            $this->lineasEnlazadas += count($o->enlaces());
        }
        $this->eventos = Evento::deJustificante((int) $j->id, 100);
        $this->avisos = $j->avisosArray();
        $this->urlPdf = $j->urlFichero();
        $this->esPdf = $j->esPdf();

        try {
            $ibanes = BancosConta::ibanes((int) $this->CodigoEmpresa);
            $nombres = PlanCuentas::nombres((int) $this->CodigoEmpresa, array_keys($ibanes));
            foreach ($ibanes as $cuenta => $iban) {
                $this->cuentas[$cuenta] = ['nombre' => $nombres[$cuenta] ?? '', 'iban' => Cuentas::enmascara($iban)];
            }
            $this->cargaManual(array_keys($ibanes));
        } catch (Throwable $e) {
            Tools::log()->warning('sagebancosjustificantes-error-sage', ['%motivo%' => $e->getMessage()]);
        }
    }

    /**
     * El panel de elegir líneas a mano (?manual=idoperacion&dias=n), solo para
     * una operación pendiente de este justificante.
     *
     * @param string[] $cuentasBanco
     */
    private function cargaManual(array $cuentasBanco): void
    {
        $id = (int) $this->request->query->get('manual', 0);
        foreach ($this->operaciones as $o) {
            if ((int) $o->id !== $id || $o->esEnlazada() || (string) $o->estado === Estado::OP_DESCARTADA) {
                continue;
            }
            $dias = (int) $this->request->query->get('dias', 0);
            $this->manualOperacion = $id;
            $this->manualDias = $dias > 0 ? min($dias, 62) : Ajustes::diasMargen();
            $this->manualLineas = Busqueda::lineasParaElegir($o, (int) $this->CodigoEmpresa, $cuentasBanco, $this->manualDias);
        }
    }

    private function siguiente(): bool
    {
        $siguiente = Justificante::siguientePendiente((int) $this->CodigoEmpresa, (int) $this->justificante->id);
        $this->redirect($siguiente === null
            ? $this->FS_ROUTE . '/ListJustificante'
            : $this->FS_ROUTE . '/EditJustificante?code=' . $siguiente->id);
        return true;
    }

    private function recarga(): bool
    {
        $this->redirect($this->FS_ROUTE . '/EditJustificante?code=' . $this->justificante->id);
        return true;
    }

    // ---- ayudas para la vista --------------------------------------------

    public function etiquetaEstado(string $estado): string
    {
        return Estado::etiqueta($estado);
    }

    public function etiquetaOperacion(string $estado): string
    {
        return Estado::etiquetaOperacion($estado);
    }

    public function colorEstado(string $estado): string
    {
        return Estado::color($estado);
    }

    /** Nombre de la cuenta del banco para mostrar: «Caixabank - EUR - 2632», o el código. */
    public function nombreCuenta(?string $cuenta): string
    {
        $cuenta = (string) $cuenta;
        return $cuenta === '' ? '' : (($this->cuentas[$cuenta]['nombre'] ?? '') ?: $cuenta);
    }

    public function iban(?string $iban): string
    {
        return Cuentas::enmascara((string) $iban);
    }
}
