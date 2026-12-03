<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\InitClass;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageAICore\Model\AiProfile;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Ajustes;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Entrada;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\ExtractCatalog\JustificanteBancario;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Enlace;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Evento;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Justificante;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Operacion;
use FacturaScripts\Plugins\SageCore\Lib\Favourites;
use FacturaScripts\Plugins\SageCore\Lib\SageConnect;

class Init extends InitClass
{
    const DESCRIPCION_PERFIL = 'SageBancosJustificantes: lectura de justificantes bancarios';

    /** nombre → [tabla, columnas] */
    const INDICES = [
        'sbj_operaciones_justificante' => ['sagebancosjustificantes_operaciones', 'idjustificante'],
        'sbj_operaciones_por_buscar' => ['sagebancosjustificantes_operaciones', 'estado, fecha_busqueda'],
        'sbj_enlaces_operacion' => ['sagebancosjustificantes_enlaces', 'idoperacion'],
        'sbj_eventos_justificante' => ['sagebancosjustificantes_eventos', 'idjustificante'],
        'sbj_justificantes_estado' => ['sagebancosjustificantes_justificantes', 'CodigoEmpresa, estado'],
    ];

    public function init(): void
    {
    }

    public function update(): void
    {
        // El plugin lee y escribe en Sage: al instalar o actualizar, que conste si no hay conexión.
        SageConnect::checkSageConnection();

        // Instanciar los modelos fuerza la creación de las tablas.
        new Justificante();
        new Operacion();
        new Enlace();
        new Evento();
        $this->garantizaIndices();

        // Tipo BAN y estado SAGEAI en SageCore: sin ellos no se puede subir nada.
        Entrada::garantizaTipoDoc();

        Ajustes::garantiza();

        // El tipo de documento que este plugin aporta a SageAIDocumentExtract,
        // visible en Perfiles de IA para que se le pueda elegir proveedor y modelo.
        AiProfile::registra((new JustificanteBancario())->tarea(), self::DESCRIPCION_PERFIL);

        // Sin grupo de usuarios: el admin entra sin roles y los permisos se dan
        // desde la pantalla de roles de FacturaScripts.
        Favourites::addPageOptions([
            'ListJustificante' => ['ordernum' => 10, 'allowfavourite' => true, 'allowtasks' => false, 'allowchat' => false],
            'EditJustificante' => ['ordernum' => 100, 'allowfavourite' => false, 'allowtasks' => false, 'allowchat' => true],
        ]);
    }

    /**
     * Los índices de las búsquedas de cada día (las operaciones de un justificante,
     * las pendientes por buscar, los enlaces de una operación, el historial). El
     * XML de tablas de FacturaScripts solo declara claves y únicos: se crean aquí
     * si faltan. No es una migración de una vez: una base de datos nueva o
     * restaurada los necesita igual.
     */
    private function garantizaIndices(): void
    {
        $db = new DataBase();
        foreach (self::INDICES as $nombre => [$tabla, $columnas]) {
            if (!$db->tableExists($tabla)) {
                continue;
            }
            $hay = $db->select('SHOW INDEX FROM ' . $tabla . ' WHERE Key_name = ' . $db->var2str($nombre) . ';');
            if ($hay === [] && !$db->exec('CREATE INDEX ' . $nombre . ' ON ' . $tabla . ' (' . $columnas . ');')) {
                Tools::log('SageBancosJustificantes')->warning('No se ha podido crear el índice ' . $nombre . '.');
            }
        }
    }

    public function uninstall(): void
    {
    }
}
