# SageBancosJustificantes

Recibe los justificantes en PDF que se descargan del banco (transferencias, recibos, comisiones, préstamos, remesas), los lee con IA, encuentra en Sage la línea del banco (cuenta 572) del asiento que corresponde a cada operación y le asocia el PDF, para que Sage muestre «Ver Documento» en esa línea.

## Dependencias

```ini
require = 'SageCore, SageAIDocumentExtract, SageGateway'
```

SageCore ≥ 2026.68 (`DocStore`). SageAIDocumentExtract arrastra SageAICore (proveedores de IA) y SageCore. SageGateway escribe en Sage el documento asociado de la línea (claves `DocumentosAsociados.enlazar`, `.enlazar.sustituir` y `.desenlazar`). El plugin registra la tarea de IA `sageaidocumentextract.justificante_bancario` (Perfiles de IA de SageAICore); sin modelo propio usa el de por defecto, que debe tener visión.

## Entradas

| Ruta de menú | Controller | Descripción |
|---|---|---|
| Bancos → Justificantes | `ListJustificante` | Subida de PDF, «Procesar ahora», contadores por estado y listado |
| (desde el listado) | `EditJustificante` | La ficha: el PDF y, por cada operación, lo leído, los candidatos de Sage (fecha, asiento, cuenta, importe, comentario y contrapartida) y enlazar / desenlazar / buscar / corregir / elegir a mano / descartar |

Qué movimientos del banco tienen justificante se ve en el extracto de SageBancos (`EditExtractoBancario`), que muestra el PDF del documento asociado de cada línea.

## Fuentes de datos

| Origen | Acceso | Contenido |
|---|---|---|
| Sage SQL Server | `SageCore\Lib\Db\SageDb` (solo SELECT) | `Movimientos` (líneas de banco y contrapartidas), `BancosConta` (IBAN → cuenta), `PlanCuentas` (nombres), `DocumentoAsociado` (rutas) |
| Sage SQL Server | SageGateway (`SageDocumentoAsociado`) | Escritura y borrado de la fila de `DocumentoAsociado` de cada línea enlazada |
| FacturaScripts DB | ORM FacturaScripts | `sagebancosjustificantes_justificantes`, `_operaciones`, `_enlaces`, `_eventos`; ficheros en `sagecore_docs_docs` (tipo `BAN`); caché de SageAIDocumentExtract |

## Modelo de datos local

| Tabla | Una fila por | Campos clave |
|---|---|---|
| `sagebancosjustificantes_justificantes` | PDF | `CodigoEmpresa`, `estado` (SUBIDO, PENDIENTE, ENLAZADO, BORRADO), `iddoc`, `hash` (único por empresa), lectura (`banco`, `fecha`, `total`, `operaciones`, `datos`, `avisos`), `ruta_sage` (lo que se ha escrito en Sage) |
| `sagebancosjustificantes_operaciones` | operación del PDF | `estado` (PENDIENTE, ENLAZADA, DESCARTADA), `fecha`, `importe`, `sentido` (cargo/abono), `iban`, `codigocuenta`, contraparte, `decision` y `candidatos` (JSON de la última búsqueda), `enlace_clave`, `enlace_resumen` |
| `sagebancosjustificantes_enlaces` | línea de Sage enlazada | `movposicion` (único por empresa), `ejercicio`, `asiento`, `fecha`, `importe`, `codigocuenta`, `ruta` (cada línea con su asiento: las elegidas a mano pueden ser de asientos distintos) |
| `sagebancosjustificantes_eventos` | hecho del historial | `tipo` (ESTADO, EXTRACCION, BUSQUEDA, ENLACE, DESENLACE, CORRECCION, SAGE), `detalle` |

El estado del justificante se deriva de sus operaciones: ENLAZADO cuando todas están enlazadas o descartadas.

## Ficheros clave

| Fichero | Responsabilidad |
|---|---|
| `Lib/ExtractCatalog/JustificanteBancario.php` | Tipo de SageAIDocumentExtract: esquema (una entrada por operación), instrucciones y validadores |
| `Lib/Casador.php` | Puro: de una operación y las líneas de banco a los candidatos puntuados y la decisión (ninguno, único, varios; automático o no). `bloque()`: la contrapartida de cada línea por su sitio en el asiento cuando todas comparten comentario. `manual()`: el candidato de unas líneas elegidas a mano |
| `Lib/Cuentas.php` | Puro: IBAN entero, enmascarado o últimas cifras → cuenta del banco en Sage |
| `Lib/Clasificacion.php` | Puro: justificante o extracto (lo que dice el modelo, o más de 2 operaciones por página) |
| `Lib/LimitesSubida.php` | Los límites de PHP de la subida (ficheros, tamaño por fichero y total), para mostrarlos y comprobarlos |
| `Lib/Busqueda.php` | Lee Sage, rellena documento y contrapartes, llama al Casador, guarda candidatos y enlaza solo si toca. También las líneas entre las que elegir a mano (`lineasParaElegir()`) y el candidato de las marcadas (`candidatoManual()`) |
| `Lib/Correccion.php` | La corrección a mano de fecha, importe, sentido y cuenta de una operación pendiente (`valores()` es puro) |
| `Lib/Enlazador.php` | Enlazar (fichero al archivo + ruta en cada línea; todas o ninguna), desenlazar, descartar, recuperar |
| `Lib/Vigilante.php` | Líneas enlazadas que ya no existen (desenlaza y vuelve a buscar), que han cambiado de asiento, fecha o cuenta con el mismo `MovPosicion` (actualiza los datos y el literal) o que han perdido el documento (lo repara) |
| `Lib/Almacenamiento/AlmacenamientoCarpeta.php` | Dónde va el PDF al enlazar (espacio de trabajo del plugin en `DocStore`, por año) y con qué ruta lo abre Sage (URL de `url_base` con token o, sin ella, `DocStore::networkPath()`) |
| `Cron.php` | Lectura cada 5 min, búsqueda de pendientes cada hora, vigilante a las 4 h (también con el botón «Comprobar en Sage» del listado, para la empresa activa) |

## Flujo principal

1. Se suben uno o varios PDF en Bancos → Justificantes. Quedan SUBIDOS en `MyFiles/SageConnected/EMPxxxx/SageBancosJustificantes/pendientes/` (`DocStore::workspace()`).
2. El cron (o «Procesar ahora») los lee con IA: una operación por justificante del PDF. Un extracto o detalle de movimientos no es un justificante: no crea operaciones y queda BORRADO con el motivo.
3. Para cada operación se resuelve la cuenta por el IBAN (`BancosConta`) y se buscan líneas de esa cuenta a ± `dias_margen` días con el mismo importe y sentido. Candidatos: una línea, todas las del asiento sumadas (una transferencia que paga varias facturas) o las del mismo proveedor dentro del asiento. Puntúa la fecha; la contraparte del justificante en la contrapartida de la línea suma (la de su mismo comentario o, si el asiento repite el comentario en varias líneas de banco, como en los dividendos, la que la rodea); una línea con el documento de otro resta.
4. Si hay un candidato claro a ≤ `dias_automatico` días, sin documento de otro y el PDF tiene 3 operaciones o menos, se enlaza solo; si no, la operación queda pendiente con los candidatos y se elige en la ficha. Si ninguno sirve (una liquidación de comisiones que el banco agrupa y Sage apunta en un asiento por concepto), «Elegir» lista las líneas de la cuenta a ±3, 7, 15 o 31 días, del mismo sentido y sin apertura ni cierre, para marcarlas a mano; si la suma no cuadra con el justificante, se pregunta antes de enlazar.
5. Al enlazar, el PDF va al archivo (solo la primera vez): `MyFiles/SageConnected/EMPxxxx/SageBancosJustificantes/{año}/` (el espacio de trabajo del plugin, `DocStore::workspace()`, junto a `pendientes/`), con el `MovPosicion` de la primera línea de Sage como nombre (`{MovPosicion}.pdf`: no se puede buscar en la carpeta). Su ruta para Sage (la URL de `url_base` con el token permanente de MyFiles, que no depende de los permisos de la carpeta; sin `url_base`, la de red de `sage.docs_network_root`) se escribe en `DocumentoAsociado` de cada línea del candidato. Si alguna línea tiene el documento de otro, no se toca nada y se pregunta si se sustituye.
6. Las pendientes se vuelven a buscar cada hora (el pago suele contabilizarse después de bajar el justificante).

## Configuración

| Clave | Grupo | Descripción |
|---|---|---|
| `url_base` | `sagebancosjustificantes` | Esta instalación vista desde los puestos de Sage (`http://servidor/SageConnected`): Sage abre el fichero por URL con token. Vacía, se usa la ruta de red (`sage.docs_network_root` de SageCore); sin ninguna de las dos no se puede enlazar. Vacía por defecto |
| `enlace_automatico` | `sagebancosjustificantes` | Enlazar sin preguntar con un candidato claro. Por defecto, sí |
| `dias_margen` | `sagebancosjustificantes` | Días antes y después de la fecha del justificante en que se buscan líneas. Por defecto, 3 |
| `dias_automatico` | `sagebancosjustificantes` | Diferencia de fecha máxima para enlazar sin preguntar (como mucho, `dias_margen`). Por defecto, 1 |

## Restricciones para el desarrollo

- Todos los cambios, dentro de `/Plugins/SageBancosJustificantes/`. Plugin comercial: código, textos y comentarios en castellano y sin nombres de clientes.
- A Sage solo se escribe a través de SageGateway (`SageModel/DocumentoAsociado`); el resto de `SageModel/` son SELECT de una sola tabla.
- `DocumentoAsociado` tiene clave primaria solo `MovPosicion`: una línea, un documento. Lo que dice que una fila es nuestra es la ruta (`ruta` de Enlace / `ruta_sage` del justificante), no el tipo.
- El fichero solo se mueve al archivo con el primer enlace: después, otras líneas de Sage apuntan allí.
- Los modelos de FacturaScripts cargan las fechas como `d-m-Y`: para comparar, `Operacion::fechaIso()`.
- Borrar un justificante desenlaza antes todas sus operaciones (`Enlazador::borra()`): uno desenlazado y sin borrar volvería a enlazarse con la búsqueda de cada hora.
- La URL escrita en Sage lleva el token permanente de MyFiles: abre el PDF sin iniciar sesión. Si cambia `url_base`, las líneas ya enlazadas conservan la URL antigua.
- Desenlazar solo suelta el enlace local si Sage ha quitado el documento o la línea ya no existe: con cualquier otro fallo el enlace se queda (`Enlazador::desenlaza()` devuelve `false`).
- `Casador`, `Cuentas`, `Clasificacion`, `LimitesSubida`, `Estado`, `Correccion::valores()` y `AlmacenamientoCarpeta::nombre()` son puros y tienen tests (`vendor/bin/phpunit`). No modificar `vendor/` (solo PHPUnit).
