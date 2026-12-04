# Mesa de Control: tablero individual, panel de Gerencia y API

Fuente: `docs/requerimiento/Requerimiento_Sistema_Mesa_de_Control_MR_LANA (2).docx`
(dashboards) y `Requerimiento_Analisis_de_Pareto_MR_LANA_Corregido.docx` (método
de Pareto). El Pareto financiero (EBITDA, recuperación, colocación, clientes,
OPEX) vive en el **sistema de reportería** (otro sistema): Chat Manager solo
expone por API los datos de Mesa de Control y el cálculo de Pareto de las
analistas, con el mismo método, para que ese sistema los transmita.

Este documento es el contrato entre backend, frontend, exportaciones y API.

## 1. Unidad de medida: la solicitud

Una solicitud es una conversación (`conversations`, folio = `id`) en vivo:
`origin = live`, `history_only_at IS NULL`, `merged_at IS NULL`,
`not_request_at IS NULL`, dentro de los departamentos de Mesa de Control
(ajuste `control_desk.department_ids`; vacío = todos).

| Marca | Origen |
|---|---|
| Recepción | `created_at` |
| Lista | primer evento `readiness_confirmed`; si nunca necesitó información, `created_at` |
| Toma | primer evento `accepted`, `assigned` o `auto_assigned` |
| Pausas | intervalos «Esperando información» (`readiness_changed` a needs_info → reanudación) entre toma y resolución |
| Resolución (comunicada) | `completed_at` |
| Resultado | `outcome`: `approved` (Crédito aprobado), `rejected` (Rechazada), `cancelled` (Cancelada, **nuevo**) |
| Monto autorizado | `outcome_amount` (solo `approved`) |
| Analista responsable | `closed_by_user_id` (responsable del cierre); si es nulo, `assigned_user_id` |

### Conteos

- **Procesada**: `completed_at` dentro del periodo y `outcome` ∈ {approved,
  rejected, cancelled}. Se cuenta una sola vez, en el periodo de su último
  cierre válido (reabrir y volver a completar mueve `completed_at`, no duplica).
- **Sin resultado (por clasificar)**: completada en el periodo con `outcome`
  nulo. No es producción ni cero: se informa aparte.
- **Administrativa sin trabajo**: cerrada en el periodo sin completar, o
  marcada «No es solicitud». Se informa aparte, nunca como procesada.
- **Recibida (demanda)**: `created_at` dentro del periodo.
- **Iniciales**: abiertas al inicio (creadas antes y sin cerrar antes del inicio).
- **Pendientes finales**: abiertas al final del periodo (o ahora, si el periodo
  sigue abierto). Conciliación: iniciales + recibidas − procesadas − sin
  resultado − administrativas = pendientes finales; cualquier diferencia se
  muestra como «Diferencia por conciliar», no se oculta.

## 2. Configuración (registrada en auditoría)

- **Jornadas y metas por analista** (`control_desk_schedules`): por día de la
  semana (1 = lunes … 7 = domingo): `goal` (solicitudes), `net_minutes`
  (minutos netos de trabajo), `available_minutes` (minutos-persona disponibles).
- **Incidencias por día** (`control_desk_day_overrides`): `user_id`, `date`,
  `goal`, `net_minutes`, `available_minutes` (nulos = se toma la jornada),
  `reason` (vacaciones, permiso, falta, media jornada…).
- **Ajustes** (`PlatformSettings`):
  - `control_desk.department_ids` (lista; vacío = todos),
  - `control_desk.sla_minutes` (default 60: SLA de cierre sobre el Lead Time),
  - `control_desk.opening_minutes_per_day` (default 480) y
    `control_desk.opening_days` (default [1,2,3,4,5]) para el Takt Time.
- Un día cuenta para metas y horas solo si ya ocurrió o es hoy (periodo abierto:
  avance al momento). Las metas del periodo son la suma de las metas diarias.

## 3. Fórmulas (precisión completa; redondeo solo al presentar)

Denominador cero → `null` con `reason: "not_applicable"` («No aplica»). Datos
faltantes → `null` con `reason: "not_available"` («No disponible»). Nunca 0.

| Indicador | Fórmula |
|---|---|
| procesadas | autorizadas + rechazadas + canceladas |
| % por resultado | resultado ÷ procesadas × 100 (sobre totales, nunca promedio de tasas) |
| monto autorizado | Σ `outcome_amount` de autorizadas |
| ticket promedio | monto ÷ autorizadas |
| horas netas | Σ minutos netos ÷ 60 |
| productividad | procesadas ÷ horas netas |
| min por solicitud | minutos netos ÷ procesadas |
| cumplimiento | procesadas ÷ meta × 100; brecha = procesadas − meta |
| Lead Time | resolución − recepción (media y desviación estándar poblacional) |
| P90 Lead Time | percentil 90 de los Lead Times de las procesadas con marcas válidas, por **rango más cercano**: se ordenan y se toma el valor en la posición ⌈0.9 × n⌉ (siempre un Lead Time real, sin interpolar) |
| Tiempo en cola | toma − lista (≥ 0) |
| Atención activa | resolución − toma − pausas dentro de ese intervalo |
| SLA de cierres | procesadas con Lead Time ≤ `sla_minutes` ÷ procesadas con marcas válidas × 100 |
| FPY (calidad a la primera) | procesadas sin retro ÷ procesadas × 100 |
| Con retro | procesadas con ≥ 1 retro ÷ procesadas × 100, clasificadas en 1, 2, 3 o más retros |
| analistas en meta | analistas con cumplimiento ≥ 100 ÷ analistas con meta > 0 |
| horas disponibles | Σ minutos disponibles ÷ 60 |
| Takt Time | (días de apertura × minutos de apertura) ÷ recibidas |

Equipo: todo se suma (numeradores y denominadores) y luego se divide. Nunca se
promedian porcentajes ni productividades individuales.

**Retroalimentación (retro)** (`App\Services\ControlDesk\RequestFeedback`):
cada vez que la solicitud regresó al gestor porque le faltaba un dato. Se cuenta
sola: cada evento `readiness_reverted` («Necesita información») más cada retro
registrada a mano («Registrar retroalimentación», `request_reprocesses`:
`conversation_id`, `cause`, `note`, `user_id`, `created_at`). Toda procesada cae
en una clase: calidad a la primera (0), 1, 2, 3 o más retros. Filtro `quality`:
`first_pass`, `feedback` (cualquier retro), `feedback_1`, `feedback_2`,
`feedback_3_plus`; los mismos valores sirven de `metric` en el detalle. En la API
`reprocess_pct` y `reprocesses` se conservan como nombres anteriores de
`feedback_pct` y `feedback`.

**«¿Tuvo retro?» al completar**: la ventana de «Solicitud completada» trae
el conteo automático y la analista lo confirma o corrige (No / 1–5 / número).
Se guarda en `conversations.feedback_confirmed` y manda sobre el conteo
automático; nulo = se cuenta de la línea de tiempo.

**«Necesita información» se queda con la analista**: una solicitud en atención
ya no regresa a Pendientes; sigue en «Mías» (sello `awaiting_info_at`) y, cuando
el gestor escribe, vuelve sola a «Lista» con la misma analista. La retro se cuenta
igual (evento `readiness_reverted`).

**Sin datos básicos no es solicitud** (`RequestCompleteness`): en los
departamentos de Mesa de Control no se puede marcar «Solicitud completada» si
«Datos de la solicitud» no tiene Cliente (o Grupo) y Producto; el diálogo avisa
a la analista y ofrece «No es solicitud» (p. ej. «¿me checan si tiene adeudo?»).

## 4. Pareto (método único, `App\Support\Pareto\ParetoCalculator`)

Entrada: lista de `{key, label, value}`. Salida:

- Positivos ordenados de mayor a menor; empates por `key` ascendente (estable).
- `share` = valor ÷ Σ positivos × 100; `cumulative` = suma de participaciones.
- Corte: primera categoría con acumulado ≥ 80 con **precisión completa**.
- `group`: cuántas categorías, % de categorías, valor y % del total; `rest` igual.
- Negativos: Pareto de pérdidas por separado (mayor pérdida absoluta primero,
  sobre el total de pérdidas). Conciliación: Σ positivos, Σ negativos, neto y
  número de categorías en cero.
- Total positivo = 0 → `no_base: true` («Sin base para calcular la concentración»).
- Lectura automática: «2 de 10 analistas (20%) concentran el 80% de las
  solicitudes procesadas; las 8 restantes concentran el 20%».

## 5. Periodos y filtros (iguales en web, API y exportaciones)

- `period`: `day` | `week` (lunes–domingo) | `month` (mes calendario, periodo
  operativo) | `range`; `date` (YYYY-MM-DD, ancla de day/week/month; default hoy);
  `from`/`to` para `range` (máximo 366 días). Zona horaria de la plataforma.
- `analyst` (user id), `department`, `branch` (campo `sucursal` de la
  solicitud), `product` (`producto`), `type` (`tipo`), `outcome`, `quality`
  (retroalimentación).
- Opciones de sucursal, producto y tipo: se leen de las solicitudes del último
  año y se agrupan por una clave normalizada (espacios colapsados, sin acentos,
  mayúsculas, sin puntuación al inicio o al final); se descarta el ruido (menos
  de tres letras: «0», «30!», «sl2»). La etiqueta es la escritura más frecuente,
  en mayúsculas, y filtrar por ella abarca todas las escrituras de la misma
  clave (`ControlDeskFieldValues`).

## 6. Permisos

- `control-desk.view-own`: tablero individual propio (analistas).
- `control-desk.view-team`: panel de Gerencia y el tablero de cualquier analista
  de su alcance.
- `control-desk.configure`: metas, jornadas, incidencias y ajustes.
- Hallazgos: la Gerencia (view-team) en cualquier tablero; la analista en el suyo.

Migración de datos: asignar `view-own` a los roles que atienden conversaciones,
`view-team` a los que supervisan o ven reportes y `configure` a administración.

## 7. Contrato JSON (web: props de Inertia; API: cuerpo `data`)

```ts
type Value = number | null;               // null ⇒ ver `reason`
type Reason = 'not_applicable' | 'not_available' | null;
type Metric = { value: Value; reason: Reason };

type Period = { type: 'day'|'week'|'month'|'range'; from: string; to: string;
  label: string; open: boolean; generated_at: string; timezone: string };

type Results = {
  processed: number; approved: number; rejected: number; cancelled: number;
  approved_pct: Metric; rejected_pct: Metric; cancelled_pct: Metric;
  without_outcome: number; administrative: number;
  authorized_amount: number; average_ticket: Metric;
  net_hours: Metric; productivity: Metric; minutes_per_request: Metric;
};
type Goal = { processed: number; goal: number; compliance: Metric; gap: number | null };
type DayRow = { date: string; label: string; worked: boolean; processed: number;
  goal: number; compliance: Metric; approved: number; rejected: number; cancelled: number };
type Times = { lead_time: Metric; lead_time_stddev: Metric; lead_time_p90: Metric; active_attention: Metric;
  queue_time: Metric; sla_closures: Metric; sla_minutes: number; evaluable: number };
type Quality = { fpy: Metric; reprocess_pct: Metric;
  reprocess_by_cause: { cause: string; label: string; count: number }[] };
type Flow = { initial: number; received: number; processed: number;
  without_outcome: number; administrative: number; final_pending: number;
  unreconciled: number; out_of_sla_pending: number };
type Finding = { id: number; finding: string; action: string | null;
  responsible: string | null; due_date: string | null; author: string; updated_at: string };

type AnalystBoard = { analyst: { id: number; name: string }; period: Period;
  results: Results; goal: Goal; days: DayRow[]; times: Times; quality: Quality;
  flow: Flow; findings: Finding[]; can: { edit_findings: boolean; export: boolean } };

type AnalystRow = { id: number; name: string; processed: number; goal: number;
  compliance: Metric; gap: number | null; productivity: Metric; sla_closures: Metric;
  fpy: Metric; net_hours: Metric; meets_goal: boolean | null };

type ParetoItem = { key: string; label: string; value: number; share: number;
  cumulative: number; in_group: boolean; position: number };
type Pareto = { no_base: boolean; total: number; items: ParetoItem[];
  cut_position: number | null; group: { count: number; categories_pct: number;
  value: number; value_pct: number }; rest: { count: number; categories_pct: number;
  value: number; value_pct: number }; reading: string;
  losses: ParetoItem[]; reconciliation: { positive: number; negative: number;
  net: number; zero_count: number } };

type TeamBoard = { period: Period; results: Results; goal: Goal;
  capacity: { analysts_in_goal: number; analysts_evaluable: number; demand: number;
    available_hours: Metric; takt_minutes: Metric };
  analysts: AnalystRow[]; team_row: AnalystRow; pareto: Pareto; days: DayRow[];
  times: Times; quality: Quality; flow: Flow; findings: Finding[];
  can: { edit_findings: boolean; export: boolean; configure: boolean } };

type DetailRow = { id: number; folio: string; client: string | null; branch: string | null;
  product: string | null; type: string | null; analyst: string | null; status: string;
  outcome: string | null; outcome_label: string | null; amount: number | null;
  received_at: string; taken_at: string | null; resolved_at: string | null;
  lead_minutes: number | null; queue_minutes: number | null; active_minutes: number | null;
  reprocesses: number; url: string };
```

Detalle (drill-down): mismo filtro + `metric` (`processed`, `approved`,
`rejected`, `cancelled`, `without_outcome`, `administrative`, `received`,
`final_pending`, `day:YYYY-MM-DD`), paginado.

## 8. Rutas

Web (Inertia, nombres `control-desk.*`):

- `GET /mesa-de-control` → Gerencia si puede, si no su tablero.
- `GET /mesa-de-control/equipo` (`control-desk.team`)
- `GET /mesa-de-control/analistas/{user}` (`control-desk.analyst`); `/mesa-de-control/mi-tablero` (`control-desk.mine`)
- `GET /mesa-de-control/detalle` (JSON, `control-desk.detail`)
- `POST|PUT|DELETE /mesa-de-control/hallazgos` (`control-desk.findings.*`)
- `GET|PUT /mesa-de-control/configuracion` (`control-desk.settings.*`): jornadas, metas, incidencias, ajustes
- Exportaciones: PDF carta horizontal (individual y Gerencia, con folio, fecha de
  emisión, hallazgos, plan de acción y firmas) y Excel del detalle, por el
  registro de reportes existente (`app/Reports`).

API v1 (token con habilidad `control-desk:read`, throttle `api-v1-read`):

- `GET /api/v1/control-desk/team` → `TeamBoard` (sin `can`)
- `GET /api/v1/control-desk/analysts/{id}` → `AnalystBoard`
- `GET /api/v1/control-desk/pareto` → `Pareto` de solicitudes procesadas por analista
- `GET /api/v1/control-desk/requests` → `DetailRow[]` paginado (cursor)

## 9. Pruebas de aceptación

- Individual: 98 procesadas (61/27/10), 40 h → 2.45 sol/h, 24.49 min/sol, meta 99 → 98.99 %, brecha −1.
- Equipo: 666 procesadas, 272 h → 2.45 sol/h, 24.50 min/sol, meta 673 → 98.96 %.
- Pareto didáctico: 450, 350, 50, 40, 30, 25, 20, 15, 12, 8 → 2 de 10 (20 %) con 80 %.
- Siete analistas: seis acumulan 592 de 666 (88.89 %), 85.71 % del equipo.
- Empates, un solo elemento, todos iguales, total cero, negativos.
