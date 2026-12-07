import type { ModuleHelp } from './types';

const help: ModuleHelp = {
    title: 'Mesa de control',
    objective:
        'Mide el trabajo de Mesa de Control: cuántas solicitudes procesó cada analista y el equipo, el cumplimiento de sus metas, los tiempos de atención, la calidad y los resultados (autorizadas, rechazadas, canceladas y monto autorizado). Tiene un tablero individual para cada analista y un panel de Gerencia con el consolidado.',
    mainActions: [
        'Consultar por día, semana, mes (periodo operativo) o rango de fechas, y moverte al periodo anterior o siguiente.',
        'Filtrar por analista (en Gerencia), departamento, sucursal, producto, tipo y resultado.',
        'Tocar cualquier cifra (tarjetas, días, flujo) para ver las solicitudes que la integran y abrir su conversación.',
        'En Gerencia, abrir el tablero de una analista con el mismo periodo y filtros desde la comparativa o las barras de avance.',
        'Registrar hallazgos y el plan de acción del periodo, con responsable y fecha compromiso.',
        'Con permiso de configuración, definir metas y jornadas por día de la semana, incidencias por día y los ajustes de SLA y apertura.',
    ],
    workflow: [
        'Elige el periodo; durante un periodo abierto ves el avance al momento con la fecha y hora de actualización.',
        'Revisa los resultados generales y el cumplimiento de la meta.',
        'Busca dónde están las demoras en «Tiempos y estadística» y la calidad en «Calidad y flujo».',
        'En Gerencia, compara a las analistas y revisa la concentración del trabajo en el Pareto.',
        'Registra los hallazgos y las acciones al cierre del periodo.',
    ],
    fields: [
        {
            name: 'Procesadas',
            description:
                'Autorizadas + rechazadas + canceladas con trabajo de la analista. Cada solicitud cuenta una sola vez, en el periodo de su último cierre válido.',
        },
        {
            name: 'Sin resultado / Administrativas',
            description:
                'Completadas sin resultado registrado (por clasificar) y cerradas sin completar o marcadas «No es solicitud». Se informan aparte y nunca cuentan como producción.',
        },
        {
            name: 'Monto autorizado y ticket promedio',
            description:
                'Suma del capital aprobado en las autorizadas, y ese monto ÷ número de autorizadas.',
        },
        {
            name: 'Productividad',
            description:
                'Procesadas ÷ horas netas trabajadas (según jornada e incidencias). El tiempo promedio por solicitud es minutos netos ÷ procesadas.',
        },
        {
            name: 'Cumplimiento y brecha',
            description:
                'Procesadas ÷ meta × 100. La meta del periodo es la suma de las metas diarias de los días ya transcurridos. Brecha positiva = excedente; negativa = faltante. Verde ≥ 100 %, ámbar de 90 a 99.9 %, rojo menos de 90 %.',
        },
        {
            name: 'Lead Time, atención activa y tiempo en cola',
            description:
                'Lead Time: de la recepción a la resolución (incluye esperas). Atención activa: de la toma a la resolución sin pausas «Esperando información». Cola: de que la solicitud está lista a que se toma.',
        },
        {
            name: 'SLA de cierres',
            description:
                'Procesadas con Lead Time dentro del SLA configurado ÷ procesadas con marcas válidas.',
        },
        {
            name: 'FPY y retroalimentación',
            description:
                'FPY (calidad a la primera): procesadas sin retro ÷ procesadas. La retro la confirma la analista al completar la solicitud («¿Fue reproceso?»: «No» es calidad a la primera; «Sí» pide cuántas veces): cuando se tuvo que volver a trabajar (no pasó el crédito y la volvieron a mandar, análisis…). Marcar «Necesita información» no cuenta como retro. Se clasifican en 1, 2, 3 o más retros; el filtro «Calidad» muestra solo unas u otras.',
        },
        {
            name: 'Takt Time',
            description:
                'Minutos de apertura del periodo ÷ solicitudes recibidas: cada cuánto debe resolver una solicitud el equipo en conjunto para absorber la demanda.',
        },
        {
            name: 'Pareto',
            description:
                'Qué proporción de las analistas concentra el 80 % de las procesadas. El corte es la primera analista cuyo acumulado alcanza o supera el 80 %. No es un ranking de productividad.',
        },
    ],
    states: [
        {
            name: 'No aplica',
            description:
                'No hay base para calcular la cifra (por ejemplo, sin procesadas o sin meta).',
        },
        {
            name: 'No disponible',
            description:
                'Faltan datos o marcas de tiempo para calcularla. Nunca se muestra como cero.',
        },
        {
            name: 'En curso',
            description:
                'El periodo sigue abierto: las cifras son el avance al momento.',
        },
    ],
    permissions: [
        'Ver mi tablero: cada analista consulta solo su información.',
        'Ver el equipo: panel de Gerencia y el tablero de cualquier analista de su alcance.',
        'Configurar: metas, jornadas, incidencias y ajustes (los cambios quedan en la auditoría).',
        'Los hallazgos los registra la Gerencia en cualquier tablero y cada analista en el suyo.',
    ],
    commonErrors: [
        {
            problem: 'El cumplimiento dice «No aplica».',
            solution:
                'La analista no tiene meta en los días del periodo. Revisa sus jornadas e incidencias en «Metas y jornadas».',
        },
        {
            problem: 'Hay solicitudes «sin resultado».',
            solution:
                'Se completaron sin registrar el resultado. Clasifícalas desde la conversación para que cuenten como producción.',
        },
        {
            problem: 'Aparece una «Diferencia por conciliar».',
            solution:
                'Las entradas y salidas del periodo no cuadran con las pendientes. Revisa transferencias o cierres administrativos con el detalle de cada cifra.',
        },
    ],
    tips: [
        'Compara producción, cumplimiento, SLA y FPY juntos antes de decidir un seguimiento.',
        'El Pareto muestra la concentración real; no se fuerza al 80/20.',
    ],
    examples: [
        'Una analista procesó 98 (61 autorizadas, 27 rechazadas, 10 canceladas) en 40 horas netas: 2.45 solicitudes por hora y 24.49 minutos por solicitud; con meta de 99, su cumplimiento es 98.99 % y su brecha −1.',
    ],
};

export default help;
