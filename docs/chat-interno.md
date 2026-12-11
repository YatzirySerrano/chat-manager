# Chat interno entre empleados (Incremento D)

Mensajería privada del equipo: chats uno a uno y grupos, con archivos, contadores de no leídos, búsqueda, notificaciones
y actualización en tiempo real. Es **independiente de las conversaciones con clientes**: tiene sus propias tablas, sus
mensajes nunca se envían a Meta/WhatsApp y nunca aparecen en el historial de un cliente, en reportes de atención ni en
exportaciones.

> **Respaldo de WhatsApp («Escribir a analistas»).** Es distinto de lo que describe este documento: es el canal
> «Chat interno» de **Conversaciones** (`/team-chat/internal`, permiso `team-chat.internal-channel.write`). Lo que
> escriben los gestores llega a la bandeja de Conversaciones con todas sus reglas. La paridad y la arquitectura están
> en [chat-interno/paridad.md](chat-interno/paridad.md).

Página: **Chat interno** (`/team-chat`), en el menú lateral, sección _Equipo_, visible con `team-chat.use`. El menú
muestra el total de mensajes sin leer (los chats silenciados no suman).

## Modelo de datos

| Tabla                    | Contenido                                                                                                                                                                                               | Notas                                                                                                                                                      |
| ------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `team_threads`           | `type` (`direct`/`group`/`desk`), `desk_*` (ver Mesa de control), `name`, `description`, `direct_key`, `created_by_user_id`, `archived_at`, `archived_by_user_id`, `last_message_id`, `last_message_at` | `direct_key` = `"{idMenor}:{idMayor}"`, único: **un solo chat privado por pareja**, también si ambos lo abren a la vez. Los hilos nunca se borran.         |
| `team_participants`      | `team_thread_id`, `user_id`, `role` (`member`/`admin`), `joined_at`, `left_at`, `added_by_user_id`, `removed_by_user_id`, `last_read_message_id`, `muted`                                               | Único por hilo y persona. Salir o ser retirado pone `left_at` (la fila queda como historial); volver a entrar la reutiliza.                                |
| `team_messages`          | `team_thread_id`, `user_id`, `kind` (`message`/`system`), `body`, `metadata`, `reply_to_message_id`, `client_reference`, `edited_at`, `deleted_at`                                                      | Nunca se borran físicamente. `system` registra cambios del grupo visibles para todos. `client_reference`: llave de idempotencia, única por autor.          |
| `team_attachments`       | `team_message_id`, `disk`, `path`, `original_name`, `mime_type`, `kind`, `size_bytes`, `sha256`, `purged_at`                                                                                            | El archivo vive en disco privado; la base solo guarda metadatos.                                                                                           |
| `team_message_reactions` | `team_message_id`, `user_id`, `emoji`                                                                                                                                                                   | Único por mensaje, persona y emoji (reaccionar dos veces no duplica). `emoji` con intercalación binaria (`utf8mb4_bin`). Se borran al eliminar el mensaje. |

Todas las llaves foráneas son `restrictOnDelete`/`nullOnDelete`: no hay borrados en cascada. Migraciones:
`2026_10_22_025230..025233_create_team_*_table.php` y `2026_10_22_162857_create_team_message_reactions_table.php`
(aditivas), y `2026_11_11_181505_add_client_reference_to_team_messages_table.php` (columna nula + índice único
`(user_id, client_reference)`). Las menciones se guardan en `team_messages.metadata.mentions` (ids), sin tabla propia.

Código: `app/Models/TeamChat`, `app/Actions/TeamChat`, `app/Services/TeamChat`, `app/Policies/TeamChat`,
`app/Http/Controllers/TeamChat`, `app/Http/Requests/TeamChat`, `app/Events/TeamChat`, `app/Listeners/TeamChat`,
`app/Broadcasting/TeamChat`, `routes/team-chat.php`, `routes/channels/team-chat.php`, `config/team-chat.php`,
`resources/js/pages/team-chat`, `resources/js/components/team-chat`, `resources/js/types/team-chat.ts`.

## Permisos

| Permiso                         | Significado                                                                                                                                                                              |
| ------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `team-chat.use`                 | Usar el chat interno: ver sus propios chats, escribir, iniciar chats privados. Sin él no se ve el módulo ni se recibe nada (aunque siga figurando como participante).                    |
| `team-chat.create-groups`       | Crear grupos (quien lo crea queda como administrador del grupo).                                                                                                                         |
| `team-chat.manage-groups`       | Administrar **los grupos en los que participa** como si fuera administrador del grupo (renombrar, participantes, administradores, archivar/reactivar). **No** da acceso a grupos ajenos. |
| `team-chat.cross-department`    | Iniciar chats y agregar a grupos a personas de otros departamentos.                                                                                                                      |
| `team-chat.control-desk.attend` | «Atender mesa de control»: aceptar, responder y completar solicitudes. Quien usa el chat **sin** este permiso es solicitante (ver [Mesa de control](#mesa-de-control)).                  |

**Alcance de contacto** (`TeamChatDirectory`): solo cuentas activas con `team-chat.use`. Con alcance global o con
`team-chat.cross-department` se llega a cualquiera; si no, solo a quien comparte al menos un departamento. Esto
gobierna iniciar chats y agregar personas; un hilo existente sigue disponible para sus participantes actuales.

**Roles predeterminados** (solo instalaciones nuevas, vía `DefaultRole`; `SyncRolesAndPermissions` nunca modifica roles
existentes): Superadministrador y Administrador tienen todos; Supervisor tiene los cuatro; Agente tiene
`team-chat.use`. En una instalación existente, los roles Supervisor/Agente deben recibir estos permisos desde
**Roles y permisos** (los permisos ahora aparecen disponibles en la matriz).

## Seguridad y privacidad

- **Solo los participantes actuales** acceden a un hilo, sus mensajes, sus archivos y su canal de tiempo real
  (`TeamThreadPolicy`). Única excepción: los hilos de la [Mesa de control](#mesa-de-control), que lee su solicitante
  y cualquier persona con `team-chat.control-desk.attend` (son una cola compartida, no un chat privado). Para cualquier otra persona la respuesta es **404**, idéntica a la de un hilo inexistente (no se
  confirma que exista). Mensajes y adjuntos se resuelven con _scoped bindings_: un mensaje de otro hilo no se alcanza
  aunque se participe en el hilo de la URL.
- **El Superadministrador no tiene acceso automático** a chats ajenos: no existe una habilidad "ver todo", ni consulta
  oculta, ni exportación de chats. No hay vigilancia invisible. Si en el futuro se requiere un acceso excepcional
  (p. ej. requerimiento legal), deberá diseñarse como flujo explícito con finalidad, autorización específica,
  aviso y auditoría; hoy no existe.
- **Retirados del grupo / quien sale**: pierden el acceso de inmediato, también al historial y a los archivos (decisión
  ADR-TC-2). Si vuelven a ser agregados recuperan el historial completo del grupo y solo cuentan como no leídos los
  mensajes posteriores a su reingreso.
- **Cuentas eliminadas** (eliminación lógica): se muestran como «Usuario eliminado», no se ofrecen en los selectores,
  no pueden agregarse a grupos ni nombrarse administradores, y un chat privado con una cuenta eliminada queda en solo
  lectura.
- **Búsqueda**: solo en hilos donde la persona participa hoy; nunca devuelve ni cuenta coincidencias de otros hilos.
  Mensajes eliminados y líneas de sistema no se buscan. Los comodines `%`/`_` se escapan. Devuelve las 20 coincidencias
  más recientes y `has_more` cuando hay más (la interfaz pide acotar la búsqueda).
- **Envíos tras una expulsión o un archivado**: `PostTeamMessage` (y añadir una reacción) vuelve a evaluar la política `post` dentro de su
  transacción, con la fila del hilo bloqueada (`lockForUpdate`, el mismo bloqueo que toman retirar, salir y archivar).
  Si la persona dejó de participar entre la autorización de la petición y el guardado responde 404; si el grupo se
  archivó, 403. No queda mensaje ni archivo.
- **Menciones y reacciones**: solo para participantes actuales de hilos que aceptan mensajes. El servidor descarta
  menciones a quien no participa (o al propio autor); nunca se notifica a terceros ni se revela el chat.
- **Presencia**: cada canal de presencia solo reúne a personas que pueden chatear entre sí según `TeamChatDirectory`
  y solo publica el id de cada miembro (sin nombre ni disponibilidad). Ver «Tiempo real».
- **Selector de personas**: expone solo nombre, departamentos y disponibilidad (sin correo).
- Texto plano: los mensajes se muestran como texto (saltos de línea preservados), nunca como HTML.

## Funciones

- **Chats privados**: «Nuevo → Chat privado». Si ya existía, se abre el mismo.
- **Grupos**: nombre (2–80), descripción opcional (≤500), participantes (máximo `TEAM_CHAT_GROUP_MAX_PARTICIPANTS`,
  100 por omisión). Administradores del grupo (o quien tenga `manage-groups` y participe): renombrar, agregar, retirar,
  nombrar/quitar administradores, archivar y reactivar. Un grupo siempre conserva un administrador: si el último sale o
  es retirado, el miembro más antiguo activo pasa a serlo (línea de sistema visible). Si todos salen, el grupo se archiva.
- **Archivar ≠ eliminar**: un grupo archivado conserva el historial para sus participantes, no acepta mensajes y puede
  reactivarse. Los hilos nunca se eliminan.
- **Mensajes**: texto multilínea (≤ `TEAM_CHAT_MESSAGE_MAX_LENGTH`, 4000), Enter envía y Shift+Enter agrega línea,
  emojis rápidos, responder a un mensaje, editar los propios (marca «Editado») y eliminarlos.
- **Envío idempotente**: cada mensaje lleva `client_reference` (UUID generado por el navegador; opcional para clientes
  antiguos). Si la respuesta se pierde (sin conexión, error 5xx) el compositor conserva el borrador y la misma
  referencia y avisa «No se pudo confirmar si tu mensaje se envió. Vuelve a enviarlo: si ya había llegado, no se
  duplicará.»; el reintento del mismo mensaje responde 200 con el mensaje guardado (`replayed: true`) sin guardarlo,
  emitirlo ni notificarlo otra vez, y sin volver a escribir sus archivos. Cambiar el texto, los archivos o la respuesta
  lo convierte en un mensaje nuevo con otra referencia; un rechazo (4xx, validación) o una subida cancelada también.
  La referencia es única por autor: usarla en otro chat responde 422 en `client_reference`. Un reintento de quien ya
  no participa responde 404, como cualquier envío.
- **Citas aisladas por hilo**: `reply_to_message_id` solo acepta mensajes del mismo hilo y `ids[]` del historial solo
  devuelve mensajes del hilo de la URL; quien salió de un grupo no puede citar ni pedir sus mensajes desde otro chat.
- **Menciones (@)**, solo en grupos: al escribir `@` el compositor sugiere a los demás participantes activos (flechas,
  Enter/Tab para elegir, Esc para cerrar). Se envían los **ids** elegidos (`mentions[]`, máximo `max_mentions` = 20),
  no se interpreta el texto por nombre porque los nombres no son únicos; antes de enviar se descartan las menciones
  cuyo `@Nombre` ya no está en el texto. El servidor conserva solo participantes activos distintos del autor; en un
  chat privado responde 422. El mencionado recibe una notificación urgente (`TeamChatMention`) en lugar de la normal,
  aunque haya silenciado el grupo; la notificación se deduplica por mensaje, así que un reintento del aviso no la
  repite. **Editar un mensaje no cambia sus menciones ni vuelve a notificar.** La burbuja resalta los `@Nombre` como
  texto (nunca HTML).
- **«Escribiendo…»**: mientras se escribe, el compositor envía como máximo una señal cada 3 s
  (`POST threads/{thread}/typing`, 30/min). El servidor autoriza cada llamada con la política `post` y emite
  `.typing` {user_id} en el canal del hilo, con el autor que pone el servidor (no el cliente). No se guarda nada; el
  aviso desaparece a los 5 s sin señales o al llegar el mensaje de esa persona. Se eligió una señal del servidor en
  lugar de un _whisper_ (evento de cliente) porque en un canal privado Reverb no garantiza la identidad del emisor y
  habilitar eventos de cliente los abriría en todos los canales privados; `config/reverb.php` sigue sin aceptar
  eventos de cliente. Es la única señal que se publica de forma síncrona durante la petición: si Reverb falla, la
  petición sigue respondiendo 204 (el envío ocurre dentro de `rescue`).
- **Publicar bajo bloqueo**: `PostTeamMessage` y añadir una reacción bloquean la fila del hilo (y, en la reacción,
  también la del mensaje) y vuelven a evaluar la política dentro de la transacción. Un mensaje enviado justo después
  de una expulsión responde 404 y uno enviado tras un archivado 403, sin dejar mensaje ni archivo; no se puede
  reaccionar a un mensaje que se eliminó a la vez.
- **Reacciones**: lista blanca `team-chat.reactions` (👍 ❤️ 😂 😮 😢 🙏 ✅ 👀). Botón «Reaccionar» en cada mensaje y
  chips con el contador (la propia resaltada, nombres al pasar el cursor); pulsar un chip propio la retira. Añadir y
  retirar son idempotentes (llave única + `insertOrIgnore`), no notifican ni se auditan, y emiten
  `thread.changed` {reason: message.updated, message_id} para refrescar el mensaje. No se puede reaccionar a mensajes
  eliminados o de sistema ni en grupos archivados.
- **Eliminar un mensaje** (solo su autor): borra su texto y sus archivos para todos, de forma irrecuperable; queda la
  marca «Mensaje eliminado» para no romper el orden ni las respuestas (ADR-TC-3).
- **Historial**: paginación por cursor (`before`/`after`, 30 por página) estable aunque lleguen mensajes nuevos;
  `?around={id}` abre el hilo centrado en un mensaje (resultados de búsqueda, saltar a la respuesta). Saltar a una cita
  no cargada o «Ir al final» conservan la búsqueda, el filtro y el tamaño de la lista (`search`, `filter`, `limit`).
- **Pantallas táctiles**: los botones «Reaccionar» y «Acciones del mensaje» solo se ocultan hasta pasar el cursor con
  ratón en pantallas anchas; con el foco del teclado o el menú abierto se muestran, y en teléfonos y tabletas táctiles
  están siempre visibles. En la lista, el botón «Vista previa» también es visible en pantallas táctiles (además de
  mantener pulsado).
- **No leídos**: por hilo y total (badge del menú y encabezado). El marcador de lectura solo avanza; se actualiza al
  ver el final del chat con la pestaña visible **y la ventana con foco** (fase 5.2.1: una ventana visible junto a otra
  aplicación ya no marca como leído). Los mensajes propios, los de sistema y los eliminados no cuentan.
  Silenciar un chat lo excluye del badge global (sigue mostrando su contador en la lista).
- **«Visto»**: en chats privados, bajo tu último mensaje cuando la otra persona ya lo leyó; cada mensaje propio lleva
  además una palomita (enviado) o dos (leído).
- **Historial (2026-11-13)**: separadores de día fijos al desplazar («Hoy», «Ayer», fecha), mensajes seguidos de la
  misma persona agrupados (nombre solo en el primero, avatar y esquina solo en el último; 5 min), línea «Mensajes
  nuevos» donde quedó la lectura al abrir, botón para ir al final con el número de mensajes nuevos, enlaces web
  detectados (se abren en otra pestaña; el texto nunca es HTML), «Copiar texto» en el menú del mensaje, y carga de
  mensajes anteriores al acercarse al inicio sin mover lo que se lee. Al editar, el editor queda abierto con su error
  si el servidor rechaza el cambio; las reacciones se muestran al instante y se corrigen con la respuesta.
- **Disponibilidad**: punto de estado con la disponibilidad declarada por la persona (Disponible/No disponible, la misma
  de la atención de conversaciones). Es un estado operativo, no de conexión.
- **En línea**: punto verde en el avatar (y «En línea» en el encabezado del chat privado y en la información del
  grupo) cuando la persona tiene la aplicación abierta en cualquier página. Es independiente de la disponibilidad: se
  puede estar en línea y «No disponible». Sin conexión en tiempo real no se muestra a nadie en línea.
- **Filtros** de la lista: ver [Filtros de la lista](#filtros-de-la-lista).
- **Notificaciones**: cada mensaje emite `TeamMessagePosted`; el módulo de notificaciones
  (`App\Listeners\Notifications\NotifyTeamChatMessage`) avisa a los demás participantes activos que no silenciaron el
  hilo. Desde la fase 5.2.1 el aviso se anuncia en la página con remitente y vista previa; ver
  [Avisos del chat interno](#avisos-del-chat-interno-fase-521) y
  [notificaciones-y-horarios.md](notificaciones-y-horarios.md).
- **Apariencia del chat** (fase 5.2.1): botón de paleta en el encabezado del hilo; ver
  [Personalización](#personalización-de-colores-fase-521).

## Mesa de control

Una mesa de ayuda dentro del chat interno, con el mismo flujo que la bandeja de conversaciones de clientes (esperar →
aceptar → atender → completar), pero entre personas del equipo.

### Quién es quién

- **Auditoras**: `team-chat.use` + `team-chat.control-desk.attend` («Atender mesa de control», asignable desde
  _Roles y permisos_, grupo _Chat interno_). Conservan su chat normal (privados y grupos) y además ven la sección
  **Mesa de control**.
- **Solicitantes**: `team-chat.use` **sin** ese permiso. Su chat interno muestra **un solo contacto, «Mesa de
  control»**: sin búsqueda, filtros, chats privados ni grupos, y no pueden crearlos. Se aplica también en el servidor:
  `TeamThreadPolicy` (`startDirect`, `createGroup` y cualquier hilo que no sea su mesa responden 403/404, incluso sus
  chats y grupos anteriores), `TeamChatDirectory` (no llegan a nadie y nadie llega a ellas: el selector de personas
  solo ofrece auditoras), `TeamThreadListQuery`, `TeamUnreadCounter` (el badge solo cuenta su mesa), la búsqueda y
  los avisos (`NotifyTeamChatMessage` ya no les avisa de sus grupos anteriores).
- **Rol «Cliente»** (predeterminado, lo crea `app:sync-permissions`): solo `team-chat.use`. Es para colaboradores
  externos: al entrar llegan directo al chat interno (`LandingPage`) y su único contacto es «Mesa de control», como un
  WhatsApp con un solo chat, sin depender de Meta. Para dar de alta uno, crea el usuario con el rol «Cliente».
- **Auditoras y administradores también escriben a la mesa**: en la sección «Mesa de control», el botón «Escribir a la
  mesa» (`POST team-chat/desk`, `TeamDeskController@open`) abre su propia mesa (creada la primera vez). Su solicitud
  aparece en «Pendientes» para toda la mesa, ella incluida (también recibe el aviso), y la puede aceptar cualquiera,
  ella misma también (útil si está sola en la mesa o para probar). Al completarla sigue participando en su propia mesa.
- **Despliegue sin sorpresas**: la migración otorga el permiso a la autoridad raíz, al Administrador y a **todo rol
  existente que ya tenía `team-chat.use`**, y los roles predeterminados Supervisor y Agente lo incluyen en su
  definición. Así nadie pierde sus chats al actualizar. **Para convertir un rol en solicitante, quítale el permiso**
  (o crea un rol con `team-chat.use` sin él).

### Modelo de datos

Hilo de tipo `desk` en `team_threads` (una mesa por solicitante), con columnas aditivas y nulas
(`2026_11_17_120000_add_control_desk_to_team_threads_table.php`):

| Columna                                           | Uso                                                                                                         |
| ------------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| `desk_requester_id`                               | La solicitante. **Único**: abrir el chat dos veces a la vez nunca crea dos mesas.                           |
| `desk_status`                                     | `pending` (en espera, sin asignar), `open` (en atención), `closed` (completada). Nulo: aún sin solicitudes. |
| `desk_assigned_user_id`                           | Auditora que atiende la solicitud abierta (nulo en espera y al completarse).                                |
| `desk_requested_at`                               | Cuándo entró la solicitud actual a la lista de espera (ordena «Pendientes» y «Mías»).                       |
| `desk_request_message_id`                         | Primer mensaje de la solicitud actual (desde ahí cuentan los no leídos de quien la acepta).                 |
| `desk_accepted_at`                                | Cuándo se aceptó.                                                                                           |
| `desk_completed_at` / `desk_completed_by_user_id` | Última vez que se completó y quién.                                                                         |

Índices `(type, desk_status, desk_requested_at)` y `(desk_assigned_user_id, desk_status)`. La mesa se crea al abrir
el chat por primera vez (`ControlDesk::threadFor()`), con la solicitante como única participante permanente.

### Ciclo de una solicitud

1. **En espera**: cuando la solicitante escribe (texto, fotos, videos o documentos, como en cualquier hilo) y su mesa
   no está abierta (nueva o completada), pasa a `pending` sin asignar («vuelve a la lista de espera»). Lo decide
   `ControlDesk::messagePosted()` dentro de la transacción de `PostTeamMessage`, con la fila del hilo bloqueada.
2. **Aceptar solicitud** (`POST team-chat/threads/{thread}/desk/accept`, `AcceptDeskRequest`): queda `open`, asignada
   a la auditora (`desk_accepted_at`), aunque tenga mensajes sin leer. Ella entra como participante (recibe los avisos
   y el contador de no leídos; todo lo de esta solicitud cuenta como no leído). Se registra la línea de sistema
   «Laura aceptó la solicitud.». Se abre la solicitud en «Mías».
3. **Mensajes con la solicitud abierta**: siguen con la misma auditora, aunque no los haya leído.
4. **Solicitud completa** (`POST …/desk/complete`, `CompleteDeskRequest`): solo quien la atiende. Queda `closed` con
   `desk_completed_at`/`desk_completed_by_user_id`, la línea «Laura marcó la solicitud como completa.» y la auditora
   deja de participar (puede seguir leyéndola desde «Completadas»).
5. Si la solicitante vuelve a escribir, el ciclo empieza otra vez en el paso 1.

**Concurrencia**: aceptar bloquea la fila del hilo (`lockForUpdate`), así que si dos auditoras aceptan a la vez la
segunda recibe «Otra persona de la mesa de control ya aceptó esta solicitud.» (`TeamDeskConflict`: _toast_ de error y
`errors.desk`, o 409 `desk_conflict` en JSON); también bloquea la fila de la auditora, lo que serializa dos pestañas
suyas. Aceptar una solicitud que ya es suya no hace nada (idempotente). Completar también bloquea el hilo: un mensaje
enviado al mismo tiempo queda completo antes o después.

**Límite de atención simultánea**: es **el mismo número** que limita las conversaciones de clientes de esa persona
(`ConversationAccess::attentionLimit()`: su límite propio `users.max_open_conversations` y, si no tiene, el de la
plataforma `operations.max_open_conversations_per_agent`; aquí no hay departamento). Se cuenta **por separado**: las
solicitudes abiertas de la mesa contra ese número, sin sumar las conversaciones que atiende (y viceversa). Con el límite
alcanzado: «Ya atiendes el máximo de N solicitudes de la mesa de control. Marca alguna como completa antes de aceptar
otra.». La carga se lee con lectura bloqueante bajo el bloqueo de su fila.

### Lo que ve cada quien

- **Solicitante**: el contacto «Mesa de control» con una barra de estado («Tu solicitud está en espera / en
  atención / se completó…»). Ve el nombre de quien le responde en cada mensaje y en las líneas de sistema, pero no
  la lista de participantes ni quién tiene asignada la solicitud.
- **Auditoras**: arriba de la lista, «Chat privado» (predeterminada) | «Mesa de control» (con el número en espera). La sección tiene pestañas
  con contador: **Pendientes** (por omisión; la solicitud más reciente arriba, con botón «Aceptar» en cada fila),
  **Mías** (las que atiende, **la más antigua arriba**, con sus no leídos) y **Completadas** (la más reciente arriba), y
  el texto «Atiendes N de M solicitudes simultáneas». La URL guarda la pestaña (`?desk=pending|mine|completed`, también
  con una solicitud abierta). Al abrir una solicitud, una barra bajo el encabezado ofrece «Aceptar solicitud» o
  «Solicitud completa», o dice quién la atiende.
- **Lectura compartida**: toda auditora puede **leer** cualquier solicitud (pendiente, en atención o completada) y sus
  archivos; **solo la asignada responde** (las demás ven «Otra persona de la mesa de control atiende esta solicitud.»).
  En espera nadie responde hasta aceptarla («Acepta la solicitud para responder.»). La mesa no es un chat privado: es
  una cola compartida del equipo que la atiende.
- Las solicitudes no aparecen en la lista normal de chats de las auditoras (ni en «Todos»); sí cuentan en su badge
  mientras las atienden.

### Seguimiento: notas, etiquetas, vista previa y reportes

Como en una conversación de cliente, quien atiende la mesa tiene en cada solicitud el botón **«Seguimiento»** (barra
de estado), que abre un panel con:

- **Etiquetas** del catálogo (con `tags.assign`; tabla `team_thread_tag`). Se ven también en las filas de la sección.
- **Notas internas** (`team_desk_notes`): cualquiera de la mesa escribe; solo su autor edita o elimina. La solicitante
  nunca las ve (`desk_details` llega nulo para ella y las rutas responden 404).
- **Descargar expediente** (`desk-request-dossier`, PDF o Excel): datos de la solicitud, notas y mensajes con sus
  archivos.

En la sección, cada fila tiene **vista previa** (el ojo, igual que los chats; no mueve la posición de lectura) y el
encabezado ofrece **Exportar** la pestaña actual (`desk-requests`, con `reports.export`): solicitante, estado, quién
atiende, tiempos, etiquetas, mensajes y notas. Código: `TeamDeskDetailsController`,
`app/Reports/Definitions/{DeskRequestsReport,DeskRequestDossierReport}.php`, `DeskFollowUpSheet.vue`. Pruebas:
`tests/Feature/TeamChat/DeskFollowUpTest.php`.

### Tiempo real

Pedir, aceptar y completar emiten `TeamThreadChanged` (`reason: desk`) con todas las auditoras como afectadas, y cada
mensaje de una mesa avisa a todas por `users.{id}` (`.team-chat.changed`): sus listas (`deskInbox`, `deskPending`) se
recargan solas; el hilo abierto recibe `thread.changed` y vuelve a pedir su estado (botones, barra). Sin Reverb, la
lista se refresca cada 20 s como el resto del chat. **Solicitud nueva**: el mensaje que la pone en espera avisa en la
campana (y con sonido/notificación del sistema según preferencias) a todas las auditoras activas (también a la solicitante si atiende la mesa)
(`NotifyDeskRequest`, tipo `team-chat.desk-request`, urgente, agrupado en un solo aviso); al aceptarse o completarse
el aviso queda como informativo («Ya la atiende alguien…»). La auditora asignada recibe además los avisos normales de
los mensajes de su solicitud.

Código: `app/Services/TeamChat/ControlDesk.php`, `app/Actions/TeamChat/{AcceptDeskRequest,CompleteDeskRequest,DeskInboxQuery}.php`,
`app/Http/Controllers/TeamChat/TeamDeskController.php`, `app/Exceptions/TeamDeskConflict.php`,
`app/Enums/TeamChat/TeamDeskStatus.php`, `resources/js/components/team-chat/{DeskRequestItem,DeskRequestBar}.vue`.
Pruebas: `tests/Feature/TeamChat/ControlDeskTest.php`.

**Pendiente / fuera de alcance**: no hay pestaña de solicitudes «en atención por otras» ni reasignación o liberación
manual (si una auditora pierde el permiso, sus solicitudes abiertas siguen a su nombre hasta que alguien con acceso a
la base las libere); no hay búsqueda dentro de la sección ni historial por ciclo (las columnas guardan solo la
solicitud actual y la última finalización; el historial completo queda en los mensajes y líneas de sistema).

## Filtros de la lista

Mismo patrón, componentes (`resources/js/components/filters/*`) y movimiento que la bandeja de conversaciones
([bandejas-y-asignacion.md §Filtros rápidos](bandejas-y-asignacion.md#filtros-rápidos-de-la-lista-noviembre-2026)):

- **Búsqueda** siempre visible con × para limpiar y atajo «/» o Ctrl+K; Escape limpia; flecha abajo pasa al primer
  chat y las flechas recorren la lista. Las palabras se marcan en el título de cada chat y en los resultados «En
  mensajes».
- **Pestañas de alcance** (`filter`): Todos, Privados, Grupos, Archivados. Un segundo clic vuelve a «Todos».
- **Interruptores combinables** con su contador dentro del alcance (`threadCounts`): «No leídos» (`unread=1`) y
  «Menciones» (`mentions=1`: grupos con mensajes sin leer que te mencionan; se oculta en «Privados»). Los valores
  antiguos `filter=unread` y `filter=mentions` siguen funcionando: el servidor los normaliza al interruptor sobre
  «Todos» (`TeamThreadListQuery::normalize()`).
- Las menciones se leen de `team_messages.metadata->mentions` solo entre los mensajes sin leer de la persona
  (`TeamUnreadCounter::mentionsPerThread()`, `JSON_CONTAINS`).
- La URL guarda los filtros y el navegador recuerda la última combinación (`team-chat.filters`, con lectura del
  antiguo `team-chat.filter`); solo se restaura en una visita sin filtros en la URL.
- Lista vacía por filtros: «No hay chats con estos filtros» (o «Estás al día» / «Nadie te ha mencionado») con
  «Limpiar filtros». Cambios pequeños en vivo animan las filas; un filtro nuevo no.

Pruebas: `tests/Feature/TeamChat/TeamThreadFiltersTest.php`.

## Adjuntos

- **Almacenamiento (desde 2026-11-11):** los archivos nuevos se guardan con `MediaDisk`, en el mismo disco privado que
  los adjuntos de WhatsApp (`MEDIA_DISK`), en la carpeta legible del chat (`Chat interno/Ana Lopez y Beto Ruiz/2026-11 Noviembre/2026-11-12 09.05.40 Video de Ana Lopez.mp4`; los anteriores conservan `team-chat/{aaaa}/{mm}/{uuid}` hasta ejecutar `storage:reorganize-media`). Cada
  escritura se verifica (resultado, existencia y tamaño) y el disco queda registrado en `team_attachments.disk`. Si el
  almacenamiento no está listo (disco externo incompleto, `MEDIA_DISK_REQUIRED` con disco local, disco público) o la
  escritura falla, el mensaje **no se guarda** y la respuesta es 503 `{code: "storage_unavailable"}` con «No fue
  posible guardar el archivo porque el almacenamiento de archivos no está disponible…»; nunca se guarda en otro disco
  en silencio. Un mensaje solo de texto no depende del almacenamiento. Los archivos cuentan en el uso y la cuota del
  disco de medios.
- **`TEAM_CHAT_DISK` (obsoleto para archivos nuevos):** solo se conserva por compatibilidad. Los archivos guardados
  antes en ese disco se siguen sirviendo y borrando desde el disco que registra cada fila, así que ese disco debe
  seguir configurado (y privado) mientras existan; el chequeo de privacidad de `app:preflight` lo sigue revisando.
- Validación del **contenido real** con `finfo` (nunca el tipo que declara el navegador) y coherencia con la extensión.
  Permitidos: JPEG, PNG, GIF, WebP, PDF, TXT/LOG, CSV, Word/Excel/PowerPoint (97 y OOXML), OpenDocument texto/hoja,
  MP3, OGG/OPUS, M4A, AAC, WAV, AMR, MP4/M4V y, desde 2026-11-12, lo que graban los teléfonos: MOV (iPhone), WebM, 3GP
  y fotos HEIC/HEIF (estas se descargan, no se muestran en línea; el selector de archivos no las lista para que el
  iPhone entregue sus fotos como JPEG). Nunca HTML, SVG, scripts ni ejecutables. Los OOXML/ODF que `finfo` reporta como ZIP se aceptan solo
  si contienen el manifiesto de su formato.
- Límites: `TEAM_CHAT_MAX_KILOBYTES` (51 200 KB, 50 MB, desde 2026-11-12; antes 10 240 KB, donde casi ningún video de
  teléfono cabía) por archivo y `TEAM_CHAT_MAX_FILES` (5) por mensaje. Un `.env` que fije el valor anterior lo
  conserva. Los tamaños se muestran en MB decimales, como en el compositor de clientes; si el límite de subida de PHP
  del servidor es menor, el compositor lo dice antes de enviar.
- **Compositor (fase 5.2.1)**: un mensaje puede llevar solo archivos (el texto es opcional junto a un archivo). Antes de
  subir se descartan, cada uno con su motivo, los archivos que superan el límite del chat, los que superan el límite de
  subida de PHP de este servidor (`limits.server`, «… pesa 2.2 MB y el servidor de Chat Manager acepta hasta 2.1 MB; un
  administrador puede ampliar el límite.») y los que, sumados, superan `post_max_size` («envíalos en varios
  mensajes»). Durante la subida se ve una barra de progreso con porcentaje (luego «procesando…») y **«Cancelar
  envío»** mientras aún viajan los bytes; al cancelar, los archivos siguen adjuntos («Se canceló el envío…»). Los
  errores del servidor llegan por archivo (`attachments.N`): el chip del archivo se marca en rojo, lleva «(no se pudo
  enviar)» para lectores de pantalla y `aria-describedby` hacia su error. Un archivo que PHP rechazó
  (`UPLOAD_ERR_INI_SIZE`, `PARTIAL`…) responde con su causa y su `code` estable (`AttachmentRejected`, misma tabla que
  [mensajería §4.2](mensajeria-whatsapp.md#42-saliente)), nunca con «Escribe un mensaje o adjunta un archivo»; un 413
  muestra el mensaje del límite del servidor. Quitar un archivo limpia los errores (sus posiciones ya no existen).
- Descarga solo por `GET team-chat/threads/{thread}/messages/{message}/attachments/{attachment}`, que vuelve a autorizar.
  `Content-Disposition: attachment` salvo `?inline=1` para imágenes seguras y PDF, y para audio y video reproducibles
  (`playable_types`), que se sirven con **rangos de bytes** (`206`, `Accept-Ranges`): Safari, y por lo tanto todo
  iPhone, no reproduce un video sin ellos. El chat los reproduce en la burbuja (el video no descarga nada hasta pulsar
  reproducir) y las imágenes se abren en un visor dentro de la app. Siempre
  `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`, `Referrer-Policy: no-referrer` y CSP con `sandbox` (salvo la vista previa de PDF, porque los navegadores no muestran un PDF dentro de un documento aislado). No hay URLs públicas ni
  permanentes. Nombre mostrado saneado (sin rutas, comillas ni caracteres de control). SHA-256 guardado.
- **Vista previa y visor (2026-11-13)**: la burbuja muestra las imágenes en una cuadrícula con su miniatura
  (`thumb_url`, `?thumb=1`: `MediaThumbnails` la genera la primera vez en `Miniaturas del sistema/` del mismo disco
  privado, con la misma autorización y cabeceras, y `MediaDisk::discard()` la borra con el original; GIF, WebP, PNG con
  transparencia e imágenes pequeñas responden el original en línea). El original solo se pide al abrir el visor
  (`TeamMediaViewer`: zoom con botones, rueda, doble toque y teclas `+`/`−`/`0`, arrastre para desplazar, anterior y
  siguiente con flechas o deslizando, descarga; recorre imágenes, videos y PDF de los mensajes cargados). El video
  muestra su primer fotograma y su duración (solo pide el encabezado, por rangos, cuando está cerca de la pantalla) y
  se reproduce en la burbuja o en el visor; el audio tiene reproductor propio (avance con puntero y teclado, duración,
  velocidad 1×/1.5×/2×, uno a la vez); los demás archivos son tarjetas con tipo, nombre y tamaño.
- **Adjuntar (2026-11-13)**: además del selector, **Ctrl+V** de una captura (recorte de Windows, Impr Pant) o de
  archivos copiados, y **arrastrar y soltar** sobre toda la ventana del chat (capa «Suelta los archivos para
  adjuntarlos»; las carpetas se rechazan con su motivo). Pegar texto sigue pegando texto (si el portapapeles trae texto
  e imagen, gana el texto). Una captura pegada se llama `Captura aaaa-mm-dd hh.mm.ss.png`. Todo pasa por
  `screenFiles()` (`teamChatFormat.ts`): tipo no permitido, archivo vacío, límite del chat, límite del servidor,
  duplicado, máximo por mensaje y peso total, cada uno con su mensaje. Los borradores muestran miniatura (imagen y
  video, desde el propio archivo), tipo y tamaño, y se pueden ver en grande antes de enviar. El texto en curso se
  recuerda por chat en la pestaña (`sessionStorage`); los archivos no.
- Si el archivo falta en disco, la descarga responde 404 y se registra una advertencia (sin datos del archivo).
- Al eliminar el mensaje el archivo se borra del disco que registra el adjunto (después del commit; un fallo del
  almacenamiento se registra y no deshace la eliminación) y el adjunto queda con `purged_at`.
- Respaldo: incluir `Chat interno/` (y `team-chat/` mientras existan archivos anteriores) del disco de medios (bucket o `storage/app/private`) y, si hay archivos anteriores,
  el disco `TEAM_CHAT_DISK`, junto con la base de datos.

## Rutas (todas bajo `auth` + `verified`)

| Método          | Ruta                                                                      | Uso                                                             |
| --------------- | ------------------------------------------------------------------------- | --------------------------------------------------------------- |
| GET             | `/team-chat`                                                              | Página con la lista (`search`, `filter`, `limit`)               |
| GET             | `/team-chat/threads/{thread}`                                             | Página con el hilo abierto (`around` opcional)                  |
| GET             | `/team-chat/people`                                                       | JSON: personas contactables (`search`, `exclude_thread`)        |
| GET             | `/team-chat/search?q=`                                                    | JSON: mensajes en hilos propios (60/min)                        |
| POST            | `/team-chat/direct`                                                       | Abrir/crear chat privado (`user_id`)                            |
| POST            | `/team-chat/groups`                                                       | Crear grupo                                                     |
| PUT             | `/team-chat/threads/{thread}`                                             | Renombrar / descripción                                         |
| POST            | `/team-chat/threads/{thread}/archive` · `/unarchive` · `/leave`           | Archivar, reactivar, salir                                      |
| PUT             | `/team-chat/threads/{thread}/mute`                                        | Silenciar (`muted`)                                             |
| POST            | `/team-chat/threads/{thread}/read`                                        | Avanzar marcador (`message_id`), responde el total sin leer     |
| POST/PUT/DELETE | `/team-chat/threads/{thread}/participants[/{user}]`                       | Agregar / rol / retirar                                         |
| GET/POST        | `/team-chat/threads/{thread}/messages`                                    | JSON: historial (`before`, `after`, `ids[]`) / enviar (120/min) |
| PUT/DELETE      | `/team-chat/threads/{thread}/messages/{message}`                          | Editar / eliminar propio                                        |
| PUT/DELETE      | `/team-chat/threads/{thread}/messages/{message}/reactions`                | JSON: añadir / retirar la reacción propia (`emoji`, 120/min)    |
| POST            | `/team-chat/threads/{thread}/typing`                                      | Señal «escribiendo…» (204, 30/min, no se guarda)                |
| POST            | `/team-chat/threads/{thread}/desk/accept` · `/desk/complete`              | Mesa de control: aceptar / completar (60/min)                   |
| GET             | `/team-chat/threads/{thread}/messages/{message}/attachments/{attachment}` | Descarga autorizada                                             |
| PUT/DELETE      | `/team-chat/threads/{thread}/appearance`                                  | JSON: colores propios del hilo (`routes/personalization.php`)   |

## Tiempo real

Canales (`routes/channels/team-chat.php`, autorizados en cada suscripción contra datos frescos):

- `team-chat.threads.{id}` — participantes actuales con `team-chat.use` (`TeamThreadChannel`). Eventos:
  `.message.created` {message_id}, `.thread.changed` {reason, message_id?}, `.read` {user_id, message_id},
  `.typing` {user_id} (efímero, emitido al momento por el servidor).
- `users.{id}` — `.team-chat.changed` {thread_id, reason}: refresca lista y badge.
- Presencia (`TeamPresenceChannel`, `TeamDepartmentPresenceChannel`), siempre con `team-chat.use` y cuenta activa:
  `presence-team` para quien llega a todos (alcance global o `team-chat.cross-department`) y
  `presence-team.departments.{id}` para los miembros de cada departamento. Así cada canal solo reúne a personas que
  pueden chatear entre sí y nadie conoce a usuarios fuera de su alcance. La carga útil de cada miembro es solo
  `{id}`. El servidor publica la lista de canales del usuario en la prop compartida `realtime.presence_channels`;
  `useTeamPresenceConnection()` (montado en `AppLayout`) se une a ellos en todas las páginas con
  `joinPresence()` de `resources/js/lib/realtime`, y `useTeamPresence().isOnline(id)` lo consulta.

Las cargas útiles son solo IDs (nunca texto ni nombres de archivo). Flujo: acción → evento de dominio
(`TeamMessagePosted`, `TeamThreadChanged`, `TeamThreadRead`, despachados después del commit) →
`BroadcastTeamChatActivity` → `TeamThreadSignal` / `TeamChatUserSignal` (cola `realtime`) → el cliente vuelve a
pedir datos a endpoints que autorizan otra vez. Los cambios de membresía emiten además `UserAccessChanged`
(`team-chat.membership`) para que el cliente re-autorice sus canales. Sin Reverb, la lista se refresca cada 20 s y el
chat abierto consulta mensajes nuevos cada 15 s; al reconectar se recupera lo perdido: los mensajes nuevos **y** el
estado actual de los ya mostrados (ediciones, eliminaciones y reacciones ocurridas sin conexión; `ids[]` en lotes de
50). Sin tiempo real, la consulta de cada 15 s también refresca los 50 mensajes mostrados más recientes. Ver [tiempo-real.md](tiempo-real.md).

Pruebas de envío y resiliencia (2026-11-11): `tests/Feature/TeamChat/{TeamMessagesTest,TeamAttachmentsTest,TeamThreadPreviewTest}.php`
y `tests/e2e/chat-interno-envio.mjs` (`E2E_REVERB=1`; tiempo real entre dos personas, reintento tras respuesta perdida,
refresco al reconectar, salto a cita con filtros, tableta táctil 768 px, teléfono 390 px y ratón).

## Auditoría

Se auditan las operaciones de administración de grupos: `team_chat.group_created`, `group_updated` (cambios de nombre
y descripción), `participants_added`, `participant_removed`, `participant_role_changed`, `group_archived`,
`group_unarchived`. Nunca se audita el contenido de mensajes. Los chats privados, enviar, editar, eliminar mensajes,
leer y silenciar no se auditan (son actividad privada, no administración). Las acciones del Superadministrador quedan
restringidas como en el resto del sistema.

## Correcciones de la fase 5.2

- **Señal durante una carga:** si llegaba un mensaje mientras el chat abierto aún cargaba el anterior, la señal se
  descartaba y el mensaje no aparecía hasta otra señal. Ahora una señal recibida durante una carga en curso se agrupa
  en una recarga más al terminar (`pages/team-chat/Index.vue`, `components/team-chat/ChatWindow.vue`).
- **Respuesta vieja de lectura:** la respuesta de «marcar como leído» del chat abierto podía llegar después de una
  recarga más reciente y devolver el contador de no leídos a un valor anterior. Ahora una respuesta de lectura solo se
  aplica si ninguna visita que trae los totales empezó después; si no, una recarga en vivo fija los valores.
- Escenario: `tests/e2e/realtime.mjs` (pasos 6b y 6c), 21/21 en cinco corridas seguidas.
- **Causa raíz del fallo original de la fase 5.1 no determinada:** las dos carreras anteriores se reprodujeron de forma
  determinista y se corrigieron, pero no está probado que fueran la causa del fallo intermitente observado en la fase
  5.1. Si reaparece, conservar el registro del escenario y las capturas.

## Avisos del chat interno (fase 5.2.1)

Antes, un mensaje interno solo sumaba en la campana: no había _toast_, ni sonido por omisión, ni texto útil. Ahora:

- **Se anuncia en la página.** `NotificationKind::TeamChatMessage` entra en `announcesInPage()` (como las urgentes y
  `conversation.message`): _toast_ con «Abrir» y botón de cerrar, y sonido activado por omisión mientras el usuario no
  guarde otra preferencia. Sigue siendo informativa (no cuenta como urgente en la campana ni en Web Push).
  `TeamChatMention` ya se anunciaba (urgente).
- **Remitente y vista previa segura.** `NotificationPresenter::teamChat()` arma el texto al leer y solo para un
  **participante vigente** con `team-chat.use`: «Mensaje nuevo de Ana», «Ana en Ventas» (grupo), «3 mensajes nuevos en
  Ventas» con «Ana: …» del último, «Ana te mencionó en Ventas». El cuerpo es el texto del mensaje en texto plano,
  compactado y cortado a 90 caracteres (`TEAM_PREVIEW_LENGTH`), o qué se envió si solo lleva archivos («Envió una
  imagen», «Envió 3 archivos»); un mensaje eliminado dice «Se eliminó este mensaje.». Es lo mismo que la lista de hilos
  ya le muestra. Quien salió, fue retirado o perdió `team-chat.use` ve el texto genérico «Ya no tienes acceso a esta
  conversación interna.» sin autor, vista previa ni enlace. Los mensajes se cargan una sola vez por página de la
  campana (`team_messages`, con su hilo y el tipo de sus adjuntos). Lo guardado en `notifications.data` sigue siendo
  solo ids. El aviso del sistema operativo (pestaña oculta) lleva el título, **nunca** la vista previa, porque puede
  verse fuera de la aplicación (pantalla de bloqueo); Web Push sigue genérico.
- **Sin aviso para lo que ya se está leyendo.** `notificationAlertPlan()` recibe `team_thread_id`: si ese hilo está
  abierto en esta pestaña **visible y con foco**, la notificación se marca leída y no suena ni muestra _toast_. Visible
  pero sin foco (ventana junto a otra aplicación): suena y queda sin leer, sin _toast_ (el chat ya está en pantalla).
  Los mensajes propios nunca notifican.
- **Coordinación entre pestañas** (`resources/js/lib/notifications/tabs.ts`, `localStorage` + Web Locks): cada
  pestaña anuncia el hilo que el usuario mira en ella (visible y con foco; latido cada 30 s, caduca a los 90 s; se
  borra en `pagehide`). Un hilo mirado en **otra** pestaña silencia sus avisos en todas. El sonido de un lote suena **una
  sola vez** entre todas las pestañas (`claimNotificationSound`: la primera que puede reproducir audio lo reclama; una
  con el audio bloqueado no reclama, y una pestaña en segundo plano espera 300 ms para que gane la que está en uso) y
  ninguna repite un sonido no urgente en 2 s. Sin almacenamiento (modo privado) cada pestaña decide sola.
- **Un sonido por lote** (varias notificaciones nuevas en la misma recarga de la campana) y **tono propio**: el chat
  interno usa un «pop» de dos notas más suave y grave (Web Audio, `NotificationTone` `team-chat` en
  `lib/notifications/alerts.ts`), distinto del aviso de clientes; sin archivos de audio.
- **Avisos viejos sin _toast_.** `notifications.index` devuelve `server_time`; una notificación cuya última ocurrencia
  tiene más de 5 minutos al recibirla (`STALE_ALERT_MS`, tras una desconexión larga o un equipo suspendido) solo se
  lista en la campana, sin _toast_ ni sonido. Se compara con la hora del servidor, no con el reloj del equipo.
- **Reconexión.** El badge del menú (`useTeamChatUnread`) se recarga una vez al volver la conexión y espera la visita
  en curso del usuario; la campana recarga como siempre y el lote acumulado suena una vez.
- **Leer el hilo lee sus avisos.** `TeamThreadRead` (en cualquier pestaña o dispositivo) dispara
  `ReadTeamChatNotifications` (cola `notifications`), que llama a `NotificationCenter::markTeamThreadRead($user,
$thread, $upTo)`: marca leídas las `team-chat.message`/`team-chat.mention` del hilo cuyo `message_id` ≤ el leído (una
  agrupada que ya cuenta un mensaje más nuevo sigue sin leer) y publica la pista `.notification` en `users.{id}` (no un
  `NotificationSignal`, para no despertar Web Push) para que el contador baje y el _toast_ de otra pestaña se cierre.
- **Carrera lectura/aviso.** `NotifyTeamChatMessage` no notifica un mensaje que el participante ya leyó
  (`last_read_message_id ≥ message_id`) y, tras guardar la notificación, vuelve a leer `last_read_message_id`: si la
  lectura llegó mientras se guardaba (otro worker ejecutó `ReadTeamChatNotifications` en medio), la marca leída en el
  acto (hallazgo BAJO-5 de la revisión).
- **Audio bloqueado.** Si el navegador aún no permite sonido (sin clic ni tecla desde que se abrió o recargó la
  página), la pestaña visible muestra una vez «Sonido de avisos en pausa · El navegador lo activa cuando haces clic o
  pulsas una tecla en esta página.».

**Preferencias de sonido** (_Mi cuenta › Notificaciones_, `pages/settings/Notifications.vue`): «Mensajes del chat
interno» y «Menciones en el chat interno» tienen en la app, sonido y navegador como los demás tipos; desactivar el
sonido deja el _toast_. Junto a «Probar sonido» está **«Probar sonido del chat interno»** (reproduce el tono propio). La
página explica que con varias pestañas suena una vez, que el chat abierto y a la vista no suena, que el sonido depende
del volumen y del dispositivo, y que el navegador bloquea el audio hasta la primera interacción (autoplay; ver
[notificaciones §1.5](notificaciones-y-horarios.md#15-interfaz)). La vista previa solo aparece dentro de la plataforma.

Código: `app/Notifications/{NotificationKind,NotificationPresenter,NotificationCenter}.php`,
`app/Listeners/Notifications/{NotifyTeamChatMessage,ReadTeamChatNotifications}.php`,
`resources/js/composables/useNotificationCenter.ts`, `resources/js/lib/notifications/{tabs,alerts}.ts`. Pruebas:
`tests/Feature/Notifications/TeamChatNotificationTest.php` y `tests/e2e/chat-interno-avisos.mjs`
([pruebas.md §6.6](pruebas.md#66-escenarios-de-la-fase-521)).

## Personalización de colores (fase 5.2.1)

Cada participante puede elegir colores propios para un hilo o usar su predeterminado, compartido con las
conversaciones de clientes (`chat_appearances`, columna aditiva `team_thread_id`). Solo cambian su propia vista; los
demás participantes no los ven. Detalle (alcance, migración, rutas, supervisión y contraste) en
[seguridad-y-auditoria.md §5.1](seguridad-y-auditoria.md#51-elementos-personales-alias-apariencia-del-chat-respuestas-personales).

## Limitaciones y pendientes

- **Avisos (fase 5.2.1):** no hay horarios de silencio («no molestar») en la aplicación: se silencia por tipo en las
  preferencias o por hilo con «Silenciar» (las menciones avisan igual). La coordinación entre pestañas y el tono se
  probaron solo en Chromium (E2E, lanzado sin la restricción de autoplay, así que el aviso «Sonido de avisos en pausa»
  no se ejercita ahí); Safari, Firefox y los móviles no se verificaron. Tras una
  reconexión breve (< 5 min) aparece un _toast_ por notificación acumulada (con un solo sonido); un _toast_ resumen
  queda pendiente (B4 de la revisión). Un aviso urgente de cliente no espera el enfriamiento de 2 s, pero una
  mención del chat interno sí.
- El fallo intermitente de la fase 5.1 en `rt-team-chat-message` (`realtime.mjs`) sigue **sin causa determinada**
  (ver [Correcciones de la fase 5.2](#correcciones-de-la-fase-52)).

- **Presencia parcial para quien llega a todos**: una persona con alcance global o `team-chat.cross-department` ve en
  línea a quienes también llegan a todos y a los miembros de sus propios departamentos, pero no a personas de otros
  departamentos que no llegan a todos (unirse a esos canales la expondría ante quien no puede contactarla). Para
  ellas no se muestra el indicador, lo que no significa que estén desconectadas. Tampoco se ve en línea a un
  participante de un grupo que no comparte canal de presencia con quien mira.
- La presencia se conoce por pestaña conectada: con varias pestañas abiertas, la persona sigue en línea hasta cerrar
  la última; Reverb tarda unos segundos en notar una desconexión abrupta.
- La búsqueda de mensajes usa `LIKE` acotado a los hilos propios (sin índice de texto completo) y muestra como máximo
  20 resultados; si hay más, lo avisa (`has_more`) y pide acotar la búsqueda.
- Un Reverb lento puede retrasar la petición de «escribiendo…» hasta el _timeout_ del cliente HTTP del broadcaster
  (un Reverb caído no la hace fallar).
- No hay pruebas de navegador del autocompletado de menciones ni del indicador en línea (el proyecto no instala
  `pest-plugin-browser`); los cubren pruebas Pest del servidor y la prueba manual.
- La lista carga 50 hilos y amplía de 50 en 50 hasta un máximo de 500 (`limits.maxThreads`); al llegar al máximo se
  oculta «Ver más chats» y se pide usar la búsqueda o los filtros.
- Un PDF se abre en el visor dentro de la app con el lector del navegador; en teléfonos cuyo navegador no muestra PDF
  incrustados el visor ofrece «Abrir en una pestaña nueva» y la descarga. Los documentos de Office no tienen vista
  previa (tarjeta con tipo, nombre y tamaño, y descarga).
- Los adjuntos no guardan sus dimensiones: las imágenes se muestran en cuadros de tamaño fijo (recortadas en la burbuja,
  completas en el visor) para que el historial no salte al cargarlas.
- No se ofrece exportación de chats internos (decisión de privacidad).
- No hay retención automática por antigüedad: los mensajes se conservan hasta que su autor los elimina.
