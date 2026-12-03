<script setup lang="ts">
import { Calculator, Plus, Trash2, ChevronDown, ChevronUp } from '@lucide/vue';
import { ref, computed, nextTick, watch } from 'vue';

interface PinRow {
    id: number;
    height_cm: string;
    width_cm: string;
    cap_diameter_cm: string;
}

const props = defineProps<{
    fruitingBodyCount?: string | number;
}>();

const emit = defineEmits<{
    (
        e: 'update:averages',
        payload: {
            height_cm: string;
            width_cm: string;
            cap_diameter_cm: string;
        },
    ): void;
    (e: 'apply-count', count: number): void;
}>();

const isOpen = ref(false);
let nextRowId = 1;

function createRow(): PinRow {
    return {
        id: nextRowId++,
        height_cm: '',
        width_cm: '',
        cap_diameter_cm: '',
    };
}

const rows = ref<PinRow[]>([createRow(), createRow(), createRow()]);
const firstInputRefs = ref<Record<number, HTMLInputElement | null>>({});

function setFirstInputRef(id: number, el: unknown) {
    if (el instanceof HTMLInputElement) {
        firstInputRefs.value[id] = el;
    } else {
        delete firstInputRefs.value[id];
    }
}

function addRow(focusNew = false) {
    const row = createRow();
    rows.value.push(row);

    if (focusNew) {
        nextTick(() => {
            firstInputRefs.value[row.id]?.focus();
        });
    }
}

function removeRow(id: number) {
    if (rows.value.length <= 1) {
        rows.value = [createRow()];

        return;
    }

    rows.value = rows.value.filter((r) => r.id !== id);
}

function clearAll() {
    rows.value = [createRow(), createRow(), createRow()];
}

function averageColumn(
    key: 'height_cm' | 'width_cm' | 'cap_diameter_cm',
): number | null {
    const values: number[] = [];

    for (const row of rows.value) {
        const raw = String(row[key]).trim();

        if (raw === '') {
            continue;
        }

        const parsed = Number(raw);

        if (!Number.isNaN(parsed) && parsed >= 0) {
            values.push(parsed);
        }
    }

    if (values.length === 0) {
        return null;
    }

    const sum = values.reduce((acc, v) => acc + v, 0);

    return Math.round((sum / values.length) * 10) / 10;
}

const avgHeight = computed(() => averageColumn('height_cm'));
const avgWidth = computed(() => averageColumn('width_cm'));
const avgCap = computed(() => averageColumn('cap_diameter_cm'));

const filledPinCount = computed(
    () =>
        rows.value.filter(
            (r) =>
                String(r.height_cm).trim() !== '' ||
                String(r.width_cm).trim() !== '' ||
                String(r.cap_diameter_cm).trim() !== '',
        ).length,
);

const hasAnyValue = computed(() => filledPinCount.value > 0);

const currentCountMatches = computed(
    () =>
        String(props.fruitingBodyCount ?? '').trim() !== '' &&
        Number(props.fruitingBodyCount) === filledPinCount.value,
);

watch([avgHeight, avgWidth, avgCap], ([h, w, c]) => {
    if (!isOpen.value) {
        return;
    }

    emit('update:averages', {
        height_cm: h !== null ? String(h) : '',
        width_cm: w !== null ? String(w) : '',
        cap_diameter_cm: c !== null ? String(c) : '',
    });
});

function handleCapEnter(index: number) {
    if (index === rows.value.length - 1) {
        addRow(true);
    } else {
        const nextRow = rows.value[index + 1];

        if (nextRow) {
            firstInputRefs.value[nextRow.id]?.focus();
        }
    }
}
</script>

<template>
    <div
        class="rounded-xl border border-border/60 bg-muted/20 dark:border-slate-700/60 dark:bg-slate-800/40"
    >
        <button
            type="button"
            class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-xs font-medium text-emerald-700 transition hover:bg-emerald-500/5 dark:text-emerald-300"
            @click="isOpen = !isOpen"
        >
            <span class="flex items-center gap-1.5">
                <Calculator class="h-3.5 w-3.5 shrink-0" />
                <span>Calculate averages from individual pins</span>
                <span
                    v-if="hasAnyValue"
                    class="rounded-full bg-emerald-500/15 px-2 py-0.5 text-[10px] font-semibold"
                >
                    {{ filledPinCount }}
                    {{ filledPinCount === 1 ? 'pin' : 'pins' }}
                </span>
            </span>
            <ChevronUp v-if="isOpen" class="h-3.5 w-3.5 shrink-0" />
            <ChevronDown v-else class="h-3.5 w-3.5 shrink-0" />
        </button>

        <div
            v-if="isOpen"
            class="space-y-2.5 border-t border-border/50 p-3 dark:border-slate-700/50"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-[11px] text-muted-foreground">
                    Enter each pin below — averages fill in automatically. Press
                    <kbd
                        class="rounded border border-border/60 bg-background px-1 py-0.5 font-mono text-[10px]"
                        >Enter</kbd
                    >
                    on Cap to add the next pin.
                </p>
                <button
                    v-if="hasAnyValue"
                    type="button"
                    class="text-[11px] font-medium text-muted-foreground transition hover:text-foreground"
                    @click="clearAll"
                >
                    Clear
                </button>
            </div>

            <div class="max-h-48 space-y-1.5 overflow-y-auto pr-1">
                <div
                    class="grid grid-cols-[2rem_1fr_1fr_1fr_1.75rem] items-center gap-1.5 text-[10px] font-semibold tracking-wider text-muted-foreground uppercase"
                >
                    <span>Pin</span>
                    <span>Stem L (cm)</span>
                    <span>Stem W (cm)</span>
                    <span>Cap (cm)</span>
                    <span />
                </div>

                <div
                    v-for="(row, idx) in rows"
                    :key="row.id"
                    class="grid grid-cols-[2rem_1fr_1fr_1fr_1.75rem] items-center gap-1.5"
                >
                    <span class="font-mono text-xs text-muted-foreground">
                        #{{ idx + 1 }}
                    </span>
                    <input
                        :ref="(el) => setFirstInputRef(row.id, el)"
                        v-model="row.height_cm"
                        type="number"
                        step="0.1"
                        min="0"
                        placeholder="5.5"
                        class="w-full rounded-lg border border-border/60 bg-background px-2 py-1 text-xs text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                    />
                    <input
                        v-model="row.width_cm"
                        type="number"
                        step="0.1"
                        min="0"
                        placeholder="1.2"
                        class="w-full rounded-lg border border-border/60 bg-background px-2 py-1 text-xs text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                    />
                    <input
                        v-model="row.cap_diameter_cm"
                        type="number"
                        step="0.1"
                        min="0"
                        placeholder="6.0"
                        class="w-full rounded-lg border border-border/60 bg-background px-2 py-1 text-xs text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                        @keydown.enter.prevent="handleCapEnter(idx)"
                    />
                    <button
                        type="button"
                        title="Remove pin"
                        class="flex h-7 w-7 items-center justify-center rounded-lg text-muted-foreground/70 transition hover:bg-red-500/10 hover:text-red-400"
                        @click="removeRow(row.id)"
                    >
                        <Trash2 class="h-3.5 w-3.5" />
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                <button
                    type="button"
                    class="inline-flex items-center gap-1 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1 text-xs font-medium text-emerald-700 transition hover:bg-emerald-500/20 dark:text-emerald-300"
                    @click="addRow(true)"
                >
                    <Plus class="h-3 w-3" />
                    Add Pin
                </button>

                <div class="flex flex-wrap items-center gap-2 text-[11px]">
                    <span
                        v-if="hasAnyValue"
                        class="font-mono text-muted-foreground"
                    >
                        Avg:
                        {{ avgHeight !== null ? avgHeight : '—' }} /
                        {{ avgWidth !== null ? avgWidth : '—' }} /
                        {{ avgCap !== null ? avgCap : '—' }} cm
                    </span>
                    <button
                        v-if="hasAnyValue && !currentCountMatches"
                        type="button"
                        class="rounded-md border border-border/60 bg-background px-2 py-0.5 text-[11px] font-medium text-foreground transition hover:border-emerald-500/50 hover:text-emerald-600 dark:hover:text-emerald-400"
                        @click="emit('apply-count', filledPinCount)"
                    >
                        Set Fruiting Bodies = {{ filledPinCount }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
