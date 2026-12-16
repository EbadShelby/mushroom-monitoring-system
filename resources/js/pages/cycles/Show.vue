<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Sprout,
    CheckCircle2,
    XCircle,
    Clock,
    ChevronLeft,
    Eye,
    FileText,
    Thermometer,
    Droplets,
    Wind,
    Sun,
    Leaf,
    Plus,
    X,
    Pencil,
    Trash2,
    Camera,
    FlaskConical,
    AlertTriangle,
    Activity,
} from '@lucide/vue';
import type { ApexOptions } from 'apexcharts';
import axios from 'axios';
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { toast } from 'vue-sonner';
import VueApexCharts from 'vue3-apexcharts';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import HarvestPinCalculator from '@/components/HarvestPinCalculator.vue';
import SnapshotLightbox from '@/components/SnapshotLightbox.vue';
import {
    deltaToneClass,
    formatCompactDelta,
    formatElapsedHours,
    formatGrowthDelta,
} from '@/lib/growthStage';
import * as cycles from '@/routes/cycles';
import type {
    GrowingCycle,
    FlushProgress,
    CameraSnapshot,
    MushroomMeasurement,
    PinMeasurement,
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
    total_bags: number;
    bags_harvested: number;
    flush_progress: FlushProgress[];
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

// ── Add / Edit Measurement modal ───────────────────────────────────────────────
const showMeasureModal = ref(false);
const editingMeasurementId = ref<number | null>(null);
const measureForm = ref({
    observed_date: new Date().toISOString().split('T')[0],
    flush_number: 1,
    height_cm: '' as string | number,
    width_cm: '' as string | number,
    cap_diameter_cm: '' as string | number,
    pin_measurements: [] as PinMeasurement[],
    fruiting_body_count: '' as string | number,
    bags_harvested: '' as string | number,
    notes: '',
});
const measureErrors = ref<Record<string, string>>({});
const savingMeasure = ref(false);
const viewingMeasurement = ref<MushroomMeasurement | null>(null);

function openViewMeasurementModal(m: MushroomMeasurement) {
    viewingMeasurement.value = m;
}

function editFromViewModal() {
    if (!viewingMeasurement.value) {
        return;
    }

    const target = viewingMeasurement.value;
    viewingMeasurement.value = null;
    openEditMeasurementModal(target);
}

interface PinMaxes {
    maxHeight: number | null;
    maxWidth: number | null;
    maxCap: number | null;
    maxHeightPin: number | null;
    maxWidthPin: number | null;
    maxCapPin: number | null;
}

function getPinMaxes(pins: PinMeasurement[]): PinMaxes {
    let maxHeight: number | null = null;
    let maxWidth: number | null = null;
    let maxCap: number | null = null;
    let maxHeightPin: number | null = null;
    let maxWidthPin: number | null = null;
    let maxCapPin: number | null = null;

    pins.forEach((p, idx) => {
        const pinNum = idx + 1;

        if (
            p.height_cm !== null &&
            (maxHeight === null || p.height_cm > maxHeight)
        ) {
            maxHeight = p.height_cm;
            maxHeightPin = pinNum;
        }

        if (
            p.width_cm !== null &&
            (maxWidth === null || p.width_cm > maxWidth)
        ) {
            maxWidth = p.width_cm;
            maxWidthPin = pinNum;
        }

        if (
            p.cap_diameter_cm !== null &&
            (maxCap === null || p.cap_diameter_cm > maxCap)
        ) {
            maxCap = p.cap_diameter_cm;
            maxCapPin = pinNum;
        }
    });

    return {
        maxHeight,
        maxWidth,
        maxCap,
        maxHeightPin,
        maxWidthPin,
        maxCapPin,
    };
}

const viewingPinMaxes = computed(() =>
    viewingMeasurement.value?.pin_measurements?.length
        ? getPinMaxes(viewingMeasurement.value.pin_measurements)
        : null,
);

const flushProgress = computed<FlushProgress[]>(() => {
    if (props.measurements) {
        const totals = new Map<number, number>();

        for (const m of props.measurements) {
            if ((m.bags_harvested ?? 0) > 0) {
                const flush = Math.max(1, Number(m.flush_number || 1));
                totals.set(
                    flush,
                    (totals.get(flush) ?? 0) + Number(m.bags_harvested ?? 0),
                );
            }
        }

        return Array.from(totals.entries())
            .sort(([a], [b]) => a - b)
            .map(([flush_number, bags_harvested]) => ({
                flush_number,
                bags_harvested,
            }));
    }

    return props.cycle.flush_progress ?? [];
});

const flushOptions = computed<number[]>(() => {
    const highest = Math.max(
        6,
        measureForm.value.flush_number,
        ...flushProgress.value.map((fp) => fp.flush_number + 1),
    );

    return Array.from({ length: highest }, (_, i) => i + 1);
});

function suggestedNextFlush(): number {
    const list = flushProgress.value;

    if (list.length === 0) {
        return 1;
    }

    const latest = list[list.length - 1];

    if (
        props.cycle.total_bags > 0 &&
        latest.bags_harvested >= props.cycle.total_bags
    ) {
        return Math.min(20, latest.flush_number + 1);
    }

    return latest.flush_number;
}

function openAddMeasurementModal() {
    editingMeasurementId.value = null;
    measureErrors.value = {};
    measureForm.value = {
        observed_date: new Date().toISOString().split('T')[0],
        flush_number: suggestedNextFlush(),
        height_cm: '',
        width_cm: '',
        cap_diameter_cm: '',
        pin_measurements: [],
        fruiting_body_count: '',
        bags_harvested: '',
        notes: '',
    };
    showMeasureModal.value = true;
}

function openEditMeasurementModal(m: MushroomMeasurement) {
    editingMeasurementId.value = m.id;
    measureErrors.value = {};
    measureForm.value = {
        observed_date: m.observed_date.split('T')[0],
        flush_number: Math.max(1, Number(m.flush_number || 1)),
        height_cm: m.height_cm ?? '',
        width_cm: m.width_cm ?? '',
        cap_diameter_cm: m.cap_diameter_cm ?? '',
        pin_measurements: m.pin_measurements ? [...m.pin_measurements] : [],
        fruiting_body_count: m.fruiting_body_count ?? '',
        bags_harvested: m.bags_harvested ?? '',
        notes: m.notes ?? '',
    };
    showMeasureModal.value = true;
}

function closeMeasureModal() {
    if (savingMeasure.value) {
        return;
    }

    showMeasureModal.value = false;
    editingMeasurementId.value = null;
}

function parseOptionalNumber(val: string | number): number | null {
    return String(val).trim() !== '' ? Number(val) : null;
}

async function saveMeasurement() {
    measureErrors.value = {};
    savingMeasure.value = true;

    const payload = {
        observed_date: measureForm.value.observed_date,
        flush_number: Number(measureForm.value.flush_number) || 1,
        height_cm: parseOptionalNumber(measureForm.value.height_cm),
        width_cm: parseOptionalNumber(measureForm.value.width_cm),
        cap_diameter_cm: parseOptionalNumber(measureForm.value.cap_diameter_cm),
        pin_measurements:
            measureForm.value.pin_measurements.length > 0
                ? measureForm.value.pin_measurements
                : null,
        fruiting_body_count: parseOptionalNumber(
            measureForm.value.fruiting_body_count,
        ),
        bags_harvested: parseOptionalNumber(measureForm.value.bags_harvested),
        notes: measureForm.value.notes.trim() || null,
    };

    try {
        if (editingMeasurementId.value !== null) {
            await axios.put(
                `/api/measurements/${editingMeasurementId.value}`,
                payload,
            );
            toast.success('Measurement updated!');
        } else {
            await axios.post('/api/measurements', {
                ...payload,
                growing_cycle_id: props.cycle.id,
            });
            toast.success('Measurement saved!');
        }

        showMeasureModal.value = false;
        editingMeasurementId.value = null;
        router.reload({ only: ['measurements', 'cycle'] });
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
            router.reload({ only: ['measurements', 'cycle'] });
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

    return Array.from(map.entries())
        .sort(([a], [b]) => b.localeCompare(a))
        .map(([date, items]) => ({ date, items }));
});

const orderedSnapshots = computed(() =>
    groupedSnapshots.value.flatMap((g) => g.items),
);

// ── Lightbox ──────────────────────────────────────────────────────────────────
const lightboxSnap = ref<CameraSnapshot | null>(null);
const lightboxIdx = ref(0);

function formatTime(d: string | null | undefined) {
    if (!d) {
        return null;
    }

    const parsed = new Date(d);

    if (Number.isNaN(parsed.getTime())) {
        return null;
    }

    return parsed.toLocaleTimeString('en-PH', {
        hour: 'numeric',
        minute: '2-digit',
        hour12: true,
    });
}

function openLightbox(snap: CameraSnapshot) {
    lightboxSnap.value = snap;
    lightboxIdx.value = orderedSnapshots.value.findIndex(
        (s) => s.id === snap.id,
    );
}

function lightboxPrev() {
    if (lightboxIdx.value > 0) {
        lightboxIdx.value--;
        lightboxSnap.value = orderedSnapshots.value[lightboxIdx.value];
    }
}

function lightboxNext() {
    if (lightboxIdx.value < orderedSnapshots.value.length - 1) {
        lightboxIdx.value++;
        lightboxSnap.value = orderedSnapshots.value[lightboxIdx.value];
    }
}

function handleLightboxKeydown(e: KeyboardEvent) {
    if (!lightboxSnap.value) {
        return;
    }

    if (e.key === 'ArrowLeft') {
        e.preventDefault();
        lightboxPrev();
    } else if (e.key === 'ArrowRight') {
        e.preventDefault();
        lightboxNext();
    } else if (e.key === 'Escape') {
        lightboxSnap.value = null;
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleLightboxKeydown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleLightboxKeydown);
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

// ── Growth Progression (measured captures only) ───────────────────────────────
const analyzedSnapshotsChrono = computed(() =>
    [...(props.snapshots ?? [])]
        .filter(
            (s) =>
                s.ai_status === 'completed' &&
                ((s.ai_max_height_cm !== null &&
                    s.ai_max_height_cm !== undefined) ||
                    (s.ai_max_cap_diameter_cm !== null &&
                        s.ai_max_cap_diameter_cm !== undefined)),
        )
        .sort((a, b) => {
            const dateComp = (a.captured_date ?? '').localeCompare(
                b.captured_date ?? '',
            );

            return dateComp !== 0 ? dateComp : a.id - b.id;
        }),
);

function formatShortCaptureLabel(snap: CameraSnapshot): string {
    const d = snap.captured_date
        ? new Date(snap.captured_date).toLocaleDateString('en-PH', {
              month: 'short',
              day: 'numeric',
          })
        : '—';
    const t = formatTime(snap.created_at);

    return t ? `${d} ${t}` : d;
}

const growthProgressionSummary = computed(() => {
    const list = analyzedSnapshotsChrono.value;

    if (list.length === 0) {
        return null;
    }

    const withHeight = list.filter(
        (s) => s.ai_max_height_cm !== null && s.ai_max_height_cm !== undefined,
    );
    const withCap = list.filter(
        (s) =>
            s.ai_max_cap_diameter_cm !== null &&
            s.ai_max_cap_diameter_cm !== undefined,
    );

    const firstHeight = withHeight[0]?.ai_max_height_cm ?? null;
    const latestHeight =
        withHeight.length > 0
            ? (withHeight[withHeight.length - 1].ai_max_height_cm ?? null)
            : null;
    const firstCap = withCap[0]?.ai_max_cap_diameter_cm ?? null;
    const latestCap =
        withCap.length > 0
            ? (withCap[withCap.length - 1].ai_max_cap_diameter_cm ?? null)
            : null;

    return {
        capturesCount: list.length,
        netHeightChange:
            withHeight.length >= 2 &&
            firstHeight !== null &&
            latestHeight !== null
                ? Math.round((latestHeight - firstHeight) * 10) / 10
                : null,
        netCapChange:
            withCap.length >= 2 && firstCap !== null && latestCap !== null
                ? Math.round((latestCap - firstCap) * 10) / 10
                : null,
        peakHeight:
            withHeight.length > 0
                ? Math.max(...withHeight.map((s) => s.ai_max_height_cm ?? 0))
                : null,
        peakCap:
            withCap.length > 0
                ? Math.max(
                      ...withCap.map((s) => s.ai_max_cap_diameter_cm ?? 0),
                  )
                : null,
    };
});

const aiGrowthChart = computed(() => {
    const list = analyzedSnapshotsChrono.value;

    return {
        options: <ApexOptions>{
            chart: {
                type: 'line' as const,
                height: 220,
                toolbar: { show: false },
                background: 'transparent',
            },
            colors: ['#10b981', '#f59e0b'],
            stroke: { curve: 'smooth', width: 2.5 },
            markers: {
                size: 4,
                strokeWidth: 0,
                hover: { size: 6 },
            },
            dataLabels: { enabled: false },
            legend: {
                position: 'top',
                horizontalAlign: 'right',
                labels: { colors: '#94a3b8' },
                fontSize: '11px',
            },
            xaxis: {
                categories: list.map((s) => formatShortCaptureLabel(s)),
                labels: {
                    style: { colors: '#94a3b8', fontSize: '10px' },
                    rotate: -20,
                },
                axisBorder: { show: false },
                axisTicks: { show: false },
            },
            yaxis: {
                min: 0,
                title: {
                    text: 'cm',
                    style: { color: '#94a3b8', fontSize: '10px' },
                },
                labels: {
                    style: { colors: '#94a3b8', fontSize: '10px' },
                    formatter: (val: number) => `${val.toFixed(1)}`,
                },
            },
            grid: { borderColor: '#1e293b', strokeDashArray: 4 },
            tooltip: {
                theme: 'dark',
                y: {
                    formatter: (val: number | null) =>
                        val !== null && val !== undefined
                            ? `${val.toFixed(1)} cm`
                            : '—',
                },
            },
        },
        series: [
            {
                name: 'Max Height (cm)',
                data: list.map((s) =>
                    s.ai_max_height_cm !== null &&
                    s.ai_max_height_cm !== undefined
                        ? s.ai_max_height_cm
                        : s.ai_growth_stage === 'none'
                          ? 0
                          : null,
                ),
            },
            {
                name: 'Max Cap (cm)',
                data: list.map((s) =>
                    s.ai_max_cap_diameter_cm !== null &&
                    s.ai_max_cap_diameter_cm !== undefined
                        ? s.ai_max_cap_diameter_cm
                        : s.ai_growth_stage === 'none'
                          ? 0
                          : null,
                ),
            },
        ],
    };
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
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-3">
                    <h2
                        class="flex items-center gap-2 text-base font-semibold text-foreground dark:text-white"
                    >
                        <FlaskConical class="h-4 w-4 text-emerald-400" />
                        Harvest Measurements
                    </h2>
                    <div
                        v-if="flushProgress.length > 0"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <span
                            v-for="fp in flushProgress"
                            :key="fp.flush_number"
                            class="inline-flex items-center overflow-hidden rounded-full border border-emerald-500/30 text-xs"
                        >
                            <span
                                class="bg-muted/70 px-2.5 py-0.5 font-medium text-muted-foreground dark:bg-slate-800/90 dark:text-slate-400"
                            >
                                Flush {{ fp.flush_number }}
                            </span>
                            <span
                                class="border-l border-emerald-500/25 bg-emerald-500/15 px-2.5 py-0.5 font-semibold text-emerald-700 dark:text-emerald-300"
                            >
                                {{ fp.bags_harvested }}
                                {{ fp.bags_harvested === 1 ? 'bag' : 'bags' }}
                                harvested
                            </span>
                        </span>
                    </div>
                </div>
                <button
                    v-if="userRole !== 'student'"
                    class="flex items-center gap-1.5 rounded-xl bg-emerald-600/20 px-3 py-1.5 text-xs font-semibold text-emerald-300 ring-1 ring-emerald-500/30 transition hover:bg-emerald-600/30"
                    @click="openAddMeasurementModal"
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
                                Flush
                            </th>
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Bags
                            </th>
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Avg Stem Length
                            </th>
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Avg Stem Width
                            </th>
                            <th
                                class="pr-4 pb-2.5 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase dark:text-slate-400"
                            >
                                Avg Cap Diameter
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
                                class="py-3 pr-4 whitespace-nowrap text-foreground/80 dark:text-slate-300"
                            >
                                {{ formatDate(m.observed_date) }}
                            </td>
                            <td class="py-3 pr-4 whitespace-nowrap">
                                <span
                                    class="inline-flex items-center rounded-md bg-emerald-500/10 px-2 py-0.5 text-xs font-semibold text-emerald-700 dark:text-emerald-300"
                                >
                                    F{{ m.flush_number || 1 }}
                                </span>
                            </td>
                            <td
                                class="py-3 pr-4 whitespace-nowrap text-foreground/80 dark:text-slate-300"
                            >
                                {{ m.bags_harvested ?? '—' }}
                            </td>
                            <td
                                class="py-3 pr-4 whitespace-nowrap text-foreground/80 dark:text-slate-300"
                            >
                                {{
                                    m.height_cm !== null
                                        ? `${m.height_cm} cm`
                                        : '—'
                                }}
                            </td>
                            <td
                                class="py-3 pr-4 whitespace-nowrap text-foreground/80 dark:text-slate-300"
                            >
                                {{
                                    m.width_cm !== null
                                        ? `${m.width_cm} cm`
                                        : '—'
                                }}
                            </td>
                            <td
                                class="py-3 pr-4 whitespace-nowrap text-foreground/80 dark:text-slate-300"
                            >
                                {{
                                    m.cap_diameter_cm !== null
                                        ? `${m.cap_diameter_cm} cm`
                                        : '—'
                                }}
                            </td>
                            <td
                                class="py-3 pr-4 text-foreground/80 dark:text-slate-300"
                            >
                                {{ m.fruiting_body_count ?? '—' }}
                            </td>
                            <td
                                class="py-3 pr-4 whitespace-nowrap text-foreground/80 dark:text-slate-300"
                            >
                                {{ m.user?.name ?? '—' }}
                            </td>
                            <td class="py-3 text-right whitespace-nowrap">
                                <div
                                    class="inline-flex items-center justify-end gap-1"
                                >
                                    <button
                                        type="button"
                                        title="View details"
                                        class="rounded-lg p-1.5 text-muted-foreground/80 transition hover:bg-blue-500/10 hover:text-blue-400 dark:text-slate-400"
                                        @click="openViewMeasurementModal(m)"
                                    >
                                        <Eye class="h-3.5 w-3.5" />
                                    </button>
                                    <button
                                        v-if="userRole !== 'student'"
                                        type="button"
                                        title="Edit measurement"
                                        class="rounded-lg p-1.5 text-muted-foreground/80 transition hover:bg-emerald-500/10 hover:text-emerald-400 dark:text-slate-400"
                                        @click="openEditMeasurementModal(m)"
                                    >
                                        <Pencil class="h-3.5 w-3.5" />
                                    </button>
                                    <button
                                        v-if="userRole !== 'student'"
                                        type="button"
                                        title="Delete measurement"
                                        class="rounded-lg p-1.5 text-muted-foreground/80 transition hover:bg-red-500/10 hover:text-red-400 dark:text-slate-500"
                                        @click="deleteMeasurement(m.id)"
                                    >
                                        <Trash2 class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Growth Progression -->
        <div
            v-if="analyzedSnapshotsChrono.length > 0"
            class="rounded-2xl border border-border/50 bg-card/50 p-5 backdrop-blur-sm dark:border-border dark:border-slate-700/50 dark:bg-card dark:bg-slate-800/50"
        >
            <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2
                        class="flex items-center gap-2 text-base font-semibold text-foreground dark:text-white"
                    >
                        <Sprout class="h-4 w-4 text-emerald-400" />
                        Growth Progression
                    </h2>
                    <p
                        class="mt-0.5 text-xs text-muted-foreground dark:text-slate-400"
                    >
                        Estimated mushroom height and cap size per capture.
                        Click a row to view the photo.
                    </p>
                </div>
                <div
                    v-if="growthProgressionSummary"
                    class="flex flex-wrap items-center gap-2 text-xs"
                >
                    <span
                        v-if="growthProgressionSummary.peakHeight !== null"
                        class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1 font-semibold text-emerald-700 dark:text-emerald-300"
                    >
                        Peak H: {{ growthProgressionSummary.peakHeight }} cm
                        <template
                            v-if="
                                formatGrowthDelta(
                                    growthProgressionSummary.netHeightChange,
                                )
                            "
                        >
                            ({{
                                formatGrowthDelta(
                                    growthProgressionSummary.netHeightChange,
                                )
                            }})
                        </template>
                    </span>
                    <span
                        v-if="growthProgressionSummary.peakCap !== null"
                        class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-2.5 py-1 font-semibold text-amber-700 dark:text-amber-300"
                    >
                        Peak Cap: {{ growthProgressionSummary.peakCap }} cm
                        <template
                            v-if="
                                formatGrowthDelta(
                                    growthProgressionSummary.netCapChange,
                                )
                            "
                        >
                            ({{
                                formatGrowthDelta(
                                    growthProgressionSummary.netCapChange,
                                )
                            }})
                        </template>
                    </span>
                </div>
            </div>

            <!-- Observed Growth Line Chart (shown once 2+ measured captures exist) -->
            <div
                v-if="analyzedSnapshotsChrono.length >= 2"
                class="mb-4 rounded-xl border border-border/40 bg-muted/20 p-3 dark:border-slate-700/40 dark:bg-slate-900/40"
            >
                <VueApexCharts
                    type="line"
                    height="220"
                    :options="aiGrowthChart.options"
                    :series="aiGrowthChart.series"
                />
            </div>

            <!-- Capture-by-Capture Table -->
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead>
                        <tr
                            class="border-b border-border/50 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase dark:border-slate-700/60 dark:text-slate-400"
                        >
                            <th class="py-2.5 pr-4">Capture</th>
                            <th class="py-2.5 pr-4">Max Height</th>
                            <th class="py-2.5 pr-4">Max Cap</th>
                            <th class="py-2.5 pr-4">Avg H / Cap</th>
                            <th class="py-2.5 text-right">Photo</th>
                        </tr>
                    </thead>
                    <tbody
                        class="divide-y divide-border/40 dark:divide-slate-700/40"
                    >
                        <tr
                            v-for="snap in analyzedSnapshotsChrono"
                            :key="`prog-${snap.id}`"
                            class="cursor-pointer transition hover:bg-muted/40 dark:hover:bg-slate-700/30"
                            @click="openLightbox(snap)"
                        >
                            <td class="py-2.5 pr-4 whitespace-nowrap">
                                <div
                                    class="font-medium text-foreground dark:text-white"
                                >
                                    {{ formatShortCaptureLabel(snap) }}
                                </div>
                                <div
                                    class="text-[10px] text-muted-foreground dark:text-slate-400"
                                >
                                    <template
                                        v-if="snap.ai_delta?.is_baseline"
                                    >
                                        Baseline
                                    </template>
                                    <template
                                        v-else-if="
                                            formatElapsedHours(
                                                snap.ai_delta
                                                    ?.hours_since_previous,
                                            )
                                        "
                                    >
                                        +{{
                                            formatElapsedHours(
                                                snap.ai_delta
                                                    ?.hours_since_previous,
                                            )
                                        }}
                                        from prev
                                    </template>
                                    <template
                                        v-else-if="
                                            snapshotNumberMap.has(snap.id)
                                        "
                                    >
                                        Snapshot
                                        {{ snapshotNumberMap.get(snap.id) }}
                                    </template>
                                </div>
                            </td>
                            <td class="py-2.5 pr-4 whitespace-nowrap">
                                <span
                                    class="font-semibold text-foreground dark:text-white"
                                >
                                    {{
                                        snap.ai_max_height_cm !== null &&
                                        snap.ai_max_height_cm !== undefined
                                            ? `${snap.ai_max_height_cm} cm`
                                            : '—'
                                    }}
                                </span>
                                <span
                                    v-if="
                                        formatGrowthDelta(
                                            snap.ai_delta?.max_height_cm,
                                        )
                                    "
                                    class="ml-1.5 font-semibold"
                                    :class="
                                        deltaToneClass(
                                            snap.ai_delta?.max_height_cm,
                                        )
                                    "
                                >
                                    ({{
                                        formatGrowthDelta(
                                            snap.ai_delta?.max_height_cm,
                                        )
                                    }})
                                </span>
                            </td>
                            <td class="py-2.5 pr-4 whitespace-nowrap">
                                <span
                                    class="font-semibold text-foreground dark:text-white"
                                >
                                    {{
                                        snap.ai_max_cap_diameter_cm !== null &&
                                        snap.ai_max_cap_diameter_cm !==
                                            undefined
                                            ? `${snap.ai_max_cap_diameter_cm} cm`
                                            : '—'
                                    }}
                                </span>
                                <span
                                    v-if="
                                        formatGrowthDelta(
                                            snap.ai_delta?.max_cap_diameter_cm,
                                        )
                                    "
                                    class="ml-1.5 font-semibold"
                                    :class="
                                        deltaToneClass(
                                            snap.ai_delta?.max_cap_diameter_cm,
                                        )
                                    "
                                >
                                    ({{
                                        formatGrowthDelta(
                                            snap.ai_delta?.max_cap_diameter_cm,
                                        )
                                    }})
                                </span>
                            </td>
                            <td
                                class="py-2.5 pr-4 whitespace-nowrap text-muted-foreground dark:text-slate-400"
                            >
                                {{
                                    snap.ai_avg_height_cm !== null &&
                                    snap.ai_avg_height_cm !== undefined
                                        ? `${snap.ai_avg_height_cm}`
                                        : '—'
                                }}
                                /
                                {{
                                    snap.ai_avg_cap_diameter_cm !== null &&
                                    snap.ai_avg_cap_diameter_cm !== undefined
                                        ? `${snap.ai_avg_cap_diameter_cm} cm`
                                        : '—'
                                }}
                            </td>
                            <td class="py-2.5 text-right whitespace-nowrap">
                                <span
                                    class="inline-flex items-center gap-1 rounded-lg bg-emerald-500/10 px-2 py-1 text-[11px] font-medium text-emerald-600 dark:text-emerald-400"
                                >
                                    <Eye class="h-3 w-3" />
                                    View
                                </span>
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
                                v-if="
                                    snap.ai_status === 'completed' &&
                                    (snap.ai_max_height_cm !== null ||
                                        snap.ai_max_cap_diameter_cm !== null)
                                "
                                class="pointer-events-none absolute right-1.5 bottom-1.5 left-1.5 flex flex-col gap-0.5 rounded-lg bg-black/70 px-2 py-1 text-[10px] leading-tight font-semibold text-white backdrop-blur-xs transition group-hover:opacity-0"
                            >
                                <div
                                    v-if="
                                        snap.ai_max_height_cm !== null &&
                                        snap.ai_max_height_cm !== undefined
                                    "
                                    class="flex items-center justify-between gap-1"
                                >
                                    <span class="text-emerald-300">
                                        H {{ snap.ai_max_height_cm }} cm
                                    </span>
                                    <span
                                        v-if="
                                            formatCompactDelta(
                                                snap.ai_delta?.max_height_cm,
                                            )
                                        "
                                        :class="
                                            deltaToneClass(
                                                snap.ai_delta?.max_height_cm,
                                                true,
                                            )
                                        "
                                    >
                                        {{
                                            formatCompactDelta(
                                                snap.ai_delta?.max_height_cm,
                                            )
                                        }}
                                    </span>
                                </div>
                                <div
                                    v-if="
                                        snap.ai_max_cap_diameter_cm !== null &&
                                        snap.ai_max_cap_diameter_cm !==
                                            undefined
                                    "
                                    class="flex items-center justify-between gap-1"
                                >
                                    <span class="text-amber-300">
                                        Cap {{ snap.ai_max_cap_diameter_cm }} cm
                                    </span>
                                    <span
                                        v-if="
                                            formatCompactDelta(
                                                snap.ai_delta
                                                    ?.max_cap_diameter_cm,
                                            )
                                        "
                                        :class="
                                            deltaToneClass(
                                                snap.ai_delta
                                                    ?.max_cap_diameter_cm,
                                                true,
                                            )
                                        "
                                    >
                                        {{
                                            formatCompactDelta(
                                                snap.ai_delta
                                                    ?.max_cap_diameter_cm,
                                            )
                                        }}
                                    </span>
                                </div>
                            </div>
                            <div
                                class="absolute inset-0 flex items-end bg-linear-to-t from-black/60 to-transparent opacity-0 transition group-hover:opacity-100"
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
                @click.self="closeMeasureModal"
            >
                <div
                    class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-border/50 bg-muted/30 shadow-2xl dark:border-border dark:border-slate-700/50 dark:bg-slate-900"
                >
                    <div
                        class="flex items-center justify-between border-b border-border/50 px-6 py-4 dark:border-border dark:border-slate-700/50"
                    >
                        <div>
                            <h2
                                class="text-lg font-semibold text-foreground dark:text-white"
                            >
                                {{
                                    editingMeasurementId !== null
                                        ? 'Edit Harvest Measurement'
                                        : 'Log Harvest Measurement'
                                }}
                            </h2>
                            <p
                                v-if="flushProgress.length > 0"
                                class="mt-0.5 text-xs text-muted-foreground dark:text-slate-400"
                            >
                                {{
                                    flushProgress
                                        .map(
                                            (fp) =>
                                                `Flush ${fp.flush_number}: ${fp.bags_harvested} ${fp.bags_harvested === 1 ? 'bag' : 'bags'} harvested`,
                                        )
                                        .join(' · ')
                                }}
                            </p>
                        </div>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-muted-foreground hover:bg-muted dark:bg-slate-700 dark:text-slate-400"
                            @click="closeMeasureModal"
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
                                    required
                                    class="w-full rounded-xl border border-border bg-card px-3 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                    style="color-scheme: dark"
                                />
                            </div>
                            <div>
                                <label
                                    class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                    >Flush #</label
                                >
                                <select
                                    v-model.number="measureForm.flush_number"
                                    class="w-full rounded-xl border border-border bg-card px-3 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                >
                                    <option
                                        v-for="num in flushOptions"
                                        :key="num"
                                        :value="num"
                                    >
                                        Flush {{ num }}
                                    </option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label
                                    class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                    >Bags Harvested</label
                                >
                                <input
                                    v-model="measureForm.bags_harvested"
                                    type="number"
                                    min="1"
                                    placeholder="0"
                                    class="w-full rounded-xl border border-border bg-card px-3 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                />
                            </div>
                            <div>
                                <label
                                    class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                    >Fruiting Bodies</label
                                >
                                <input
                                    v-model="measureForm.fruiting_body_count"
                                    type="number"
                                    min="0"
                                    placeholder="0"
                                    class="w-full rounded-xl border border-border bg-card px-3 py-2.5 text-sm text-foreground focus:border-emerald-500 focus:outline-none dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                />
                            </div>
                        </div>
                        <HarvestPinCalculator
                            :key="editingMeasurementId ?? 'new'"
                            :fruiting-body-count="
                                measureForm.fruiting_body_count
                            "
                            :initial-pins="measureForm.pin_measurements"
                            @update:averages="
                                (avgs) => {
                                    measureForm.height_cm = avgs.height_cm;
                                    measureForm.width_cm = avgs.width_cm;
                                    measureForm.cap_diameter_cm =
                                        avgs.cap_diameter_cm;
                                }
                            "
                            @update:pins="
                                (pins) => {
                                    measureForm.pin_measurements = pins;
                                }
                            "
                            @apply-count="
                                (count) => {
                                    measureForm.fruiting_body_count = count;
                                }
                            "
                        />
                        <div>
                            <div
                                class="grid grid-cols-1 items-end gap-4 sm:grid-cols-3"
                            >
                                <div>
                                    <label
                                        class="mb-1.5 block text-sm font-medium text-foreground/80 dark:text-slate-300"
                                        >Avg Stem Length (cm)</label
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
                                        >Avg Stem Width (cm)</label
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
                                        >Avg Cap Diameter (cm)</label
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
                            <p
                                class="mt-1.5 text-[11px] text-muted-foreground dark:text-slate-400"
                            >
                                Stem: base to cap &amp; mid-stem thickness ·
                                Cap: widest side-to-side span (avg of 3–5 mature
                                caps).
                            </p>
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
                                @click="closeMeasureModal"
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
                                {{
                                    savingMeasure
                                        ? 'Saving...'
                                        : editingMeasurementId !== null
                                          ? 'Save Changes'
                                          : 'Save'
                                }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Transition>
    </Teleport>

    <!-- View Measurement Details Modal -->
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-200"
            enter-from-class="opacity-0"
            leave-active-class="transition duration-150"
            leave-to-class="opacity-0"
        >
            <div
                v-if="viewingMeasurement"
                class="fixed inset-0 z-50 flex items-center justify-center p-4"
                style="background: rgba(0, 0, 0, 0.7)"
                @click.self="viewingMeasurement = null"
            >
                <div
                    class="flex max-h-[90vh] w-full max-w-xl flex-col overflow-hidden rounded-2xl border border-border/50 bg-card shadow-2xl dark:border-slate-700/50 dark:bg-slate-900"
                >
                    <div
                        class="flex items-center justify-between border-b border-border/50 px-6 py-4 dark:border-slate-700/50"
                    >
                        <div>
                            <div class="flex items-center gap-2">
                                <h2
                                    class="text-base font-semibold text-foreground dark:text-white"
                                >
                                    Harvest Measurement Details
                                </h2>
                                <span
                                    class="inline-flex items-center rounded-md bg-emerald-500/15 px-2 py-0.5 text-xs font-semibold text-emerald-700 dark:text-emerald-300"
                                >
                                    Flush
                                    {{ viewingMeasurement.flush_number || 1 }}
                                </span>
                            </div>
                            <p
                                class="mt-0.5 text-xs text-muted-foreground dark:text-slate-400"
                            >
                                {{
                                    formatDate(viewingMeasurement.observed_date)
                                }}
                                &bull; Recorded by
                                {{ viewingMeasurement.user?.name ?? '—' }}
                            </p>
                        </div>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-muted-foreground hover:bg-muted dark:bg-slate-800 dark:text-slate-400"
                            @click="viewingMeasurement = null"
                        >
                            <X class="h-4 w-4" />
                        </button>
                    </div>

                    <div class="flex-1 space-y-5 overflow-y-auto p-6">
                        <!-- Summary metrics -->
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                            <div
                                class="rounded-xl border border-border/50 bg-muted/20 p-3 dark:border-slate-700/50 dark:bg-slate-800/50"
                            >
                                <p
                                    class="text-[11px] font-medium text-muted-foreground"
                                >
                                    Bags Harvested
                                </p>
                                <p
                                    class="mt-1 font-mono text-lg font-semibold text-foreground dark:text-white"
                                >
                                    {{
                                        viewingMeasurement.bags_harvested ?? '—'
                                    }}
                                </p>
                            </div>
                            <div
                                class="rounded-xl border border-border/50 bg-muted/20 p-3 dark:border-slate-700/50 dark:bg-slate-800/50"
                            >
                                <p
                                    class="text-[11px] font-medium text-muted-foreground"
                                >
                                    Fruiting Bodies
                                </p>
                                <p
                                    class="mt-1 font-mono text-lg font-semibold text-foreground dark:text-white"
                                >
                                    {{
                                        viewingMeasurement.fruiting_body_count ??
                                        '—'
                                    }}
                                </p>
                            </div>
                            <div
                                class="rounded-xl border border-border/50 bg-muted/20 p-3 dark:border-slate-700/50 dark:bg-slate-800/50"
                            >
                                <p
                                    class="text-[11px] font-medium text-muted-foreground"
                                >
                                    Avg Stem Length
                                </p>
                                <p
                                    class="mt-1 font-mono text-lg font-semibold text-foreground dark:text-white"
                                >
                                    {{
                                        viewingMeasurement.height_cm !== null
                                            ? `${viewingMeasurement.height_cm} cm`
                                            : '—'
                                    }}
                                </p>
                            </div>
                            <div
                                class="rounded-xl border border-border/50 bg-muted/20 p-3 dark:border-slate-700/50 dark:bg-slate-800/50"
                            >
                                <p
                                    class="text-[11px] font-medium text-muted-foreground"
                                >
                                    Avg Stem Width
                                </p>
                                <p
                                    class="mt-1 font-mono text-lg font-semibold text-foreground dark:text-white"
                                >
                                    {{
                                        viewingMeasurement.width_cm !== null
                                            ? `${viewingMeasurement.width_cm} cm`
                                            : '—'
                                    }}
                                </p>
                            </div>
                            <div
                                class="rounded-xl border border-border/50 bg-muted/20 p-3 dark:border-slate-700/50 dark:bg-slate-800/50"
                            >
                                <p
                                    class="text-[11px] font-medium text-muted-foreground"
                                >
                                    Avg Cap Diameter
                                </p>
                                <p
                                    class="mt-1 font-mono text-lg font-semibold text-foreground dark:text-white"
                                >
                                    {{
                                        viewingMeasurement.cap_diameter_cm !==
                                        null
                                            ? `${viewingMeasurement.cap_diameter_cm} cm`
                                            : '—'
                                    }}
                                </p>
                            </div>
                        </div>

                        <!-- Notes -->
                        <div
                            class="rounded-xl border border-border/50 bg-muted/20 p-3.5 dark:border-slate-700/50 dark:bg-slate-800/40"
                        >
                            <p
                                class="text-[11px] font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                Notes
                            </p>
                            <p
                                v-if="viewingMeasurement.notes"
                                class="mt-1 text-sm whitespace-pre-wrap text-foreground/90 dark:text-slate-200"
                            >
                                {{ viewingMeasurement.notes }}
                            </p>
                            <p
                                v-else
                                class="mt-1 text-xs text-muted-foreground/70 italic"
                            >
                                No notes recorded for this harvest.
                            </p>
                        </div>

                        <!-- Individual Pin Measurements -->
                        <div
                            v-if="
                                viewingMeasurement.pin_measurements &&
                                viewingMeasurement.pin_measurements.length > 0
                            "
                            class="space-y-2.5"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <h3
                                    class="text-xs font-semibold tracking-wider text-foreground uppercase dark:text-white"
                                >
                                    Individual Pin Measurements ({{
                                        viewingMeasurement.pin_measurements
                                            .length
                                    }})
                                </h3>
                            </div>

                            <div
                                v-if="viewingPinMaxes"
                                class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs"
                            >
                                <span
                                    v-if="viewingPinMaxes.maxHeight !== null"
                                    class="text-emerald-700 dark:text-emerald-300"
                                >
                                    Longest Stem:
                                    <strong class="font-mono"
                                        >{{
                                            viewingPinMaxes.maxHeight
                                        }}
                                        cm</strong
                                    >
                                    (Pin #{{ viewingPinMaxes.maxHeightPin }})
                                </span>
                                <span
                                    v-if="viewingPinMaxes.maxWidth !== null"
                                    class="text-cyan-700 dark:text-cyan-300"
                                >
                                    Widest Stem:
                                    <strong class="font-mono"
                                        >{{
                                            viewingPinMaxes.maxWidth
                                        }}
                                        cm</strong
                                    >
                                    (Pin #{{ viewingPinMaxes.maxWidthPin }})
                                </span>
                                <span
                                    v-if="viewingPinMaxes.maxCap !== null"
                                    class="text-amber-700 dark:text-amber-300"
                                >
                                    Largest Cap:
                                    <strong class="font-mono"
                                        >{{
                                            viewingPinMaxes.maxCap
                                        }}
                                        cm</strong
                                    >
                                    (Pin #{{ viewingPinMaxes.maxCapPin }})
                                </span>
                            </div>

                            <div
                                class="max-h-72 overflow-y-auto rounded-xl border border-border/50 bg-muted/10 [scrollbar-width:none] dark:border-slate-700/50 dark:bg-slate-800/40 [&::-webkit-scrollbar]:hidden"
                            >
                                <table class="w-full text-xs">
                                    <thead
                                        class="sticky top-0 bg-muted/95 backdrop-blur-sm dark:bg-slate-800"
                                    >
                                        <tr
                                            class="border-b border-border/50 text-left text-[11px] text-muted-foreground dark:border-slate-700/50"
                                        >
                                            <th class="px-3 py-2">Pin</th>
                                            <th class="px-3 py-2">
                                                Stem Length
                                            </th>
                                            <th class="px-3 py-2">
                                                Stem Width
                                            </th>
                                            <th class="px-3 py-2">
                                                Cap Diameter
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody
                                        class="divide-y divide-border/30 dark:divide-slate-700/30"
                                    >
                                        <tr
                                            v-for="(
                                                pin, pinIdx
                                            ) in viewingMeasurement.pin_measurements"
                                            :key="pinIdx"
                                        >
                                            <td
                                                class="px-3 py-2 font-mono text-muted-foreground"
                                            >
                                                #{{ pinIdx + 1 }}
                                            </td>
                                            <td
                                                class="px-3 py-2 font-mono"
                                                :class="
                                                    pin.height_cm !== null &&
                                                    pin.height_cm ===
                                                        viewingPinMaxes?.maxHeight
                                                        ? 'font-semibold text-emerald-600 dark:text-emerald-400'
                                                        : 'text-foreground/80 dark:text-slate-300'
                                                "
                                            >
                                                {{
                                                    pin.height_cm !== null
                                                        ? `${pin.height_cm} cm`
                                                        : '—'
                                                }}
                                                <span
                                                    v-if="
                                                        pin.height_cm !==
                                                            null &&
                                                        pin.height_cm ===
                                                            viewingPinMaxes?.maxHeight
                                                    "
                                                    class="ml-1 rounded bg-emerald-500/15 px-1 py-0.5 text-[10px]"
                                                    >Longest</span
                                                >
                                            </td>
                                            <td
                                                class="px-3 py-2 font-mono"
                                                :class="
                                                    pin.width_cm !== null &&
                                                    pin.width_cm ===
                                                        viewingPinMaxes?.maxWidth
                                                        ? 'font-semibold text-cyan-600 dark:text-cyan-400'
                                                        : 'text-foreground/80 dark:text-slate-300'
                                                "
                                            >
                                                {{
                                                    pin.width_cm !== null
                                                        ? `${pin.width_cm} cm`
                                                        : '—'
                                                }}
                                                <span
                                                    v-if="
                                                        pin.width_cm !== null &&
                                                        pin.width_cm ===
                                                            viewingPinMaxes?.maxWidth
                                                    "
                                                    class="ml-1 rounded bg-cyan-500/15 px-1 py-0.5 text-[10px]"
                                                    >Widest</span
                                                >
                                            </td>
                                            <td
                                                class="px-3 py-2 font-mono"
                                                :class="
                                                    pin.cap_diameter_cm !==
                                                        null &&
                                                    pin.cap_diameter_cm ===
                                                        viewingPinMaxes?.maxCap
                                                        ? 'font-semibold text-amber-600 dark:text-amber-400'
                                                        : 'text-foreground/80 dark:text-slate-300'
                                                "
                                            >
                                                {{
                                                    pin.cap_diameter_cm !== null
                                                        ? `${pin.cap_diameter_cm} cm`
                                                        : '—'
                                                }}
                                                <span
                                                    v-if="
                                                        pin.cap_diameter_cm !==
                                                            null &&
                                                        pin.cap_diameter_cm ===
                                                            viewingPinMaxes?.maxCap
                                                    "
                                                    class="ml-1 rounded bg-amber-500/15 px-1 py-0.5 text-[10px]"
                                                    >Largest</span
                                                >
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div
                        class="flex items-center justify-end gap-2 border-t border-border/50 px-6 py-3.5 dark:border-slate-700/50"
                    >
                        <button
                            type="button"
                            class="rounded-xl border border-border px-4 py-2 text-sm text-foreground/80 hover:bg-muted dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300"
                            @click="viewingMeasurement = null"
                        >
                            Close
                        </button>
                        <button
                            v-if="userRole !== 'student'"
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-500"
                            @click="editFromViewModal"
                        >
                            <Pencil class="h-3.5 w-3.5" />
                            Edit
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>

    <!-- Lightbox -->
    <SnapshotLightbox
        :snapshot="lightboxSnap"
        :index="lightboxIdx"
        :total="orderedSnapshots.length"
        :snapshot-number="
            lightboxSnap ? snapshotNumberMap.get(lightboxSnap.id) : undefined
        "
        :formatted-date="
            lightboxSnap ? formatDate(lightboxSnap.captured_date ?? null) : ''
        "
        :formatted-time="
            lightboxSnap?.created_at
                ? formatTime(lightboxSnap.created_at)
                : null
        "
        @close="lightboxSnap = null"
        @prev="lightboxPrev"
        @next="lightboxNext"
    />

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
