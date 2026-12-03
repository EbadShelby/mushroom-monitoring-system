<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Sprout,
    CheckCircle2,
    XCircle,
    Clock,
    ChevronLeft,
    FileText,
    Thermometer,
    Droplets,
    Wind,
    Sun,
    Leaf,
    Plus,
    X,
    Trash2,
    Camera,
    FlaskConical,
    AlertTriangle,
    Activity,
} from '@lucide/vue';
import type { ApexOptions } from 'apexcharts';
import axios from 'axios';
import { ref, computed } from 'vue';
import { toast } from 'vue-sonner';
import VueApexCharts from 'vue3-apexcharts';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import * as cycles from '@/routes/cycles';
import type {
    GrowingCycle,
    CameraSnapshot,
    MushroomMeasurement,
    DailySensorAverage,
    ThresholdBreachSummary,
} from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Growing Cycles', href: cycles.index() },
            { title: 'Cycle Detail', href: '#' },
        ],
    },
});

interface CycleDetail extends GrowingCycle {
    day_count: number;
}

const props = defineProps<{
    cycle: CycleDetail;
    thresholds?: {
        temp_min: number;
        temp_max: number;
        humidity_low: number;
        humidity_high: number;
        co2_max: number;
        soil_warning: number;
    };
    dailyAverages?: DailySensorAverage[];
    breachSummary?: ThresholdBreachSummary;
    measurements?: MushroomMeasurement[];
    snapshots?: CameraSnapshot[];
}>();

const page = usePage();
const userRole = computed(
    () => (page.props.auth as any)?.user?.role ?? 'student',
);

// ── Status helpers ─────────────────────────────────────────────────────────────
const statusConfig = {
    active: {
        label: 'Active',
        class: 'bg-emerald-100 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/20 dark:text-emerald-300 dark:ring-emerald-500/30',
        icon: Clock,
    },
    completed: {
        label: 'Completed',
        class: 'bg-blue-100 text-blue-700 ring-blue-600/20 dark:bg-blue-500/20 dark:text-blue-300 dark:ring-blue-500/30',
        icon: CheckCircle2,
    },
    cancelled: {
        label: 'Cancelled',
        class: 'bg-red-100 text-red-700 ring-red-600/20 dark:bg-red-500/20 dark:text-red-300 dark:ring-red-500/30',
        icon: XCircle,
    },
} as const;

function statusCfg(s: string) {
    return statusConfig[s as keyof typeof statusConfig] ?? statusConfig.active;
}

function formatDate(d: string | null) {
    if (!d) {
        return '—';
    }

    return new Date(d).toLocaleDateString('en-PH', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
}

// ── Sensor average chart ────────────────────────────────────────────────────────
function buildAvgChart(
    key: 'avg_temperature' | 'avg_humidity' | 'avg_co2' | 'avg_light',
    color: string,
) {
    const avgs = props.dailyAverages ?? [];

    return {
        options: <ApexOptions>{
            chart: {
                type: 'area' as const,
                height: 160,
                toolbar: { show: false },
                background: 'transparent',
            },
            colors: [color],
            fill: {
                type: 'gradient',
                gradient: {
                    shadeIntensity: 1,
                    opacityFrom: 0.35,
                    opacityTo: 0.02,
                    stops: [0, 100],
                },
            },
            stroke: { curve: 'smooth', width: 2 },
            dataLabels: { enabled: false },
            xaxis: {
                categories: avgs.map((r) => r.date),
                labels: { style: { colors: '#94a3b8', fontSize: '9px' } },
                axisBorder: { show: false },
                axisTicks: { show: false },
            },
            yaxis: {
                labels: { style: { colors: '#94a3b8', fontSize: '9px' } },
            },
            grid: { borderColor: '#1e293b', strokeDashArray: 4 },
            tooltip: { theme: 'dark' },
        },
        series: [
            {
                name: key.replace('avg_', '').replace('_', ' '),
                data: avgs.map((r) => r[key] ?? 0),
            },
        ],
    };
}

const tempChart = computed(() => buildAvgChart('avg_temperature', '#f97316'));
const humChart = computed(() => buildAvgChart('avg_humidity', '#06b6d4'));
const co2Chart = computed(() => buildAvgChart('avg_co2', '#a78bfa'));
const lightChart = computed(() => buildAvgChart('avg_light', '#fbbf24'));

// ── Breach summary ─────────────────────────────────────────────────────────────
const breachCards = computed(() => {
    const t = props.thresholds;

    return [
        {
            label: 'Temperature',
            value: props.breachSummary?.temperature ?? 0,
            range: `${t?.temp_min ?? 22}–${t?.temp_max ?? 30}°C`,
            icon: Thermometer,
            color: 'text-orange-400',
            bg: 'bg-orange-500/10',
        },
        {
            label: 'Humidity',
            value: props.breachSummary?.humidity ?? 0,
            range: `${t?.humidity_low ?? 75}–${t?.humidity_high ?? 95}%`,
            icon: Droplets,
            color: 'text-cyan-400',
            bg: 'bg-cyan-500/10',
        },
        {
            label: 'CO₂',
            value: props.breachSummary?.co2 ?? 0,
            range: `≤ ${t?.co2_max ?? 1000}ppm`,
            icon: Wind,
            color: 'text-purple-400',
            bg: 'bg-purple-500/10',
        },
        {
            label: 'Substrate Moisture',
            value: props.breachSummary?.soil_moisture ?? 0,
            range: `≥ ${t?.soil_warning ?? 60}%`,
            icon: Leaf,
            color: 'text-amber-400',
            bg: 'bg-amber-500/10',
        },
    ];
});

// ── Add Measurement modal ──────────────────────────────────────────────────────
const showMeasureModal = ref(false);
const measureForm = ref({
    observed_date: new Date().toISOString().split('T')[0],
    height_cm: '',
    width_cm: '',
    cap_diameter_cm: '',
    fruiting_body_count: '',
    notes: '',
});
const measureErrors = ref<Record<string, string>>({});
const savingMeasure = ref(false);

async function saveMeasurement() {
    measureErrors.value = {};
    savingMeasure.value = true;

    try {
        await axios.post('/api/measurements', {
            ...measureForm.value,
            growing_cycle_id: props.cycle.id,
        });
        toast.success('Measurement saved!');
        showMeasureModal.value = false;
        measureForm.value = {
            observed_date: new Date().toISOString().split('T')[0],
            height_cm: '',
            width_cm: '',
            cap_diameter_cm: '',
            fruiting_body_count: '',
            notes: '',
        };
        router.reload({ only: ['measurements'] });
    } catch (e: any) {
        if (e.response?.status === 422) {
            measureErrors.value = e.response.data.errors ?? {};
        } else {
            toast.error('Failed to save measurement');
        }
    } finally {
        savingMeasure.value = false;
    }
}

const pendingDelete = ref<{
    type: 'measurement' | 'snapshot';
    id: number;
} | null>(null);
const deletingItem = ref(false);

function deleteMeasurement(id: number) {
    pendingDelete.value = { type: 'measurement', id };
}

function deleteSnapshot(id: number) {
    pendingDelete.value = { type: 'snapshot', id };
}

async function confirmDeleteItem() {
    const pending = pendingDelete.value;

    if (!pending) {
        return;
    }

    deletingItem.value = true;

    try {
        if (pending.type === 'measurement') {
            await axios.delete(`/api/measurements/${pending.id}`);
            toast.success('Measurement deleted');
            router.reload({ only: ['measurements'] });
        } else {
            await axios.delete(`/api/camera/${pending.id}`);
            toast.success('Photo deleted');
            router.reload({ only: ['snapshots'] });
        }

        pendingDelete.value = null;
    } catch {
        toast.error(
            pending.type === 'measurement'
                ? 'Failed to delete measurement'
                : 'Failed to delete photo',
        );
    } finally {
        deletingItem.value = false;
    }
}

// ── Lightbox ───────────────────────────────────────────────────────────────────
const lightboxSrc = ref<string | null>(null);

function openLightbox(snap: CameraSnapshot) {
    lightboxSrc.value = `/storage/${snap.file_path}`;
}

// ── Snapshot grouping ─────────────────────────────────────────────────────────
const groupedSnapshots = computed(() => {
    const snaps = props.snapshots ?? [];
    const map = new Map<string, CameraSnapshot[]>();

    for (const s of snaps) {
        const key = s.captured_date ?? '';

        if (!map.has(key)) {
            map.set(key, []);
        }

        map.get(key)!.push(s);
    }

    return Array.from(map.entries()).map(([date, items]) => ({ date, items }));
});

const snapshotNumberMap = computed(() => {
    const snaps = props.snapshots ?? [];
    const sorted = [...snaps].sort((a, b) => {
        const dateComp = (a.captured_date ?? '').localeCompare(
            b.captured_date ?? '',
        );

        if (dateComp !== 0) {
            return dateComp;
        }

        return a.id - b.id;
    });

    const map = new Map<number, number>();
    sorted.forEach((snap, idx) => {
        map.set(snap.id, idx + 1);
    });

    return map;
});

const reportUrl = computed(() => `/reports/${props.cycle.id}`);
</script>

<template>
    <Head :title="`${cycle.name} — Cycle Detail`" />

    <div class="mx-auto w-full max-w-7xl space-y-6 p-4 md:p-8 md:pt-6">
        <!-- Back + header -->
        <div>
            <Link
                :href="cycles.index()"
                class="mb-3 inline-flex items-center gap-1.5 text-sm text-muted-foreground transition hover:text-foreground dark:text-slate-400 dark:text-white"
            >
                <ChevronLeft class="h-4 w-4" /> Back to Cycles
            </Link>
            <div
                class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
            >
                <div class="flex items-start gap-4">
                    <div
                        class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-emerald-500/10"
                    >
                        <Sprout class="h-6 w-6 text-emerald-400" />
                    </div>
                    <div>
                        <div class="flex flex-wrap items-center gap-3">
                            <h1
                                class="text-2xl font-bold text-foreground dark:text-white"
                            >
                                {{ cycle.name }}
                            </h1>
                            <span
                                class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset"
                                :class="statusCfg(cycle.status).class"
                            >
                                <component
                                    :is="statusCfg(cycle.status).icon"
                                    class="h-3 w-3"
                                />
                                {{ statusCfg(cycle.status).label }}
                            </span>
                        </div>
                        <p
                            class="mt-1 text-sm text-muted-foreground dark:text-slate-400"
                        >
                            {{ cycle.mushroom_variety }} &bull;
                            {{ cycle.substrate_type }}
                        </p>
                    </div>
                </div>
                <a
                    :href="reportUrl"
                    target="_blank"
                    class="flex items-center gap-2 self-start rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-semibold text-foreground shadow-lg shadow-blue-900/40 transition hover:bg-blue-500 active:scale-95 sm:self-auto dark:text-white"
                >
                    <FileText class="h-4 w-4" />
                    Generate Report
                </a>
            </div>
        </div>

        <!-- Cycle meta cards -->
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <div
                class="rounded-2xl border border-border/50 bg-card/50 p-4 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
            >
                <p
                    class="text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                >
                    Day
                </p>
                <p
                    class="mt-1 text-3xl font-bold text-foreground dark:text-white"
                >
                    {{ cycle.day_count }}
                </p>
            </div>
            <div
                class="rounded-2xl border border-border/50 bg-card/50 p-4 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
            >
                <p
                    class="text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                >
                    Start Date
                </p>
                <p
                    class="mt-1 text-sm font-semibold text-foreground dark:text-white"
                >
                    {{ formatDate(cycle.start_date) }}
                </p>
            </div>
            <div
                class="rounded-2xl border border-border/50 bg-card/50 p-4 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
            >
                <p
                    class="text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                >
                    End Date
                </p>
                <p
                    class="mt-1 text-sm font-semibold text-foreground dark:text-white"
                >
                    {{ formatDate(cycle.end_date) }}
                </p>
            </div>
            <div
                class="rounded-2xl border border-border/50 bg-card/50 p-4 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
            >
                <p
                    class="text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                >
                    Total Readings
                </p>
                <p
                    class="mt-1 text-3xl font-bold text-foreground dark:text-white"
                >
                    {{ breachSummary?.total_readings?.toLocaleString() ?? '—' }}
                </p>
            </div>
        </div>

        <!-- Notes -->
        <div
            v-if="cycle.notes"
            class="rounded-2xl border border-border/50 bg-card/50 p-4 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
        >
            <p class="text-sm text-foreground/80 dark:text-slate-300">
                <span class="font-semibold text-slate-200">Notes: </span
                >{{ cycle.notes }}
            </p>
        </div>

        <!-- Threshold Breaches -->
        <div
            class="rounded-2xl border border-border/50 bg-card/50 p-5 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
        >
            <div class="mb-4 flex flex-wrap items-baseline justify-between gap-2">
                <h2
                    class="flex items-center gap-2 text-base font-semibold text-foreground dark:text-white"
                >
                    <AlertTriangle class="h-4 w-4 text-amber-400" />
                    Threshold Breach Summary
                </h2>
                <span class="text-xs text-muted-foreground">
                    Counted at most once every 15 mins per sensor
                </span>
            </div>
            <div
                v-if="!breachSummary"
                class="grid grid-cols-2 gap-4 sm:grid-cols-4"
            >
                <div
                    v-for="i in 4"
                    :key="i"
                    class="h-20 animate-pulse rounded-2xl bg-muted dark:bg-slate-700/40"
                />
            </div>
            <div v-else class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                <div
                    v-for="card in breachCards"
                    :key="card.label"
                    class="rounded-2xl border border-border p-4 dark:border-slate-700/30"
                    :class="card.bg"
                >
                    <div class="mb-2 flex items-center gap-2">
                        <component
                            :is="card.icon"
                            class="h-4 w-4"
                            :class="card.color"
                        />
                        <span
                            class="text-xs text-muted-foreground dark:text-slate-400"
                            >{{ card.label }}</span
                        >
                    </div>
                    <p
                        class="text-3xl font-bold"
                        :class="
                            card.value > 0
                                ? 'text-amber-300'
                                : 'text-emerald-400'
                        "
                    >
                        {{ card.value.toLocaleString() }}
                    </p>
                    <p
                        class="mt-1 text-xs text-muted-foreground/80 dark:text-slate-500"
                    >
                        {{ card.value === 1 ? 'breach' : 'breaches' }} &bull;
                        target {{ card.range }}
                    </p>
                </div>
            </div>
        </div>

        <!-- Daily Sensor Average Charts -->
        <div
            class="rounded-2xl border border-border/50 bg-card/50 p-5 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
        >
            <h2
                class="mb-4 flex items-center gap-2 text-base font-semibold text-foreground dark:text-white"
            >
                <Activity class="h-4 w-4 text-emerald-400" />
                Daily Sensor Averages
            </h2>
            <div
                v-if="!dailyAverages"
                class="grid grid-cols-1 gap-4 sm:grid-cols-2"
            >
                <div
                    v-for="i in 4"
                    :key="i"
                    class="h-40 animate-pulse rounded-2xl bg-muted dark:bg-slate-700/40"
                />
            </div>
            <div
                v-else-if="dailyAverages.length === 0"
                class="py-10 text-center text-sm text-muted-foreground/80 dark:text-slate-500"
            >
                No sensor readings recorded for this cycle yet.
            </div>
            <div v-else class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div
                    class="rounded-2xl border border-border bg-muted/30 p-4 dark:border-slate-700/30 dark:bg-slate-900/60"
                >
                    <div class="mb-2 flex items-center gap-2">
                        <Thermometer class="h-4 w-4 text-orange-400" />
                        <span
                            class="text-sm font-medium text-foreground/80 dark:text-slate-300"
                            >Temperature (°C)</span
                        >
                    </div>
                    <VueApexCharts
                        :options="tempChart.options"
                        :series="tempChart.series"
                        height="140"
                    />
                </div>
                <div
                    class="rounded-2xl border border-border bg-muted/30 p-4 dark:border-slate-700/30 dark:bg-slate-900/60"
                >
                    <div class="mb-2 flex items-center gap-2">
                        <Droplets class="h-4 w-4 text-cyan-400" />
                        <span
                            class="text-sm font-medium text-foreground/80 dark:text-slate-300"
                            >Humidity (%)</span
                        >
                    </div>
                    <VueApexCharts
                        :options="humChart.options"
                        :series="humChart.series"
                        height="140"
                    />
                </div>
                <div
                    class="rounded-2xl border border-border bg-muted/30 p-4 dark:border-slate-700/30 dark:bg-slate-900/60"
                >
                    <div class="mb-2 flex items-center gap-2">
                        <Wind class="h-4 w-4 text-purple-400" />
                        <span
                            class="text-sm font-medium text-foreground/80 dark:text-slate-300"
                            >CO₂ (ppm)</span
                        >
                    </div>
                    <VueApexCharts
                        :options="co2Chart.options"
                        :series="co2Chart.series"
                        height="140"
                    />
                </div>
                <div
                    class="rounded-2xl border border-border bg-muted/30 p-4 dark:border-slate-700/30 dark:bg-slate-900/60"
                >
                    <div class="mb-2 flex items-center gap-2">
                        <Sun class="h-4 w-4 text-amber-400" />
                        <span
                            class="text-sm font-medium text-foreground/80 dark:text-slate-300"
                            >Light Level (lux)</span
                        >
                    </div>
                    <VueApexCharts
                        :options="lightChart.options"
                        :series="lightChart.series"
                        height="140"
                    />
                </div>
            </div>
        </div>

        <!-- Measurement History -->
        <div
            class="rounded-2xl border border-border/50 bg-card/50 p-5 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
        >
            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                <h2
                    class="flex items-center gap-2 text-base font-semibold text-foreground dark:text-white"
                >
                    <FlaskConical class="h-4 w-4 text-emerald-400" />
                    Harvest Measurements
                </h2>
                <button
                    v-if="userRole !== 'student'"
                    class="flex items-center gap-1.5 rounded-xl bg-emerald-600/20 px-3 py-1.5 text-xs font-semibold text-emerald-300 ring-1 ring-emerald-500/30 transition hover:bg-emerald-600/30"
                    @click="showMeasureModal = true"
                >
                    <Plus class="h-3.5 w-3.5" /> Log Measurement
                </button>
            </div>
            <div v-if="!measurements" class="space-y-2">
                <div
                    v-for="i in 3"
                    :key="i"
                    class="h-10 animate-pulse rounded-xl bg-muted dark:bg-slate-700/40"
                />
            </div>
            <div
                v-else-if="measurements.length === 0"
                class="py-8 text-center text-sm text-muted-foreground/80 dark:text-slate-500"
            >
                No harvest measurements recorded yet.
            </div>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr
                            class="border-b border-border/50 dark:border-border dark:border-slate-700/50"
                        >
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Harvest Date
                            </th>
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Avg Height (cm)
                            </th>
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Avg Width (cm)
                            </th>
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Cap Diam. (cm)
                            </th>
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Fruiting Bodies
                            </th>
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Recorded By
                            </th>
                            <th
                                v-if="userRole !== 'student'"
                                class="pb-2.5 text-right text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Actions
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-700/30">
                        <tr
                            v-for="m in measurements"
                            :key="m.id"
                            class="group hover:bg-muted dark:bg-slate-700/10"
                        >
                            <td
                                class="py-3 pr-4 text-foreground/80 dark:text-slate-300"
                            >
                                {{ formatDate(m.observed_date) }}
                            </td>
                            <td
                                class="py-3 pr-4 text-foreground/80 dark:text-slate-300"
                            >
                                {{ m.height_cm ?? '—' }}
                            </td>
                            <td
                                class="py-3 pr-4 text-foreground/80 dark:text-slate-300"
                            >
                                {{ m.width_cm ?? '—' }}
                            </td>
                            <td
                                class="py-3 pr-4 text-foreground/80 dark:text-slate-300"
                            >
                                {{ m.cap_diameter_cm ?? '—' }}
                            </td>
                            <td
                                class="py-3 pr-4 text-foreground/80 dark:text-slate-300"
                            >
                                {{ m.fruiting_body_count ?? '—' }}
                            </td>
                            <td
                                class="py-3 pr-4 text-foreground/80 dark:text-slate-300"
                            >
                                {{ m.user?.name ?? '—' }}
                            </td>
                            <td
                                v-if="userRole !== 'student'"
                                class="py-3 text-right"
                            >
                                <button
                                    class="rounded-lg p-1.5 text-muted-foreground/80 transition hover:bg-red-500/10 hover:text-red-400 dark:text-slate-500"
                                    @click="deleteMeasurement(m.id)"
                                >
                                    <Trash2 class="h-3.5 w-3.5" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Camera Snapshot Timeline -->
        <div
            class="rounded-2xl border border-border/50 bg-card/50 p-5 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
        >
            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                <h2
                    class="flex items-center gap-2 text-base font-semibold text-foreground dark:text-white"
                >
                    <Camera class="h-4 w-4 text-emerald-400" />
                    Growth Photo Timeline
                </h2>
                <Link
                    :href="`/camera?cycle_id=${cycle.id}`"
                    class="flex items-center gap-1.5 rounded-xl bg-muted px-3 py-1.5 text-xs font-medium text-foreground/80 transition hover:bg-slate-600 dark:bg-slate-700 dark:text-slate-300"
                >
                    View All Photos
                </Link>
            </div>
            <div
                v-if="!snapshots"
                class="grid grid-cols-3 gap-3 sm:grid-cols-4 lg:grid-cols-6"
            >
                <div
                    v-for="i in 8"
                    :key="i"
                    class="aspect-square animate-pulse rounded-xl bg-muted dark:bg-slate-700/40"
                />
            </div>
            <div v-else-if="snapshots.length === 0" class="py-10 text-center">
                <div
                    class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-muted/50 dark:bg-muted dark:bg-slate-700/50"
                >
                    <Camera
                        class="h-7 w-7 text-muted-foreground/80 dark:text-slate-500"
                    />
                </div>
                <p class="text-sm text-muted-foreground/80 dark:text-slate-500">
                    No photos uploaded for this cycle yet.
                </p>
            </div>
            <div v-else class="space-y-5">
                <div v-for="group in groupedSnapshots" :key="group.date">
                    <p
                        class="mb-2 text-xs font-semibold text-muted-foreground dark:text-slate-400"
                    >
                        {{ formatDate(group.date) }}
                    </p>
                    <div
                        class="grid grid-cols-3 gap-3 sm:grid-cols-4 lg:grid-cols-6"
                    >
                        <div
                            v-for="snap in group.items"
                            :key="snap.id"
                            class="group relative aspect-square cursor-pointer overflow-hidden rounded-xl bg-muted/30 dark:bg-slate-900"
                            @click="openLightbox(snap)"
                        >
                            <img
                                :src="`/storage/${snap.file_path}`"
                                :alt="snap.file_name"
                                class="h-full w-full object-cover transition group-hover:scale-105"
                            />
                            <div
                                class="absolute inset-0 flex items-end bg-gradient-to-t from-black/60 to-transparent opacity-0 transition group-hover:opacity-100"
                            >
                                <div class="p-2">
                                    <p
                                        v-if="snapshotNumberMap.has(snap.id)"
                                        class="text-xs font-semibold text-foreground dark:text-white"
                                    >
                                        Snapshot
                                        {{ snapshotNumberMap.get(snap.id) }}
                                    </p>
                                </div>
                            </div>
                            <button
                                v-if="userRole !== 'student'"
                                class="absolute top-1 right-1 rounded-lg bg-red-500/80 p-1 opacity-100 transition sm:opacity-0 sm:group-hover:opacity-100"
                                @click.stop="deleteSnapshot(snap.id)"
                            >
                                <Trash2
                                    class="h-3 w-3 text-foreground dark:text-white"
                                />
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Measurement Modal -->
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-200"
            enter-from-class="opacity-0"
            leave-active-class="transition duration-150"
            leave-to-class="opacity-0"
        >
            <div
                v-if="showMeasureModal"
                class="fixed inset-0 z-50 flex items-center justify-center p-4"
                style="background: rgba(0, 0, 0, 0.7)"
                @click.self="showMeasureModal = false"
            >
                <div
                    class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-border/50 bg-muted/30 shadow-2xl dark:border-border dark:border-slate-700/50 dark:bg-slate-900"
                >
                    <div
                        class="flex items-center justify-between border-b border-border/50 px-6 py-4 dark:border-border dark:border-slate-700/50"
                    >
                        <h2
                            class="text-lg font-semibold text-foreground dark:text-white"
                        >
                            Log Harvest Measurement
                        </h2>
                        <button
                            class="rounded-lg p-1.5 text-muted-foreground hover:bg-muted dark:bg-slate-700 dark:text-slate-400"
                            @click="showMeasureModal = false"
                        >
                            <X class="h-4 w-4" />
                        </button>
                    </div>
                    <form
                        class="space-y-4 p-6"
                        @submit.prevent="saveMeasurement"
                    >
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label
                                    class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                    >Harvest Date
                                    <span class="text-red-400">*</span></label
                                >
                                <input
                                    v-model="measureForm.observed_date"
                                    type="date"
                                    class="w-full rounded-xl border border-border bg-card px-4 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                    style="color-scheme: dark"
                                />
                            </div>
                            <div>
                                <label
                                    class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                    >Fruiting Body Count</label
                                >
                                <input
                                    v-model.number="
                                        measureForm.fruiting_body_count
                                    "
                                    type="number"
                                    min="0"
                                    placeholder="0"
                                    class="w-full rounded-xl border border-border bg-card px-4 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                />
                            </div>
                        </div>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <label
                                    class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                    >Avg Height (cm)</label
                                >
                                <input
                                    v-model="measureForm.height_cm"
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    placeholder="0.0"
                                    class="w-full rounded-xl border border-border bg-card px-4 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                />
                            </div>
                            <div>
                                <label
                                    class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                    >Avg Width (cm)</label
                                >
                                <input
                                    v-model="measureForm.width_cm"
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    placeholder="0.0"
                                    class="w-full rounded-xl border border-border bg-card px-4 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                />
                            </div>
                            <div>
                                <label
                                    class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                    >Cap Diam. (cm)</label
                                >
                                <input
                                    v-model="measureForm.cap_diameter_cm"
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    placeholder="0.0"
                                    class="w-full rounded-xl border border-border bg-card px-4 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                />
                            </div>
                        </div>
                        <div>
                            <label
                                class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                >Notes</label
                            >
                            <textarea
                                v-model="measureForm.notes"
                                rows="2"
                                class="w-full resize-none rounded-xl border border-border bg-card px-4 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                            />
                        </div>
                        <div class="flex gap-3 pt-1">
                            <button
                                type="button"
                                class="flex-1 rounded-xl border border-border py-2.5 text-sm text-foreground/80 hover:bg-card dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300"
                                @click="showMeasureModal = false"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                :disabled="savingMeasure"
                                class="flex flex-1 items-center justify-center gap-2 rounded-xl bg-emerald-600 py-2.5 text-sm font-semibold text-foreground hover:bg-emerald-500 disabled:opacity-60 dark:text-white"
                            >
                                <span
                                    v-if="savingMeasure"
                                    class="h-4 w-4 animate-spin rounded-full border-2 border-white border-t-transparent"
                                />
                                {{ savingMeasure ? 'Saving...' : 'Save' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Transition>
    </Teleport>

    <!-- Lightbox -->
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-200"
            enter-from-class="opacity-0"
            leave-active-class="transition duration-150"
            leave-to-class="opacity-0"
        >
            <div
                v-if="lightboxSrc"
                class="fixed inset-0 z-50 flex items-center justify-center p-4"
                style="background: rgba(0, 0, 0, 0.9)"
                @click="lightboxSrc = null"
            >
                <button
                    class="absolute top-4 right-4 rounded-full bg-card p-2 text-foreground backdrop-blur-sm hover:bg-muted dark:bg-slate-700 dark:bg-slate-800/80 dark:text-white"
                >
                    <X class="h-5 w-5" />
                </button>
                <img
                    :src="lightboxSrc"
                    alt="Full size"
                    class="max-h-[90vh] max-w-full rounded-2xl shadow-2xl"
                    @click.stop
                />
            </div>
        </Transition>
    </Teleport>

    <ConfirmDialog
        :open="pendingDelete !== null"
        :title="
            pendingDelete?.type === 'measurement'
                ? 'Delete Measurement?'
                : 'Delete Photo?'
        "
        :description="
            pendingDelete?.type === 'measurement'
                ? 'This measurement will be permanently deleted and cannot be undone.'
                : 'This photo will be permanently deleted and cannot be undone.'
        "
        confirm-label="Delete"
        :loading="deletingItem"
        @confirm="confirmDeleteItem"
        @cancel="pendingDelete = null"
    />
</template>
