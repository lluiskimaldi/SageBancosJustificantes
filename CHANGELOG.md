# Changelog

## [2026.49] - 2026-12-03
### Added
- Freno del vigilante: si en un lote de 20 líneas o más faltan en Sage más del 20 %, no desenlaza nada y avisa (empresa equivocada o copia antigua de Sage, no asientos rehechos)
- El vigilante deja un evento cuando el importe de una línea enlazada ha cambiado en Sage
- Índices de las consultas de cada día (`Init::garantizaIndices()`)
- Botón «Comprobar en Sage» en el listado: ejecuta el vigilante para la empresa activa (un asiento borrado y rehecho en Sage se desenlaza y se vuelve a buscar sin esperar a la madrugada)
- Nota en el panel «Elegir»: enlaza con movimientos de contabilidad, que pueden no existir todavía
- El vigilante deja un evento en la ficha cuando una línea enlazada tiene ahora otro documento en Sage
- `Lib/Correccion`: la corrección a mano de una operación, fuera del controller y con tests

### Changed
- Las dos pantallas van en el menú Bancos, sin submenú; el listado se titula «Justificantes»
- Las columnas `datos`, `avisos` y `candidatos` pasan a `longtext` (un PDF de muchas páginas no cabía en 64 KB)
- El historial muestra los estados con su etiqueta traducida
- Una pasada de búsqueda lee de Sage una sola vez las cuentas del banco y las líneas de cada cuenta y período (`Busqueda::olvida()` al empezar cada pasada)
- El cron busca una vez al día, y no cada 6 horas, las operaciones pendientes subidas hace más de 30 días; «Procesar ahora» las sigue buscando todas
- «Procesar ahora» deja de empezar lecturas a los 40 segundos: el resto lo lee el cron
- Un justificante lo lee un solo proceso a la vez (`GET_LOCK` por justificante): «Releer» mientras la cola leía el mismo fichero duplicaba operaciones

### Removed
- `ListLineaBanco`: qué movimientos tienen justificante se ve en el extracto de SageBancos (`EditExtractoBancario`)

### Fixed
- Dos «Procesar ahora» seguidos (o uno a la vez que el cron) leían los mismos ficheros y dejaban justificantes ya enlazados como «por leer» y sin `ruta_sage`: cada cola la vacía un solo proceso (`GET_LOCK`), y la lectura toma el estado y la ruta de la base de datos al terminar
- Desenlazar con Sage caído o con la operación no habilitada borraba el enlace local y dejaba el documento en Sage: ahora el enlace se queda, se avisa y queda el evento. Solo se da por bueno el rechazo de una línea que ya no existe
- Un justificante borrado ya no puede leerse, buscarse ni enlazarse (la ficha ofrecía los botones): primero se recupera
- Si al enlazar no se puede guardar el enlace local (dos peticiones sobre la misma línea), se deshace lo escrito en Sage y el fichero vuelve a `pendientes/`; también vuelve cuando la línea tiene el documento de otro o Sage falla
- Una lectura que no se puede guardar cuenta como intento fallido, en lugar de reintentarse cada 5 minutos sin fin
- Una subida cuyo justificante no se guarda no deja el documento y el fichero huérfanos
- El vigilante recorre los enlaces por `id`, no por posición: al desenlazar a mitad del recorrido se saltaba filas
- `ordernum` de las páginas también en `getPageData()`; quién sube el fichero sale del usuario de la sesión, no de la cookie

## [2026.46] - 2026-11-25
### Added
- «Elegir» en cada operación pendiente: las líneas del banco de la cuenta alrededor de la fecha (±3, 7, 15 o 31 días, del mismo sentido, sin apertura ni cierre) para marcar a mano las que forman el movimiento, aunque sean de asientos distintos (una liquidación de comisiones que Sage apunta en un asiento por concepto). Se enlazan como un candidato más; si la suma no cuadra con el justificante, se pregunta antes. Cada `Enlace` guarda el asiento, la fecha y el importe de su línea

### Changed
- Las rutas de los ficheros las decide `DocStore` de SageCore (≥ 2026.68). Los pendientes van al espacio de trabajo del plugin, `MyFiles/SageConnected/EMPxxxx/SageBancosJustificantes/pendientes/` (antes `MyFiles/SageBancosJustificantes/EMPxxxx/pendientes/`), y los enlazados al mismo espacio de trabajo, por año: `MyFiles/SageConnected/EMPxxxx/SageBancosJustificantes/{año}/`. El movimiento lo hace `DocStore::moveFile()`
- El fichero enlazado se llama con el `MovPosicion` de la primera línea de Sage (`{MovPosicion}.pdf`; `_{id}` si ya existe uno igual) en lugar de `{fecha}_{cuenta}_{id}.pdf`: el nombre no dice nada del movimiento y la carpeta no se puede buscar (privacidad). El año de la carpeta es el de la línea de Sage
- Lo que se escribe en `DocumentoAsociado` es la URL de esta instalación con el token permanente de MyFiles (`url_base`), que no depende de los permisos de la carpeta de Windows; solo si `url_base` está vacío, la ruta de red del setting `sage.docs_network_root` de SageCore (`DocStore::networkPath()`). `Justificante::urlFichero()` devuelve la URL completa que da `SageDoc::fileUrl()` y la ficha la pinta tal cual
- `facturascripts.ini` declara `SageCore` en el `require` (ya lo usaba)
- Los candidatos de la ficha muestran la fecha completa, la cuenta, el importe, el comentario de Sage y la contrapartida de la línea
- En un asiento con varias líneas de banco y el mismo comentario en todas (dividendos, nóminas), a cada línea le toca la contrapartida que la rodea (`Casador::bloque()`), no todas las del asiento; así la contraparte del justificante desempata

### Removed
- Ajustes `carpeta` y `ruta_sage` (y sus textos): la carpeta ya no es configurable y la ruta de red es la de SageCore
- `AlmacenamientoInterface` y `AlmacenamientoRegistry`: con un único convenio de rutas no hay nada que registrar; `AlmacenamientoCarpeta` pasa a ser estático

### Fixed
- Subir un justificante crea el tipo de documento BAN y el estado SAGEAI si faltan (base de datos restaurada sin pasar por `Init::update()`), en lugar de fallar con «No se ha podido guardar»
- Enlazar (también a mano) rechaza una operación descartada aunque llegue el formulario

## [2026.45] - 2026-11-02
### Added
- Subida de justificantes bancarios en PDF, lectura con SageAIDocumentExtract (tipo `justificante_bancario`, una entrada por operación) y cola de lectura en el cron.
- Búsqueda de la línea del banco en Sage por cuenta (IBAN de `BancosConta`), importe, sentido y fecha, con candidatos de una línea, de un asiento entero o de un proveedor dentro del asiento; la contraparte del justificante desempata.
- Enlace del PDF como documento asociado de cada línea 572 del candidato vía SageGateway, automático cuando el candidato es claro; desenlace, descarte, corrección de fecha, importe, sentido y cuenta, y nueva búsqueda.
- Vigilante diario: desenlaza y vuelve a buscar si Sage ha borrado o rehecho el asiento; si se ha renumerado o corregido (mismo `MovPosicion`), actualiza asiento, fecha, cuenta y el literal del enlace y lo anota en el historial; repara el documento que falte.
- Pantalla «Líneas de banco»: las líneas de una cuenta en un mes y su justificante.
- Archivo configurable en los ajustes: `carpeta` dentro de MyFiles (puede ser un enlace a la red) y `ruta_sage`, la misma carpeta vista desde Sage, para que «Ver Documento» abra el fichero por ruta de red; sin ella, por URL (`url_base`). La ficha muestra dónde está el fichero.
- Los extractos y detalles de movimientos se reconocen (lo dice el modelo en `clase_documento`, o hay más de 2 operaciones por página) y quedan borrados sin crear operaciones; esquema del tipo en versión 2.
- No se enlaza nunca sin preguntar en un PDF con más de 3 operaciones.
- «Borrar» desenlaza antes todas las operaciones del justificante, con confirmación que dice cuántas líneas de Sage se tocan.
- Los límites de subida de la instalación (ficheros por envío, tamaño por fichero y total, leídos de PHP en el momento) se muestran bajo el campo de subida y se comprueban antes de enviar; un envío descartado por PHP o un fichero demasiado grande ya no fallan en silencio.
