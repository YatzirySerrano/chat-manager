<script setup lang="ts">
import { Head, Link, router } from "@inertiajs/vue3";
import { Plus, Save, Trash2, Users } from "@lucide/vue";
import { computed, ref } from "vue";
import PageHeader from "@/components/PageHeader.vue";
import { Button } from "@/components/ui/button";
import { index as conversationsIndex } from "@/routes/conversations";

type Message = { id: number; at: string | null; body: string };

type Group = {
    client: string;
    branch: string;
    type: string;
    product: string;
    outcome: string | null;
    amount: string;
    date: string | null;
    message_ids: number[];
};

const props = defineProps<{
    conversation: {
        id: number;
        folio: string;
        volante: string;
        completed_at: string | null;
    };
    messages: Message[];
    requests: Group[];
    typeOptions: string[];
    outcomeOptions: { value: string; label: string }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: "Conversaciones", href: conversationsIndex() },
            { title: "Dividir solicitudes" },
        ],
    },
});

const backUrl = `/conversations/${props.conversation.id}`;
const saveUrl = `/conversations/${props.conversation.id}/solicitudes-multiples`;

/** One blank sub-request. */
function blankGroup(): Group {
    return {
        client: "",
        branch: "",
        type: "",
        product: "",
        outcome: "approved",
        amount: "",
        date: null,
        message_ids: [],
    };
}

const groups = ref<Group[]>(
    props.requests.length > 0
        ? props.requests.map((g) => ({ ...g, amount: g.amount ?? "" }))
        : [blankGroup(), blankGroup()],
);

/** Which sub-request each message belongs to (index), or null. */
const assignment = ref<Record<number, number | null>>(
    Object.fromEntries(
        props.messages.map((message) => [
            message.id,
            props.requests.findIndex((group) =>
                group.message_ids.includes(message.id),
            ),
        ]),
    ),
);

// findIndex returns -1 when not assigned: normalize to null.
for (const id of Object.keys(assignment.value)) {
    const key = Number(id);
    if (assignment.value[key] === -1) {
        assignment.value[key] = null;
    }
}

const saving = ref(false);

function addGroup() {
    groups.value.push(blankGroup());
}

function removeGroup(index: number) {
    groups.value.splice(index, 1);

    // Drop or shift the messages that pointed at the removed group.
    for (const id of Object.keys(assignment.value)) {
        const key = Number(id);
        const current = assignment.value[key];
        if (current === index) {
            assignment.value[key] = null;
        } else if (current !== null && current > index) {
            assignment.value[key] = current - 1;
        }
    }
}

const assignedCount = computed(
    () => (index: number) =>
        Object.values(assignment.value).filter((value) => value === index)
            .length,
);

function messagesOf(index: number): number[] {
    return props.messages
        .map((message) => message.id)
        .filter((id) => assignment.value[id] === index);
}

function shortTime(at: string | null): string {
    if (!at) return "";
    return new Date(at).toLocaleString("es-MX", {
        day: "2-digit",
        month: "2-digit",
        hour: "2-digit",
        minute: "2-digit",
    });
}

function save() {
    saving.value = true;
    const payload = {
        groups: groups.value.map((group, index) => ({
            ...group,
            amount: group.outcome === "approved" ? group.amount : "",
            message_ids: messagesOf(index),
        })),
    };

    router.put(saveUrl, payload, {
        preserveScroll: true,
        onFinish: () => {
            saving.value = false;
        },
    });
}
</script>

<template>
    <Head title="Dividir solicitudes · Mesa de control" />

    <div class="page-shell space-y-6">
        <PageHeader
            title="Aquí hay más de una solicitud"
            :description="`${conversation.volante} · solicitud #${conversation.folio}`"
        >
            <template #actions>
                <Button variant="ghost" as-child>
                    <Link :href="backUrl">Volver a la conversación</Link>
                </Button>
                <Button :disabled="saving" @click="save">
                    <Save class="size-4" aria-hidden="true" />
                    {{ saving ? "Guardando…" : "Guardar división" }}
                </Button>
            </template>
        </PageHeader>

        <p class="max-w-prose text-sm text-muted-foreground">
            Cuando un gestor envía la plantilla más de una vez en el mismo chat,
            asigna aquí los mensajes de cada cliente y captura su resultado. Al
            guardar, el reporte semanal mostrará cada cliente por separado con
            su monto. Deja la lista vacía (quita todas) para volver a tratarla
            como una sola solicitud.
        </p>

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
            <!-- Messages of the conversation, assignable to a sub-request -->
            <section
                class="rounded-xl border border-border bg-card p-4"
                aria-label="Mensajes de la conversación"
            >
                <h2 class="mb-3 text-sm font-semibold text-foreground">
                    Mensajes del gestor
                </h2>
                <p
                    v-if="messages.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    No hay mensajes de texto entrantes en esta conversación.
                </p>
                <ul v-else class="space-y-2">
                    <li
                        v-for="message in messages"
                        :key="message.id"
                        class="rounded-lg border border-border/70 p-2.5"
                    >
                        <div
                            class="mb-1 flex items-center justify-between gap-2 text-xs text-muted-foreground"
                        >
                            <span>{{ shortTime(message.at) }}</span>
                            <select
                                v-model.number="assignment[message.id]"
                                class="rounded-md border border-border bg-background px-2 py-1 text-xs"
                                :aria-label="`Asignar el mensaje a una solicitud`"
                            >
                                <option :value="null">Sin asignar</option>
                                <option
                                    v-for="(group, index) in groups"
                                    :key="index"
                                    :value="index"
                                >
                                    Solicitud {{ index + 1 }}
                                </option>
                            </select>
                        </div>
                        <p class="text-sm whitespace-pre-line text-foreground">
                            {{ message.body }}
                        </p>
                    </li>
                </ul>
            </section>

            <!-- Sub-requests, each with its client and result -->
            <section class="space-y-4">
                <div
                    v-for="(group, index) in groups"
                    :key="index"
                    class="rounded-xl border border-border bg-card p-4"
                >
                    <div class="mb-3 flex items-center justify-between">
                        <h3
                            class="flex items-center gap-2 text-sm font-semibold text-foreground"
                        >
                            <Users
                                class="size-4 text-emerald-500"
                                aria-hidden="true"
                            />
                            Solicitud {{ index + 1 }}
                            <span
                                class="text-xs font-normal text-muted-foreground"
                            >
                                · {{ assignedCount(index) }} mensaje(s)
                            </span>
                        </h3>
                        <Button
                            variant="ghost"
                            size="sm"
                            @click="removeGroup(index)"
                        >
                            <Trash2 class="size-4" aria-hidden="true" />
                            Quitar
                        </Button>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm">
                            <span class="text-xs text-muted-foreground"
                                >Cliente</span
                            >
                            <input
                                v-model="group.client"
                                type="text"
                                class="rounded-md border border-border bg-background px-3 py-2 text-sm"
                                placeholder="Nombre del cliente"
                            />
                        </label>
                        <label class="grid gap-1 text-sm">
                            <span class="text-xs text-muted-foreground"
                                >Sucursal</span
                            >
                            <input
                                v-model="group.branch"
                                type="text"
                                class="rounded-md border border-border bg-background px-3 py-2 text-sm"
                            />
                        </label>
                        <label class="grid gap-1 text-sm">
                            <span class="text-xs text-muted-foreground"
                                >Tipo de solicitud</span
                            >
                            <select
                                v-model="group.type"
                                class="rounded-md border border-border bg-background px-3 py-2 text-sm"
                            >
                                <option value="">—</option>
                                <option
                                    v-for="option in typeOptions"
                                    :key="option"
                                    :value="option"
                                >
                                    {{ option }}
                                </option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            <span class="text-xs text-muted-foreground"
                                >Producto</span
                            >
                            <input
                                v-model="group.product"
                                type="text"
                                class="rounded-md border border-border bg-background px-3 py-2 text-sm"
                                placeholder="S12"
                            />
                        </label>
                        <label class="grid gap-1 text-sm">
                            <span class="text-xs text-muted-foreground"
                                >Resultado</span
                            >
                            <select
                                v-model="group.outcome"
                                class="rounded-md border border-border bg-background px-3 py-2 text-sm"
                            >
                                <option :value="null">Sin resultado</option>
                                <option
                                    v-for="option in outcomeOptions"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </option>
                            </select>
                        </label>
                        <label
                            v-if="group.outcome === 'approved'"
                            class="grid gap-1 text-sm"
                        >
                            <span class="text-xs text-muted-foreground"
                                >Monto autorizado</span
                            >
                            <input
                                v-model="group.amount"
                                type="number"
                                min="0"
                                step="0.01"
                                class="rounded-md border border-border bg-background px-3 py-2 text-sm"
                                placeholder="0.00"
                            />
                        </label>
                        <label v-if="group.outcome" class="grid gap-1 text-sm">
                            <span class="text-xs text-muted-foreground"
                                >Fecha del resultado</span
                            >
                            <input
                                v-model="group.date"
                                type="date"
                                class="rounded-md border border-border bg-background px-3 py-2 text-sm"
                            />
                        </label>
                    </div>
                </div>

                <Button variant="outline" class="w-full" @click="addGroup">
                    <Plus class="size-4" aria-hidden="true" />
                    Agregar otra solicitud
                </Button>
            </section>
        </div>
    </div>
</template>
