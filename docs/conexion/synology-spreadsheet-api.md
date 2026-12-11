# Synology Spreadsheet API 3.4.1 — notas de la documentación oficial

Fuente: https://office-suite-api.synology.com/Synology-Spreadsheet/v3-4-1 (requiere cuenta Synology).
Copiado de la documentación el 2026-12-09. Lo que dice «pendiente» aún no se tiene.

## Requisitos y despliegue

- Synology Office 3.7.0 o superior (imagen `3.4.1`); Office 3.6.0–3.6.2 usa la imagen `3.3.2`.
  DSM 7.2.2 nano3 o superior.
- No es parte del paquete Office: el contenedor `synology/spreadsheet-api` es un proxy entre clientes y DSM.
  Cada worker atiende a un solo usuario y un solo documento.
- Desaconsejado correrlo en el mismo DSM que Office (consume recursos al cargar documentos).
- `docker run -e AUTH_SECRET=... -p '3000:3000' synology/spreadsheet-api:3.4.1`
- Variables: `AUTH_SECRET`* (clave del JWT), `METRICS_TOKEN`, `LOKI_HOST`, `HOST` (0.0.0.0), `PORT` (3000),
  `WORKER_TIMEOUT` (600000 ms), `USER_TIMEOUT` (60000 ms).
- Solo HTTP: el HTTPS lo pone un proxy (DSM, Caddy, NGINX). En el VPS: escuchar solo en 127.0.0.1.
- Métricas: `/spreadsheets/admin/fastifyMetrics` y `/spreadsheets/admin/metrics` con `?metrics_token=`.

## Token

- `POST /spreadsheets/authorize` (sin token) con
  `{"username": "...", "password": "...", "host": "my-nas:5001", "protocol": "https"}` → `{"token": "eyJ..."}`.
  Los permisos son los de esa cuenta del DSM: sin permiso sobre el archivo no lee ni escribe.
- JWT (trae usuario, host del DSM y vencimiento). Vale 28 días, atado a la sesión del DSM: se invalida si el
  DSM se reinicia o se cierra la sesión del usuario a la fuerza.
- Se envía como `Authorization: Bearer {token}`.
- Revocar: sección «Revoke» (**pendiente**).

## Identificar el documento

`spreadsheetId`: cadena aleatoria de letras y números, sale de la URL del documento `your.domain/oo/r/{spreadsheetId}`.
Rangos en notación A1 con pestaña: `Sheet1!A1:C2` (codificar `:` como `%3A` en la URL).

## Endpoints confirmados

| Acción                  | Método y ruta                                            | Cuerpo                        | Respuesta |
|-------------------------|----------------------------------------------------------|-------------------------------|-----------|
| Documento y pestañas    | `GET /spreadsheets/{id}`                                 | —                             | `{id, properties:{title, locale}, sheets:[{properties:{title, sheetId:"sh_1", index, hidden}, rowCount, colCount, fixedColumnLeft, fixedRowTop, mergeCells}]}` |
| Leer valores            | `GET /spreadsheets/{id}/values/{range}`                  | —                             | `{range, majorDimension:"ROWS", values:[[...]]}` |
| Escribir valores        | `PUT /spreadsheets/{id}/values/{range}`                  | `{"values":[[...]]}`          | `{range, majorDimension, values}` |
| Agregar al final        | `PUT /spreadsheets/{id}/values/{range}/append`           | `{"values":[[...]]}`          | `{tableRange:"A1:D6", updates:{updateRange:"A7:B7", updateRows, updateColumns}, spreadsheetId}` |
| Crear pestaña           | `POST /spreadsheets/{id}/sheet/add`                      | `{"sheetName":"..."}`         | `{addSheet:{properties:{sheetId, title, index}}}` |
| Leer estilos            | `GET /spreadsheets/{id}/styles/{range}`                  | —                             | `{range, rows:[{values:[{userEnteredValue, effectiveValue, formattedValue, userEnteredFormat, effectiveFormat, hyperlink}]}]}` |
| Escribir estilos        | `PUT /spreadsheets/{id}/styles`                          | `{sheetName, startRow, startCol, rows:[{values:[{userEnteredFormat}]}]}` (índices desde 0) | `{}` |
| Insertar/borrar filas   | `POST /spreadsheets/{id}/batchUpdate`                    | `{requests:[{insertDimension:{range:{sheetId:"sh_1", dimension:"ROWS", startIndex, endIndex}, inheritFromBefore}}]}` | `{}` |
| Exportar a Excel        | `GET /spreadsheets/{id}/xlsx`                            | —                             | archivo `.xlsx` (sirve de respaldo antes de escribir) |

Formato de celda (`userEnteredFormat`): `numberFormat:{type, pattern}`, `verticalAlignment`, `horizontalAlignment`,
`textFormat:{bold, italic, underline, strike, color:"000000", name, size}`, `bg:"fffffe"` (hex sin #),
`wrapStrategy`, `quotePrefix`, `borders:[arriba?, ..., ..., ...]` (4 lados; orden exacto por confirmar).

**PROHIBIDO:** `POST /spreadsheets/delete` borra el documento completo. La integración nunca lo llama.

«Append» agrega a la última tabla dentro del rango.

## Pendiente de la documentación

- Sheet → Rename y Delete (borrar la pestaña temporal de pruebas; si no, se borra a mano en Synology Office).
- Batch Update: solo se documentó `insertDimension`; otras peticiones (borrar filas, copiar formato,
  validaciones/listas desplegables, filtros) no están documentadas.
- No hay endpoint de fórmulas aparte: se prueba si `values` acepta `"=SUMA(...)"` como en Google Sheets.
- No documentado: si las escrituras por API generan versiones en el historial, ni qué pasa si una analista
  tiene el documento abierto mientras escribe la API. Se comprueba con pruebas sobre la copia.

## Despliegue en el VPS (probado 2026-12-09)

- Docker (`docker.io` de Ubuntu) en el VPS; contenedor `synology-spreadsheet-api`, imagen `3.4.1`
  (Synology Office 3.8.0-22720 en el NAS), `--restart unless-stopped`, `-p 127.0.0.1:3105:3000`, `--memory 4g`.
- `/etc/synology-spreadsheet-api.env` (600): `AUTH_SECRET`, `METRICS_TOKEN`, `NODE_OPTIONS=--max-old-space-size=3072`.
  Con 1 GB el worker moría al abrir la hoja (`ERR_WORKER_OUT_OF_MEMORY`): la hoja usa ~900 MB al cargarse.
- NAS: `synology` en Tailscale `100.103.25.7`. El inicio de sesión solo funciona con `protocol: "http"`,
  `host: "100.103.25.7:5000"` (con https/5001 responde `Unauthorized`, probablemente por el certificado);
  el tráfico va dentro de Tailscale (WireGuard). Usuario del DSM: «Chat Manager» (el mismo del montaje), sin 2FA.
- Documento: `1B2S4X2Liy0VVI1UqYtqUrKcQxcE1jMT` = «COPIA ATENCION A SOLICITUDES 2026» en la carpeta ChatManager.
- Script de lectura de prueba: `/root/syno-leer.sh ["NOMBRE PESTAÑA"]` (solo lee).

## Estructura real de la copia

Pestañas (17): MAYO, DICIEMBRE 2026 (`sh_27`, ya existe), PARO DE COLOCACION, CATALOGO DE ACTIVIDADES ECONOMICAS,
NOVIEMBRE 2026 (`sh_33`), OCTUBRE 2026., AGOSTO, SEPTIEMBRE 2026, Copia de AGOSTO, JULIO, ABRIL, MARZO.,
FEBRERO 2026., ENERO 2026, COMADRES, CONTACTOS, JUNIO. Nombres sin patrón fijo (algunos con punto final).

Encabezados de NOVIEMBRE 2026 (fila 1, A..Q; la hoja tiene 24 columnas):

| Col | Encabezado         | Ejemplo                       | En la app                                   |
|-----|--------------------|-------------------------------|---------------------------------------------|
| A   | FECHA              | `46328` (serie = 02/11/2026)  | fecha del resultado                         |
| B   | SEM.               | `45`, `36`                    | **dudoso**                                  |
| C   | SUCURSAL           | Córdoba                       | Sucursal                                    |
| D   | NOMBRE DEL CLIENTE | …                             | Cliente                                     |
| E   | N.O.R.             | Refinanciamiento              | Tipo                                        |
| F   | T.C.               | S12, CRECE S12 SAC            | Producto                                    |
| G   | MONTO              | 6000                          | Monto autorizado                            |
| H   | DESEMBOLSO         | 4310.4                        | Desembolso (Resolución, no siempre)         |
| I   | DIARIO / SEMANAL   | 796                           | Cantidad a pagar (Resolución, no siempre)   |
| J   | STATUS             | AUTORIZADO                    | Resultado                                   |
| L   | V.DESEM            | SI                            | **dudoso**                                  |
| M   | OBSERVACIONES      | vacío                         | **dudoso** (¿Motivo?)                       |
| N   | NOMBRE DEL GESTOR  | LORENZO VAZQUEZ AGUILLEN /    | contacto que manda la solicitud             |
| O   | ANALISTA           | MARIBEL SOLANO MARTINEZ       | analista que completó                       |
| P   | TELEFONO           | 2714088587                    | **dudoso** (¿del cliente o del gestor?)     |
| Q   | FILA CERO          | FILA CERO                     | **dudoso**                                  |

## Integración en ChatManager (sheets:sync)

Cada solicitud completada de Mesa de Control se escribe sola en la pestaña de su mes («DICIEMBRE 2026»,
«ENERO 2027»…; se crea con los encabezados y formatos de `SYNOLOGY_SHEETS_TEMPLATE_SHEET` si falta).

| Pieza | Qué hace |
|-------|----------|
| `config/synology_sheets.php` | Variables `SYNOLOGY_SHEETS_*` (apagado por omisión) |
| `App\Providers\SynologySheetsServiceProvider` | Al completar, corregir, dividir, reabrir o marcar «No es solicitud», pone la conversación en cola |
| `App\Jobs\SyncRequestToSheet` (cola `sheets`) | Escribe desde la base de datos (fuente de verdad); si falla queda «con error» y se reintenta con espera creciente (hasta 1 h) |
| `App\Services\SynologySheets\RequestSheetRows` | Qué filas debe tener la conversación (una por solicitud si se dividió) |
| `App\Services\SynologySheets\RequestSheetSync` | Escribe: clave primero, luego valores, luego relee y verifica; una escritura a la vez (bloqueo) |
| `App\Support\Sheets\SheetRow` / `RequestWeek` / `SheetMonth` | Columnas, semana del equipo (no ISO) y pestaña del mes |
| `synology_sheet_syncs` / `synology_sheet_rows` | Estado por conversación y dónde quedó cada fila |
| `php artisan sheets:sync` | Programado cada 5 min: reintenta lo que falló o se perdió |

**Columnas por encabezado, no por letra.** La app lee la fila 1 de cada pestaña y busca cada encabezado sin
mayúsculas, acentos, espacios ni puntos («DIARIO / SEMANAL» = «Diario/Semanal»). Se pueden quitar, mover o agregar
columnas (V. SOLICITUD ya se quitó). Si una pestaña no tiene FECHA, NOMBRE DEL CLIENTE y STATUS, no se escribe y
queda con error hasta que se corrija la fila 1.

**Clave de fila:** `CM-{conversación}-{n}` bajo «ID CHATMANAGER» (si la pestaña no lo tiene, se agrega después del
último encabezado). Con ella se encuentra la fila aunque ordenen o filtren la pestaña. No borren ni editen esa columna.

| Encabezado | Cuándo se escribe | Qué lleva |
|------------|-------------------|-----------|
| FECHA, SEM., SUCURSAL, NOMBRE DEL CLIENTE, N.O.R., T.C., MONTO, STATUS, NOMBRE DEL GESTOR, ANALISTA | siempre | lo de la solicitud |
| DESEMBOLSO, DIARIO / SEMANAL | siempre (vacíos si no se aprobó) | se piden al completar un crédito aprobado |
| TELEFONO | siempre | teléfono del cliente (plantilla del asesor, o lo que escriba la analista al completar) |
| V.DESEM | al crear la fila y cuando cambia en ChatManager | SI / NO / RETRO (solo aprobadas) |
| OBSERVACIONES | al crear la fila y cuando cambia en ChatManager | lo que escriba la analista |
| FILA CERO | solo al crear la fila | «FILA CERO», marca del último registro |
| cualquier otra | nunca | del equipo |

V.DESEM y OBSERVACIONES se piden al completar y se cambian después en la tarjeta «Hoja de solicitudes» del panel
de la conversación (o por solicitud en «¿Más de una solicitud?»). Se escriben solo cuando cambian en ChatManager
(`synology_sheet_rows.notes` guarda lo último escrito): si alguien los edita a mano en la hoja, se respeta hasta
que se vuelvan a cambiar en la app. Gana el último cambio; la app no lee la hoja.

N.O.R.: el tipo tal como se eligió (Nuevo, Renovación, Adicional, Reestructura…).

- MONTO: autorizado si se aprobó; lo solicitado si se rechazó o canceló; en Reestructura, el monto total en adeudo.
- STATUS: AUTORIZADO / RECHAZADO / CANCELADO. SEM.: semana 1 = 1 de enero al primer domingo, luego lunes a domingo.
- Reabrir una solicitud deja su fila como estaba hasta que se vuelve a completar (entonces se actualiza en su lugar).
  «No es solicitud» o quitar una solicitud de una división vacía su fila.

### Variables (.env del VPS)

```dotenv
SYNOLOGY_SHEETS_ENABLED=true
SYNOLOGY_SHEETS_API_URL=http://127.0.0.1:3105
SYNOLOGY_SHEETS_USERNAME="Chat Manager"
SYNOLOGY_SHEETS_PASSWORD="(la del usuario del DSM)"
SYNOLOGY_SHEETS_DSM_HOST=100.103.25.7:5000
SYNOLOGY_SHEETS_DSM_PROTOCOL=http
SYNOLOGY_SHEETS_SPREADSHEET_ID=1B2S4X2Liy0VVI1UqYtqUrKcQxcE1jMT
SYNOLOGY_SHEETS_SINCE=2026-12-09
SYNOLOGY_SHEETS_TEMPLATE_SHEET="NOVIEMBRE 2026"
```

`SINCE`: nada completado antes de ese día se escribe (lo anterior ya está capturado a mano).

### Comandos

- `php artisan sheets:sync --check` — inicia sesión y lista las pestañas (solo lee).
- `php artisan sheets:sync --conversation=123` — escribe esa conversación ahora y dice qué hizo.
- `php artisan sheets:sync --since=2026-12-09` — pone en cola todo lo completado desde ese día.
- `php artisan sheets:sync --status` — escritas, pendientes, con error y los últimos errores.
