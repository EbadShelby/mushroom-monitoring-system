<script setup lang="ts">
import { ChevronLeft, ChevronRight, Loader2, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    deltaToneClass,
    formatElapsedHours,
    formatGrowthDelta,
} from '@/lib/growthStage';
import type { CameraSnapshot } from '@/types';

const props = withDefaults(
    defineProps<{
        snapshot: CameraSnapshot | null;
        index: number;
        total: number;
        snapshotNumber?: number;
        sourceBadge?: { label: string; classes: string } | null;
        formattedDate?: string;
        formattedTime?: string | null;
    }>(),
    {
        snapshotNumber: undefined,
        sourceBadge: null,
        formattedDate: '',
        formattedTime: null,
    },
);

const emit = defineEmits<{
    close: [];
    prev: [];
    next: [];
}>();

const viewMode = ref<'annotated' | 'original'>('annotated');

const hasMeasurements = computed(
    () =>
        props.snapshot?.ai_status === 'completed' &&
        ((props.snapshot.ai_max_height_cm !== null &&
            props.snapshot.ai_max_height_cm !== undefined) ||
            (props.snapshot.ai_max_cap_diameter_cm !== null &&
                props.snapshot.ai_max_cap_diameter_cm !== undefined)),
);

const hasAnnotated = computed(
    () => Boolean(props.snapshot?.ai_annotated_path) && hasMeasurements.value,
);

watch(
    () => [props.snapshot?.id, props.snapshot?.ai_annotated_path],
    () => {
        viewMode.value = hasAnnotated.value ? 'annotated' : 'original';
    },
    { immediate: true },
);

const hasDistinctCapBoxes = computed(() =>
    (props.snapshot?.ai_detections ?? []).some(
        (d) => JSON.stringify(d.cap_box) !== JSON.stringify(d.body_box),
    ),
);

const imageSrc = computed(() => {
    if (!props.snapshot) {
        return '';
    }

    if (
        viewMode.value === 'annotated' &&
        hasAnnotated.value &&
        props.snapshot.ai_annotated_path
    ) {
        const cacheBust = props.snapshot.ai_analyzed_at
            ? `?v=${encodeURIComponent(props.snapshot.ai_analyzed_at)}`
            : '';

        return `/storage/${props.snapshot.ai_annotated_path}${cacheBust}`;
    }

    return `/storage/${props.snapshot.file_path}`;
});
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-200"
            enter-from-class="opacity-0"
            leave-active-class="transition duration-150"
            leave-to-class="opacity-0"
        >
            <div
                v-if="snapshot"
                class="fixed inset-0 z-50 flex items-center justify-center bg-black/92 p-3 sm:p-6"
                @click="emit('close')"
            >
                <button
                    type="button"
                    aria-label="Close lightbox"
                    class="absolute top-4 right-4 z-10 rounded-full bg-card p-2 text-foreground backdrop-blur-sm transition hover:bg-muted dark:bg-slate-800/80 dark:text-white"
                    @click="emit('close')"
                >
                    <X class="h-5 w-5" />
                </button>

                <button
                    v-if="total > 1"
                    type="button"
                    aria-label="Previous photo"
                    class="absolute left-2 z-10 rounded-full bg-card p-2 text-foreground transition hover:bg-muted disabled:opacity-30 sm:left-4 dark:bg-slate-800/80 dark:text-white"
                    :disabled="index <= 0"
                    @click.stop="emit('prev')"
                >
                    <ChevronLeft class="h-5 w-5" />
                </button>

                <div
                    class="flex max-h-[94vh] w-full max-w-4xl flex-col items-center gap-3 overflow-y-auto px-2 py-2"
                    @click.stop
                >
                    <!-- View Toggle (only when boxes exist) -->
                    <div
                        v-if="hasAnnotated"
                        class="inline-flex rounded-xl border border-white/15 bg-slate-900/90 p-1 text-xs font-medium"
                    >
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1.5 transition"
                            :class="
                                viewMode === 'annotated'
                                    ? 'bg-emerald-600 text-white shadow-sm'
                                    : 'text-slate-300 hover:text-white'
                            "
                            @click="viewMode = 'annotated'"
                        >
                            Measured
                        </button>
                        <button
                            type="button"
                            class="rounded-lg px-3 py-1.5 transition"
                            :class="
                                viewMode === 'original'
                                    ? 'bg-slate-700 text-white shadow-sm'
                                    : 'text-slate-300 hover:text-white'
                            "
                            @click="viewMode = 'original'"
                        >
                            Original
                        </button>
                    </div>

                    <!-- Photo -->
                    <img
                        :src="imageSrc"
                        :alt="snapshot.file_name"
                        class="max-h-[60vh] max-w-full rounded-2xl object-contain shadow-2xl ring-1 ring-white/10"
                    />

                    <!-- Metadata Header -->
                    <div class="text-center">
                        <p class="text-sm font-semibold text-white">
                            {{ formattedDate }}
                            <span v-if="formattedTime">
                                &bull; {{ formattedTime }}
                            </span>
                        </p>
                        <div
                            class="mt-1 flex flex-wrap items-center justify-center gap-2 text-xs text-slate-300"
                        >
                            <span v-if="snapshotNumber !== undefined">
                                Snapshot {{ snapshotNumber }}
                            </span>
                            <span
                                v-if="sourceBadge"
                                class="rounded-md px-1.5 py-0.5 text-[10px] font-semibold"
                                :class="sourceBadge.classes"
                            >
                                {{ sourceBadge.label }}
                            </span>
                            <span v-if="total > 1" class="text-slate-400">
                                {{ index + 1 }} / {{ total }}
                            </span>
                        </div>
                        <p
                            v-if="snapshot.notes"
                            class="mt-1 text-xs text-slate-300"
                        >
                            {{ snapshot.notes }}
                        </p>
                    </div>

                    <!-- Minimal Measurement Summary (only when mushrooms were measured) -->
                    <div
                        v-if="hasMeasurements"
                        class="w-full max-w-2xl rounded-2xl border border-white/10 bg-slate-900/90 p-3.5 text-left text-slate-100 shadow-xl"
                    >
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                            <div
                                class="rounded-xl border border-white/10 bg-slate-800/70 px-3 py-2"
                            >
                                <p class="text-[10px] text-slate-400 uppercase">
                                    Max Height
                                </p>
                                <div class="flex items-baseline gap-1.5">
                                    <p
                                        class="text-base font-bold text-emerald-400"
                                    >
                                        {{
                                            snapshot.ai_max_height_cm !==
                                                null &&
                                            snapshot.ai_max_height_cm !==
                                                undefined
                                                ? `${snapshot.ai_max_height_cm} cm`
                                                : '—'
                                        }}
                                    </p>
                                    <span
                                        v-if="
                                            formatGrowthDelta(
                                                snapshot.ai_delta
                                                    ?.max_height_cm,
                                            )
                                        "
                                        class="text-[11px] font-semibold"
                                        :class="
                                            deltaToneClass(
                                                snapshot.ai_delta
                                                    ?.max_height_cm,
                                                true,
                                            )
                                        "
                                    >
                                        {{
                                            formatGrowthDelta(
                                                snapshot.ai_delta
                                                    ?.max_height_cm,
                                            )
                                        }}
                                    </span>
                                </div>
                            </div>
                            <div
                                class="rounded-xl border border-white/10 bg-slate-800/70 px-3 py-2"
                            >
                                <p class="text-[10px] text-slate-400 uppercase">
                                    Max Cap
                                </p>
                                <div class="flex items-baseline gap-1.5">
                                    <p
                                        class="text-base font-bold text-amber-300"
                                    >
                                        {{
                                            snapshot.ai_max_cap_diameter_cm !==
                                                null &&
                                            snapshot.ai_max_cap_diameter_cm !==
                                                undefined
                                                ? `${snapshot.ai_max_cap_diameter_cm} cm`
                                                : '—'
                                        }}
                                    </p>
                                    <span
                                        v-if="
                                            formatGrowthDelta(
                                                snapshot.ai_delta
                                                    ?.max_cap_diameter_cm,
                                            )
                                        "
                                        class="text-[11px] font-semibold"
                                        :class="
                                            deltaToneClass(
                                                snapshot.ai_delta
                                                    ?.max_cap_diameter_cm,
                                                true,
                                            )
                                        "
                                    >
                                        {{
                                            formatGrowthDelta(
                                                snapshot.ai_delta
                                                    ?.max_cap_diameter_cm,
                                            )
                                        }}
                                    </span>
                                </div>
                            </div>
                            <div
                                class="rounded-xl border border-white/10 bg-slate-800/70 px-3 py-2"
                            >
                                <p class="text-[10px] text-slate-400 uppercase">
                                    Avg Height
                                </p>
                                <p class="text-base font-bold text-emerald-300">
                                    {{
                                        snapshot.ai_avg_height_cm !== null &&
                                        snapshot.ai_avg_height_cm !== undefined
                                            ? `${snapshot.ai_avg_height_cm} cm`
                                            : '—'
                                    }}
                                </p>
                            </div>
                            <div
                                class="rounded-xl border border-white/10 bg-slate-800/70 px-3 py-2"
                            >
                                <p class="text-[10px] text-slate-400 uppercase">
                                    Avg Cap
                                </p>
                                <p class="text-base font-bold text-amber-400">
                                    {{
                                        snapshot.ai_avg_cap_diameter_cm !==
                                            null &&
                                        snapshot.ai_avg_cap_diameter_cm !==
                                            undefined
                                            ? `${snapshot.ai_avg_cap_diameter_cm} cm`
                                            : '—'
                                    }}
                                </p>
                            </div>
                        </div>

                        <!-- Numbered Measurements (no descriptive text labels) -->
                        <div
                            v-if="
                                snapshot.ai_detections &&
                                snapshot.ai_detections.length > 0
                            "
                            class="mt-2.5 flex flex-wrap gap-1.5"
                        >
                            <span
                                v-for="(det, i) in snapshot.ai_detections"
                                :key="i"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-white/10 bg-slate-800/80 px-2.5 py-1 text-[11px] text-slate-200"
                            >
                                <span class="font-semibold text-white"
                                    >#{{ i + 1 }}</span
                                >
                                <span class="text-emerald-400"
                                    >H: {{ det.height_cm }} cm</span
                                >
                                <span class="text-slate-500">·</span>
                                <span class="text-amber-400"
                                    >Cap: {{ det.cap_diameter_cm }} cm</span
                                >
                            </span>
                        </div>

                        <div
                            class="mt-2.5 flex flex-wrap items-center justify-between gap-2 border-t border-white/10 pt-2 text-[10px] text-slate-400"
                        >
                            <div class="flex items-center gap-3">
                                <span class="inline-flex items-center gap-1">
                                    <span
                                        class="h-2 w-2 rounded-xs bg-emerald-500"
                                    />
                                    {{
                                        hasDistinctCapBoxes
                                            ? 'Height'
                                            : 'Measured box (H × Cap)'
                                    }}
                                </span>
                                <span
                                    v-if="hasDistinctCapBoxes"
                                    class="inline-flex items-center gap-1"
                                >
                                    <span
                                        class="h-2 w-2 rounded-xs bg-amber-500"
                                    />
                                    Cap
                                </span>
                            </div>
                            <span v-if="snapshot.ai_delta">
                                <template v-if="snapshot.ai_delta.is_baseline">
                                    Baseline capture
                                </template>
                                <template
                                    v-else-if="
                                        formatElapsedHours(
                                            snapshot.ai_delta
                                                .hours_since_previous,
                                        )
                                    "
                                >
                                    Change vs
                                    {{
                                        formatElapsedHours(
                                            snapshot.ai_delta
                                                .hours_since_previous,
                                        )
                                    }}
                                    earlier
                                </template>
                                <template v-else>
                                    Change vs previous capture
                                </template>
                            </span>
                        </div>
                    </div>

                    <!-- Pending Status -->
                    <div
                        v-else-if="snapshot.ai_status === 'pending'"
                        class="inline-flex items-center gap-2 rounded-xl border border-sky-500/30 bg-sky-500/15 px-3.5 py-2 text-xs text-sky-200"
                    >
                        <Loader2 class="h-3.5 w-3.5 animate-spin" />
                        Measuring snapshot...
                    </div>
                </div>

                <button
                    v-if="total > 1"
                    type="button"
                    aria-label="Next photo"
                    class="absolute right-2 z-10 rounded-full bg-card p-2 text-foreground transition hover:bg-muted disabled:opacity-30 sm:right-4 dark:bg-slate-800/80 dark:text-white"
                    :disabled="index >= total - 1"
                    @click.stop="emit('next')"
                >
                    <ChevronRight class="h-5 w-5" />
                </button>
            </div>
        </Transition>
    </Teleport>
</template>
