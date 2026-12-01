<script setup lang="ts">
import { computed } from 'vue';
import type { ControlDeskFlow, ControlDeskQuality } from '@/types';
import { useDrill } from './drill';
import { count, metricText, percentFixed, signed } from './format';
import InfoTip from './InfoTip.vue';
import StatRow from './StatRow.vue';

/**
 * «Calidad y flujo»: first pass yield and reprocesses, then the flow of the
 * period (initial, received, resolved, final pending). Requests closed
 * without outcome, administrative ones and any unexplained difference are
 * listed apart, only when there are any.
 */
const props = defineProps<{
    quality: ControlDeskQuality;
    flow: ControlDeskFlow;
}>();

const drill = useDrill();

const reprocessHint = computed(() => {
    const causes = props.quality.reprocess_by_cause.filter(
        (cause) => cause.count > 0,
    );

    return `Procesadas que repitieron una revisión por una causa registrada.${causes.length > 0 ? ` Por causa: ${causes.map((cause) => `${cause.label} ${count(cause.count)}`).join(', ')}.` : ''}`;
});

const linkClass =
    'rounded-sm underline decoration-border decoration-dotted underline-offset-4 outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring';
</script>

<template>
    <div class="flex flex-1 flex-col" data-quality>
        <div class="grid grid-cols-2 gap-3" data-quality-fpy>
            <div class="min-w-0">
                <p
                    class="font-display text-[2rem] leading-none font-bold tracking-tight tabular-nums"
                    :class="
                        quality.fpy.value === null &&
                        'text-lg text-muted-foreground'
                    "
                >
                    {{
                        quality.fpy.value === null
                            ? metricText(quality.fpy, 'percent')
                            : percentFixed(quality.fpy.value, 1)
                    }}
                </p>
                <p
                    class="mt-1 flex items-center gap-1 text-xs text-muted-foreground"
                >
                    FPY
                    <InfoTip
                        text="Correctas a la primera: procesadas sin reproceso ÷ procesadas evaluables."
                        label="Acerca de FPY"
                    />
                </p>
            </div>
            <div class="min-w-0 text-right">
                <p
                    class="font-display text-2xl leading-none font-bold tracking-tight tabular-nums"
                    :class="
                        quality.reprocess_pct.value === null
                            ? 'text-lg text-muted-foreground'
                            : 'text-desk-amber-ink'
                    "
                >
                    {{
                        quality.reprocess_pct.value === null
                            ? metricText(quality.reprocess_pct, 'percent')
                            : percentFixed(quality.reprocess_pct.value, 1)
                    }}
                </p>
                <p
                    class="mt-1.5 flex items-center justify-end gap-1 text-xs text-muted-foreground"
                >
                    Reprocesos
                    <InfoTip
                        :text="reprocessHint"
                        label="Acerca de reprocesos"
                    />
                </p>
            </div>
        </div>

        <dl
            class="mt-3 flex flex-1 flex-col justify-between border-t pt-1"
            data-flow
        >
            <StatRow
                label="Iniciales"
                :value="count(flow.initial)"
                hint="Abiertas al inicio del periodo."
            />
            <StatRow
                label="Recibidas"
                :value="count(flow.received)"
                :drill="drill !== null"
                @drill="drill?.('received', 'Solicitudes recibidas')"
            />
            <StatRow
                label="Resueltas"
                :value="count(flow.processed)"
                :drill="drill !== null"
                @drill="drill?.('processed', 'Solicitudes procesadas')"
            />
            <StatRow
                label="Pend. finales"
                :value="count(flow.final_pending)"
                hint="Iniciales + recibidas − resueltas − sin resultado − administrativas."
                :drill="drill !== null"
                @drill="drill?.('final_pending', 'Pendientes finales')"
            />
        </dl>

        <p
            v-if="
                flow.without_outcome > 0 ||
                flow.administrative > 0 ||
                flow.unreconciled !== 0
            "
            class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-muted-foreground"
        >
            <button
                v-if="flow.without_outcome > 0"
                type="button"
                :class="linkClass"
                @click="
                    drill?.('without_outcome', 'Sin resultado (por clasificar)')
                "
            >
                {{ count(flow.without_outcome) }} sin resultado
            </button>
            <button
                v-if="flow.administrative > 0"
                type="button"
                :class="linkClass"
                @click="
                    drill?.('administrative', 'Administrativas sin trabajo')
                "
            >
                {{ count(flow.administrative) }} administrativas
            </button>
            <span
                v-if="flow.unreconciled !== 0"
                class="font-medium text-warning"
            >
                Diferencia: {{ signed(flow.unreconciled) }}
            </span>
        </p>
    </div>
</template>
