<?php

namespace FacturaScripts\Plugins\SageBancosJustificantes\Lib;

use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\SageBancosJustificantes\Lib\Almacenamiento\AlmacenamientoCarpeta;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Evento;
use FacturaScripts\Plugins\SageBancosJustificantes\Model\Justificante;
use FacturaScripts\Plugins\SageCore\Lib\Storage\DocStore;
use FacturaScripts\Plugins\SageCore\Lib\Storage\MyFilesPath;
use FacturaScripts\Plugins\SageCore\Model\SageDoc;
use FacturaScripts\Plugins\SageCore\Model\SageDocStatus;
use FacturaScripts\Plugins\SageCore\Model\SageDocType;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;

/**
 * La puerta de entrada: de un fichero subido a un Justificante SUBIDO con su
 * SageDoc. Rechaza lo que ya está (mismo hash en la misma empresa), salvo que
 * esté borrado, que se recupera. No lee nada: la lectura la hace el cron o el
 * botón «Procesar ahora» (Cola).
 *
 * Mientras no se enlaza ninguna operación, el fichero vive en el espacio de trabajo
 * del plugin (DocStore::workspace: MyFiles/SageConnected/EMPxxxx/SageBancosJustificantes/pendientes/).
 * Al archivo definitivo (AlmacenamientoCarpeta: el mismo espacio de trabajo, por año) va con el primer enlace.
 */
class Entrada
{
    /** Tipo de SageDoc de los justificantes bancarios. */
    const TIPO_DOC = 'BAN';

    /** Estado de SageDoc de todo lo que gestiona este plugin; el estado real está en Justificante. */
    const ESTADO_DOC = 'SAGEAI';

    /** Subcarpeta del espacio de trabajo del plugin con los ficheros aún no enlazados. */
    const SUBCARPETA_PENDIENTES = 'pendientes';

    const EXTENSIONES = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'gif'];

    /**
     * @return array{justificante: Justificante|null, duplicado: Justificante|null, error: string}
     */
    public static function desdeUpload(UploadedFile $file, int $empresa, string $nick): array
    {
        $resultado = ['justificante' => null, 'duplicado' => null, 'error' => ''];

        if (!$file->isValid()) {
            $resultado['error'] = 'sagebancosjustificantes-fichero-invalido';
            return $resultado;
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (!in_array($ext, self::EXTENSIONES, true)) {
            $resultado['error'] = 'sagebancosjustificantes-formato-no-admitido';
            return $resultado;
        }

        $hash = (string) hash_file('sha256', $file->getPathname());
        $existente = Justificante::porHash($empresa, $hash);
        if ($existente !== null && (string) $existente->estado === Estado::BORRADO) {
            // El mismo fichero de un justificante borrado: se recupera y se vuelve a leer.
            $existente->intentos_extraccion = 0;
            $existente->error_extraccion = null;
            if (!$existente->cambiaEstado(Estado::SUBIDO, $nick, 'Recuperado al volver a subirlo.')) {
                $resultado['error'] = 'sagebancosjustificantes-guardado-fallido';
                return $resultado;
            }
            $resultado['justificante'] = $existente;
            return $resultado;
        }
        if ($existente !== null) {
            $resultado['duplicado'] = $existente;
            $resultado['error'] = 'sagebancosjustificantes-duplicado';
            return $resultado;
        }

        $nombreOriginal = (string) $file->getClientOriginalName();
        try {
            $doc = self::guardaTemporal($file, $empresa, $nombreOriginal, $ext, $nick);
        } catch (Throwable $e) {
            Tools::log('SageBancosJustificantes')->error('Subida fallida: ' . $e->getMessage());
            $resultado['error'] = 'sagebancosjustificantes-subida-fallida';
            return $resultado;
        }

        $j = new Justificante();
        $j->CodigoEmpresa = $empresa;
        $j->estado = Estado::SUBIDO;
        $j->iddoc = (int) $doc->id;
        $j->hash = $hash;
        $j->nombre_fichero = Tools::noHtml($nombreOriginal);
        $j->nick = $nick;
        if (!$j->save()) {
            // Sin justificante, el documento y su fichero no son de nadie (dos subidas a la vez del mismo fichero).
            $abs = $doc->absPath();
            $doc->delete();
            if ($abs !== '' && is_file($abs)) {
                @unlink($abs);
            }
            $resultado['error'] = 'sagebancosjustificantes-guardado-fallido';
            return $resultado;
        }
        $j->evento(Evento::ESTADO, $nick, ['fichero' => $j->nombre_fichero], '', Estado::SUBIDO);

        $resultado['justificante'] = $j;
        return $resultado;
    }

    /** ¿El fichero sigue en la carpeta temporal (no se ha enlazado nunca)? */
    public static function esTemporal(SageDoc $doc): bool
    {
        return str_contains(str_replace('\\', '/', (string) $doc->internal_name), '/SageBancosJustificantes/' . self::SUBCARPETA_PENDIENTES . '/');
    }

    /** Ruta temporal: el nombre original saneado más un sufijo único, en el espacio de trabajo del plugin. */
    public static function rutaTemporal(int $empresa, string $nombreOriginal, string $mime = ''): string
    {
        $info = pathinfo($nombreOriginal);
        $base = (string) ($info['filename'] ?? '');
        $ext = strtolower((string) ($info['extension'] ?? ''));
        if (!in_array($ext, self::EXTENSIONES, true)) {
            $ext = ltrim(AlmacenamientoCarpeta::extensionDe($mime), '.');
        }
        return DocStore::workspace(
            $empresa,
            AlmacenamientoCarpeta::PLUGIN,
            self::SUBCARPETA_PENDIENTES,
            DocStore::uniqueFileName(($base !== '' ? $base : 'justificante') . '.' . $ext)
        );
    }

    private static function guardaTemporal(UploadedFile $file, int $empresa, string $nombreOriginal, string $ext, string $nick): SageDoc
    {
        $ids = SageDocType::getSageDocTypeStatus(self::TIPO_DOC, self::ESTADO_DOC);
        if ($ids === null) {
            // Una base de datos restaurada sin pasar por Init::update(): se crean aquí.
            self::garantizaTipoDoc();
            $ids = SageDocType::getSageDocTypeStatus(self::TIPO_DOC, self::ESTADO_DOC);
        }
        if ($ids === null) {
            throw new RuntimeException('Falta el tipo de documento ' . self::TIPO_DOC . ' o el estado ' . self::ESTADO_DOC . ' en SageCore.');
        }

        $mime = (string) ($file->getMimeType() ?: 'application/octet-stream');
        $rel = self::rutaTemporal($empresa, $nombreOriginal, $mime);
        $abs = MyFilesPath::abs($rel);
        $carpeta = MyFilesPath::ensureDir(MyFilesPath::dirOf($rel));
        $movido = $file->move($carpeta, basename($abs));

        $doc = new SageDoc();
        $doc->codigo_empresa = (string) $empresa;
        $doc->type_code = $ids[0];
        $doc->status_code = $ids[1];
        $doc->original_name = $nombreOriginal !== '' ? $nombreOriginal : 'justificante.' . $ext;
        $doc->internal_name = $rel;
        $doc->mime = $mime;
        $doc->size = (int) ($movido->getSize() ?: @filesize($abs) ?: 0);
        $doc->source = 'web';
        $doc->uploader_user = $nick;
        $doc->upload_method = 'web';
        $doc->created_at = Tools::dateTime();
        if (!$doc->save()) {
            @unlink($abs);
            throw new RuntimeException('No se ha podido guardar el registro del documento.');
        }
        return $doc;
    }

    /**
     * Garantiza en SageCore el tipo BAN y su estado SAGEAI. Se llama desde
     * Init::update(): sin ellos no se puede subir nada.
     */
    public static function garantizaTipoDoc(): void
    {
        $idTipo = SageDocType::getDocType(self::TIPO_DOC);
        if ($idTipo === null) {
            $tipo = new SageDocType();
            $tipo->short_code = self::TIPO_DOC;
            $tipo->description = 'Justificante bancario';
            if (!$tipo->save()) {
                Tools::log('SageBancosJustificantes')->error('No se ha podido crear el tipo de documento ' . self::TIPO_DOC . '.');
                return;
            }
            $idTipo = (int) $tipo->id;
        }

        if (SageDocType::getSageDocTypeStatus(self::TIPO_DOC, self::ESTADO_DOC) === null) {
            $estado = new SageDocStatus();
            $estado->id_doc_type = $idTipo;
            $estado->short_code = self::ESTADO_DOC;
            $estado->description = 'Gestionado por SageBancosJustificantes';
            $estado->deletable = true;
            $estado->active = true;
            $estado->default = false;
            $estado->save();
        }
    }
}
