# Chat interno como respaldo de Conversaciones: paridad y arquitectura

**Objetivo.** Si WhatsApp deja de funcionar, los gestores y asesores reciben una cuenta de usuario y escriben a las
analistas desde la plataforma. Las analistas no cambian nada: siguen en **Conversaciones**, con las mismas pantallas y
las mismas reglas de negocio. No se puede perder ninguna regla.

Este documento tiene tres partes:

1. La auditoría de paridad entre Conversaciones y el «Chat interno» que existía (la sección «Mesa de control» de
   `docs/chat-interno.md`).
2. La arquitectura elegida.
3. Lo que ya está implementado y lo que falta.

Abreviaturas de rutas:

| Abreviatura | Ruta                                  |
| ----------- | ------------------------------------- |
| AC          | `app/Actions/Conversations`           |
| SC          | `app/Services/Conversations`          |
| HC          | `app/Http/Controllers/Conversations`  |
| JC          | `resources/js/components/conversations` |
| TC          | `app/Actions/TeamChat`                |
| ST          | `app/Services/TeamChat`               |
| HT          | `app/Http/Controllers/TeamChat`       |
| JT          | `resources/js/components/team-chat`   |

> **Dos cosas con el mismo nombre.** La «Mesa de control» del chat interno (hilos `team_threads.type = desk`,
> `ST/ControlDesk.php`) es una mesa de ayuda entre empleados. Los tableros e informes de **Mesa de Control**
> (`app/Services/ControlDesk/*`) son otra cosa: solo miden conversaciones de clientes. Hoy ninguno de esos tableros lee
> `team_threads`.

## 1. Auditoría de paridad

**Columnas.** «Conversaciones» dice dónde vive la regla hoy. «Chat interno (mesa)» dice lo que tenía la mesa del chat
interno antes de este cambio. «Brecha» dice lo que le faltaba a la mesa para ser un respaldo completo. «Propuesta» dice
cómo se cubre.

**Con el canal interno, todas las filas quedan cubiertas sin reimplementar nada.** Los mensajes de los gestores entran
al mismo pipeline (`ReceiveInboundMessage`) y las analistas los atienden en las mismas pantallas. Por eso casi todas
las propuestas dicen «heredada».

### Colas, ruteo y capacidad

| Funcionalidad | Conversaciones | Chat interno (mesa) | Brecha | Propuesta |
| --- | --- | --- | --- | --- |
| Ruteo a departamento (contacto > conexión > plataforma; departamentos autorizados de la conexión) | `SC/ConversationRouter.php` | No: una cola global por mesa | Total | Heredada. Hay que configurar los departamentos de la conexión interna (los mismos que la de WhatsApp) |
| Bandeja y vistas (general/mías/todas, filtros, búsqueda, no leídos, «esperando respuesta») | `AC/ConversationInboxQuery.php`, `HC/ConversationController.php`, `JC/InboxList*` | Parcial: `TC/DeskInboxQuery.php` (Pendientes/Mías/Completadas, sin filtros) | Filtros, búsqueda, vistas | Heredada. Las conversaciones internas aparecen en la bandeja principal: `SPACE_MAIN` solo excluye el chat web. Además existe el filtro por canal «Chat interno» |
| Asignación automática (menor carga, empate por antigüedad, solo agentes en sesión) | `AC/AssignAutomatically.php`, `SC/AgentPresence.php` | No: solo se acepta a mano | Total | Heredada |
| Límite de capacidad (propio > departamento > plataforma) | `SC/ConversationAccess.php` (`attentionLimit`), `AC/UpdateAgentCapacity.php` | Parcial: `ST/ControlDesk::limit()`, contado aparte y sin el nivel de departamento | Carga compartida con WhatsApp | Heredada. Las conversaciones internas cuentan en la misma carga |
| Reglas de cola (falta información, espera mínima, orden cronológico) y excepción justificada | `SC/QueueRules.php`, `SC/QueueBlock.php`, `JC/QueueOverrideDialog.vue` | No | Total | Heredada |
| Pendientes de atención (no aceptar si tienes clientes esperando) | `SC/PendingAttention.php` | No | Total | Heredada |
| Aceptar con bloqueo y conflicto 409 | `AC/AcceptConversation.php` | Sí: `TC/AcceptDeskRequest.php` | — | Heredada |
| Asignar a otra persona | `AC/AssignConversation.php` | No | Total | Heredada |
| Transferir (agente o departamento) y destinos | `AC/TransferConversation.php`, `AC/TransferDestinations.php` | No | Total | Heredada |
| Liberar (volver a la cola) | `AC/ReleaseConversation.php` | Sí: `TC/ReleaseDeskRequest.php` | — | Heredada |
| Liberación masiva al perder acceso | `AC/ReleaseAssignedConversations.php` | No | Total | Heredada |
| Cierre por inactividad | `AC/CloseInactiveConversations.php` | No | Total | Heredada |
| Reabrir (a mano o por la ventana de reapertura de la conexión) | `AC/ReopenConversation.php` | Parcial: un mensaje nuevo reabre la mesa | Reapertura manual y ventana | Heredada. `reopen_window_minutes` se configura en la conexión interna |
| Iniciar una conversación saliente | `AC/StartConversation.php` | Parcial: `TeamDeskController@open` | Solo WhatsApp | **Pendiente**: permitir que una analista inicie un chat interno con un gestor (ver §3) |

### Resultado y datos de la solicitud

| Funcionalidad | Conversaciones | Chat interno (mesa) | Brecha | Propuesta |
| --- | --- | --- | --- | --- |
| «Solicitud completada» (con o sin despedida) | `AC/CloseConversation.php`, `JC/CompleteRequestDialog.vue`, `CompleteRequestPanel.vue` | Parcial: `TC/CompleteDeskRequest.php` + `ST/DeskFarewell.php`, sin resultado ni campos | Formulario completo | Heredada. Es el mismo diálogo. Los campos que la otra sesión está agregando en `main` (campos de la hoja, «Mensaje al asesor» con las respuestas rápidas marcadas «Usar al completar solicitud») se heredan sin tocar nada aquí |
| Resultado (aprobado + monto autorizado / rechazado / cancelado / sin resultado) y su corrección | `AC/RecordConversationOutcome.php`, `JC/RequestOutcomeCard.vue` | No | Total | Heredada |
| «¿Tuvo retro?» (`feedback_confirmed`) | `AC/CloseConversation.php`, `app/Services/ControlDesk/RequestFeedback.php` | No | Total | Heredada |
| Desembolso / cantidad a pagar / plazo (resolución) | `SC/RequestResolutionCapture.php`, `app/Support/RequestFields/RequestResolution.php`, `JC/RequestResolutionFields.vue` | No | Total | Heredada |
| Video de desembolso, observaciones, V.DESEM, teléfono | En `main`, en cambio (lo hace la otra sesión; `0d26d53` revirtió la integración con Synology). El teléfono vive en `RequestFieldCatalog` | No | Total | Heredada. Lo que se agregue al formulario de completar aplica igual a las conversaciones internas |
| Sugerencia de resultado | `SC/RequestOutcomeSuggestions.php` | No | Total | Heredada |
| Reproceso con causa (registrar y deshacer) | `AC/RecordRequestReprocess.php`, `JC/RequestReprocessCard.vue` | No | Total | Heredada |
| «¿Más de una solicitud?» (sub-solicitudes con sus mensajes y resultado) | `AC/SaveConversationRequestSplit.php`, `pages/conversations/RequestSplit.vue` | No | Total | Heredada |
| «No es solicitud» y deshacer | `AC/MarkNotRequest.php`, `AC/UndoNotRequest.php` | No | Total | Heredada |
| Captura automática de la solicitud del gestor (cliente, sucursal, producto, grupal…) | `SC/RequestSubmissionCapture.php`, llamada desde `ReceiveInboundMessage` | No | Total | Heredada: el mensaje interno pasa por `ReceiveInboundMessage` |
| Captura de la resolución desde la respuesta de la analista | `SC/RequestResolutionCapture.php` | No | Total | Heredada |
| «Datos de la solicitud» manuales («Tomar datos» de un mensaje, merge/replace) | `AC/SaveRequestFields.php`, `JC/RequestFields*.vue` | No | Total | Heredada |
| Completitud (Cliente/Grupo + Producto para completar) | `app/Services/ControlDesk/RequestCompleteness.php` | No | Total | Heredada |
| Corregir el tamaño de la solicitud (frontera) | `AC/AdjustRequestBoundary.php`, `SC/RequestBoundary.php` | No | Total | Heredada |
| Relleno retroactivo (`requests:backfill`) | `SC/RequestBackfill.php` | No | Total | Heredada |
| Resumen de la solicitud | `SC/RequestSummary.php` | No | Total | Heredada |
| Categoría / tipo de solicitud con `ServiceRules` | `AC/SetConversationCategory.php` | No | Total | Heredada |

### Preparación, información faltante y respuestas rápidas

| Funcionalidad | Conversaciones | Chat interno (mesa) | Brecha | Propuesta |
| --- | --- | --- | --- | --- |
| Readiness («Lista para atención» / «Necesita información») | `AC/SetConversationReadiness.php`, `JC/ReadinessDialog.vue` | No | Total | Heredada |
| Enviar la lista de información faltante | `AC/SendMissingInformation.php`, `SC/MissingInformation.php` | No | Total | Heredada. El mensaje llega al gestor en su página |
| Volver de «Esperando información» cuando el gestor escribe | `AC/ResumeAwaitingInformation.php` | No | Total | Heredada |
| Respuestas rápidas con variables y relleno con los datos de la solicitud | `app/Services/QuickReplyRenderer.php`, `app/Actions/QuickReplies/*` | Parcial: `JT/MessageComposer.vue` usa el selector con «/», pero sin variables ni datos | Variables y datos | Heredada: el compositor de Conversaciones es el mismo |
| Plantillas de Meta | `JC/TemplatePickerDialog.vue` | No aplica | — | No aplica: el canal no tiene ventana de 24 h (`usesCustomerServiceWindow() = false`) |

### Seguimiento, métricas y control

| Funcionalidad | Conversaciones | Chat interno (mesa) | Brecha | Propuesta |
| --- | --- | --- | --- | --- |
| Notas internas | `AC/AddConversationNote.php`, `AC/UpdateConversationNote.php` | Sí: `HT/TeamDeskDetailsController.php`, `TeamDeskNote` | — | Heredada. El gestor nunca ve las notas: viven en otra tabla y su página solo lee mensajes |
| Etiquetas (del contacto) | `AC/SyncConversationTags.php` | Sí, pero por hilo (`team_thread_tag`) | Distinto modelo | Heredada |
| Vista previa | `HC/ConversationPreviewController.php` | Sí: `HT/TeamThreadPreviewController.php` | — | Heredada |
| Seguimiento de atención y alertas manuales | `app/Services/Attention/*`, `app/Actions/Attention/SendAttentionAlert.php` | No | Total | Heredada |
| Alertas de tiempo automáticas | `app/Console/Commands/ConversationTimeAlerts.php` | No | Total | Heredada |
| Reloj de respuesta y ciclos (`ResponseCycle`) | `SC/ResponseClock.php` | No | Total | Heredada |
| SLA | `app/Services/Sla/*` | No | Total | Heredada |
| Métricas y analítica (`ConversationMetric`, `ConversationAgentMetric`, `OperationalAnalytics`) | `app/Services/Analytics/*` | No | Total | Heredada. El canal «Chat interno» aparece en los filtros y gráficas por canal |
| Tableros e informes de Mesa de Control (producción, aprobados, monto, tiempos, FPY/retro, reprocesos, metas, hallazgos) | `app/Services/ControlDesk/*`, `app/Reports/ControlDesk/*` | No | Total | Heredada. Cuentan por departamento, no por canal. Requisito: la conexión interna debe rutear a los departamentos configurados en Mesa de Control |
| Línea de tiempo y eventos (`ConversationEvent`, versión) | `SC/ConversationTimeline.php`, `SC/ConversationLifecycle.php` | Parcial: líneas de sistema | Total | Heredada |
| Bitácora de auditoría | `AuditLogger` en resultado, categoría, reproceso, frontera, readiness… | No para la mesa | Total | Heredada. El contacto creado automáticamente también se audita (`ContactCreated`, `source = internal`) |
| Lectura (no leídos) | `AC/MarkConversationRead.php` | Sí: `TC/MarkThreadRead.php` | — | Heredada. Además, el gestor marca como leídas las respuestas (`RecordMessageStatus`) y la analista ve el doble check |
| Tiempo real | `ConversationChanged`, `MessageRecorded`, `MessageStatusChanged` | Sí, con sus propios eventos | — | Heredada para las analistas. El gestor recibe `.internal-chat.changed` en `users.{id}` (`SignalInternalWriters`) y su página consulta cada 15 s |
| Exportes y expediente | `ConversationsReport`, `ConversationDossierReport`, `RequestOutcomesReport`, `SlaComplianceReport` | Sí: `DeskRequestsReport`, `DeskRequestDossierReport` | — | Heredada |
| Historial del contacto y «Conversación completa» | `SC/ContactConversationHistory.php`, `SC/ContactFullHistory.php` | No | Total | Heredada, pero el gestor es un contacto distinto a su contacto de WhatsApp: **pendiente** vincularlos (ver §3) |
| IA y chatbot | `AiAssistant::afterInbound`, chatbot de menú y palabras clave | No | Total | Heredada: se activan por conexión, como en cualquier canal |
| Permisos y alcance (permiso + alcance + departamento + asignación) | `SC/ConversationAccess.php`, `ConversationPolicy` | Parcial: `team-chat.control-desk.attend` | Total | Heredada para las analistas. El gestor necesita el permiso nuevo `team-chat.internal-channel.write` |
| Archivos (fotos, documentos, audio, video) | `ChannelAttachmentPolicy`, `MediaPaths`, `MediaDisk` (NAS) | Sí, en sus propias tablas | Ubicación distinta | Heredada. El gestor sube archivos con las reglas del chat web. Se guardan en la carpeta del contacto («… (Chat interno)») del disco de medios |
| Mensajes salientes: cola, reintentos, conciliación | `AC/QueueOutboundMessage.php`, `app/Jobs/DeliverOutboundMessage.php`, `ReconcileStuckDeliveries` | — | — | Heredada. Usa el transporte `InternalChatTransport`, que solo acepta el mensaje, igual que el chat web |

### Lógica ligada al canal y su tratamiento

| Punto | Tratamiento del canal interno |
| --- | --- |
| `ConnectionChannel` / `ConnectionProvider` | Casos nuevos `internal` / `internal_chat`. Sin ventana de 24 h, sin plantillas, sin Meta y sin teléfono |
| `Connection::isConfigured()` / `sendingBlockReason()` | Siempre configurada: la aloja la plataforma. Solo la bloquean estar inactiva o eliminada |
| `ConnectionHealth` / `ConnectionResource` | Salud por tráfico, como el chat web, con textos propios |
| `ChannelTransports` | `InternalChatTransport` (id `internal.out.{ulid}`) |
| `DeliverOutboundMessage::uploadsMedia` y `ReconcileStuckDeliveries` | Se trata igual que el chat web (`Connection::isHostedByPlatform()`) |
| `ChannelAttachmentPolicy` / `MediaPaths` | Las reglas del chat web; carpeta «Chat interno» |
| `RegisterInboundContact` | Identidad `user:{id}` del canal interno y contacto provisional con el nombre del usuario. Nunca se cruza por teléfono |
| `StartConversation` | Sigue siendo solo para WhatsApp (pendiente) |
| `ConversationInboxQuery` (`SPACE_MAIN` / `SPACE_WEB`) | Las conversaciones internas van a la bandeja principal |

## 2. Arquitectura elegida

### Opciones evaluadas

**A. Reimplementar las reglas en el módulo de chat interno**, extendiendo la «Mesa de control» de `team_threads`.

- Habría que duplicar unas 40 reglas: resultado, reproceso, sub-solicitudes, datos de la solicitud, colas, SLA,
  métricas, Mesa de Control, auditoría…
- Cada cambio futuro en Conversaciones se tendría que replicar a mano. Un ejemplo es el cambio que hoy hace la otra
  sesión en el formulario de completar.
- Las analistas tendrían dos pantallas distintas.
- Los tableros de Mesa de Control no contarían esas solicitudes.
- Riesgo alto y deuda permanente.

**B. «Chat interno» como un canal más del pipeline de conversaciones (elegida).**

- Un `ConnectionChannel::Internal` con su `ConnectionProvider::InternalChat`.
- El gestor es un `User` que actúa como contacto: identidad `user:{id}` del canal interno.
- Sus mensajes entran por `ReceiveInboundMessage`, exactamente como un mensaje de WhatsApp, del chat web o de
  Telegram.
- Las respuestas de la analista salen por `QueueOutboundMessage` → `DeliverOutboundMessage` → `InternalChatTransport`.

Ventajas:

- Cero duplicación de reglas: todas las filas de la auditoría quedan cubiertas por construcción, también las que se
  agreguen después.
- Las analistas usan la misma interfaz.
- Mesa de Control, reportes, SLA y auditoría cuentan igual.
- El patrón ya está probado en el código: el chat web (`ReceiveVisitorMessage` + `WebChatTransport`) es un canal que
  aloja la plataforma.
- Riesgo bajo para WhatsApp. Los cambios en código compartido son aditivos: casos nuevos en `match` exhaustivos y una
  extracción sin cambio de comportamiento (`InboundUploadStore`). Ninguna consulta de WhatsApp cambia.
- No hay migraciones de esquema. Solo una migración de datos que agrega el permiso. `channel` y `provider` ya son
  columnas `string`.

### Piezas

| Pieza | Archivo |
| --- | --- |
| Canal y proveedor | `app/Enums/ConnectionChannel.php` (`Internal`), `app/Enums/ConnectionProvider.php` (`InternalChat`), `app/Enums/ContactSource.php` (`Internal`) |
| Conexión | `app/Models/Connection.php` (`isInternal()`, `isHostedByPlatform()`), `app/Enums/ConnectionHealth.php`, `app/Http/Resources/ConnectionResource.php` |
| Entrada (gestor → analistas) | `app/Actions/InternalChat/ReceiveInternalMessage.php` → `ReceiveInboundMessage` |
| Archivos del gestor | `app/Services/Messaging/InboundUploadStore.php`, extraído de `ReceiveVisitorMessage` y compartido con el chat web |
| Salida (analistas → gestor) | `app/Services/InternalChat/InternalChatTransport.php` (vía `ChannelTransports`) |
| Lo que ve el gestor | `app/Services/InternalChat/InternalChannel.php`, `app/Http/Controllers/InternalChat/InternalChatController.php`, `app/Http/Resources/InternalChat/InternalMessageResource.php` |
| Tiempo real del gestor | `app/Listeners/InternalChat/SignalInternalWriters.php`, `app/Events/InternalChat/InternalChatSignal.php` (`.internal-chat.changed` en `users.{id}`) |
| Permiso | `team-chat.internal-channel.write` («Escribir a analistas por Chat interno»). La migración `2026_12_11_120000_add_internal_channel_permission.php` solo lo otorga a los roles raíz |
| Rutas | `routes/team-chat.php`, grupo `team-chat/internal` (`team-chat.internal.*`) |
| Página del gestor | `resources/js/pages/team-chat/Internal.vue` («Escribir a analistas», en el menú Equipo); `LandingPage` lo lleva ahí si es lo único que puede usar |

### Puesta en marcha (cuando WhatsApp falle o como prueba)

1. **Conexiones → Nueva conexión → «Chat interno».** Asigna los mismos departamentos (y el departamento
   predeterminado) que la conexión de WhatsApp de las solicitudes. Así el ruteo y los tableros de Mesa de Control
   cuentan igual. Configura los mensajes automáticos si se quieren (bienvenida, despedida…) y actívala.
2. **Roles y permisos:** crea o edita el rol de los gestores con «Escribir a analistas por Chat interno». No necesita
   ningún otro permiso: al entrar, el gestor llega directo a su chat.
3. **Usuarios:** da de alta a cada gestor con ese rol.
4. Las analistas no hacen nada: las solicitudes llegan a su bandeja de Conversaciones con el ícono del canal «Chat
   interno».

### Garantías para producción

- **Sin cambio de esquema.** La única migración inserta un permiso (aditiva). Mientras no exista una conexión interna
  activa, nada cambia para nadie.
- **WhatsApp intacto.** El canal interno solo agrega casos nuevos y ramas que se eligen por canal.
- **La «Mesa de control» actual del chat interno sigue igual.** Convive con el canal: se puede retirar después,
  cuando el canal la reemplace.

## 3. Estado

### Implementado

- Canal y proveedor nuevos en el servidor y en la interfaz: ícono, selector de canal, checklist, lista de conexiones,
  contactos y colores de las gráficas.
- La conexión interna se crea desde el formulario de conexiones. No tiene credenciales; sí tiene departamentos y
  mensajes automáticos.
- Entrada de texto y archivos por el pipeline, idempotente por `client_message_id`.
- Salida por `InternalChatTransport`, con los mismos reintentos y conciliación que el chat web.
- Página del gestor:
  - Historial y estado («en espera», «Te atiende Laura», «completada»).
  - Envío con reintento.
  - Adjuntos.
  - Mensajes anteriores.
  - Confirmación de lectura.
  - Tiempo real y consulta periódica.
- Permiso, entrada en el menú y página de inicio.
- Pruebas Pest del canal: `tests/Feature/InternalChat/InternalChannelTest.php`.

### Pendiente (propuesto)

1. **Vincular al gestor con su contacto de WhatsApp.** Hoy el canal interno crea un contacto aparte, «Nombre del
   usuario». La propuesta es una acción de administrador «Vincular con contacto», o un campo `contact_id` opcional en
   el usuario (migración aditiva y nula), para que el historial del contacto y «Conversación completa» muestren ambos
   canales.
2. **Iniciar desde Conversaciones** un chat interno con un gestor (`StartConversation` acepta hoy solo WhatsApp).
3. **Notificaciones del gestor** (campana / Web Push) cuando la analista responde. Hoy se actualiza en tiempo real
   solo si tiene la página abierta.
4. **Retirar o redirigir la «Mesa de control» de `team_threads`** cuando el canal esté probado en producción. Por
   ejemplo, que el rol «Cliente» use el canal interno en lugar de la mesa.
5. **Integración con lo que agrega la otra sesión en `main`** («Mensaje al asesor» automático al completar). Se hereda
   sin cambios. Al hacer rebase solo hay que revisar `ChannelAttachmentPolicy`, `ConnectionChannel` y
   `ReceiveVisitorMessage`, si también los tocan.
6. **Revisión visual** de `Internal.vue` con capturas a 1024/1280/1440 antes de desplegar.
