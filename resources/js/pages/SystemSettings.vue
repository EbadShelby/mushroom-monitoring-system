<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import {
    Sliders,
    MessageSquare,
    Sun,
    ShieldX,
    Droplets,
} from '@lucide/vue';
import axios from 'axios';
import { ref, computed } from 'vue';
import { toast } from 'vue-sonner';
import type { SystemSettings as SystemSettingsType } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Settings', href: '/settings' }],
    },
});

const props = defineProps<{
    settings?: SystemSettingsType;
    thresholdDefaults?: Record<string, number>;
    activeSmsUsers?: {
        id: number;
        name: string;
        role: string;
        contact_number: string;
    }[];
}>();

const page = usePage();
const userRole = computed(
    () => (page.props.auth as any)?.user?.role ?? 'student',
);
const isAdmin = computed(() => userRole.value === 'admin');

// Tabs
type Tab = 'thresholds' | 'sms';
const activeTab = ref<Tab>('thresholds');

const tabs: { id: Tab; label: string; icon: unknown }[] = [
    { id: 'thresholds', label: 'Thresholds & Automation', icon: Sliders },
    { id: 'sms', label: 'SMS Recipients', icon: MessageSquare },
];

// ---------- Settings Form ----------
const THRESHOLD_KEYS: (keyof SystemSettingsType)[] = [
    'threshold_temp_min',
    'threshold_temp_max',
    'threshold_humidity_low',
    'threshold_humidity_high',
    'threshold_co2_max',
    'threshold_light_min',
    'threshold_light_max',
    'threshold_soil_warning',
    'threshold_soil_critical',
    'humidifier_on_at',
    'humidifier_off_at',
];

const savedSettings = ref<SystemSettingsType>({ ...props.settings });
const settingsForm = ref<SystemSettingsType>({ ...props.settings });
const savingSettings = ref(false);

function thresholdPlaceholder(key: keyof SystemSettingsType): string {
    const current = savedSettings.value?.[key];
    const fallback = props.thresholdDefaults?.[key as string];

    if (current !== undefined && current !== null && current !== '') {
        return String(current);
    }

    return fallback !== undefined ? String(fallback) : '';
}

function buildThresholdPayload(): Record<string, string | null> {
    const payload: Record<string, string | null> = {};

    for (const key of THRESHOLD_KEYS) {
        const raw = settingsForm.value[key];
        payload[key] =
            raw !== undefined && raw !== null && String(raw).trim() !== ''
                ? String(raw).trim()
                : null;
    }

    if (settingsForm.value.led_on_hour !== undefined) {
        payload.led_on_hour = String(settingsForm.value.led_on_hour);
    }

    if (settingsForm.value.led_off_hour !== undefined) {
        payload.led_off_hour = String(settingsForm.value.led_off_hour);
    }

    return payload;
}

async function saveThresholds() {
    savingSettings.value = true;

    try {
        const payload = buildThresholdPayload();
        await axios.put('/api/settings', payload);

        for (const [k, v] of Object.entries(payload)) {
            if (v === null) {
                delete (savedSettings.value as Record<string, unknown>)[k];
                (settingsForm.value as Record<string, unknown>)[k] = '';
            } else {
                (savedSettings.value as Record<string, unknown>)[k] = v;
            }
        }

        toast.success('Settings saved.');
    } catch (e: any) {
        toast.error(e.response?.data?.message || 'Failed to save settings.');
    } finally {
        savingSettings.value = false;
    }
}

async function resetThresholdDefaults() {
    for (const key of THRESHOLD_KEYS) {
        (settingsForm.value as Record<string, unknown>)[key] = '';
    }

    settingsForm.value.led_on_hour = '6';
    settingsForm.value.led_off_hour = '18';

    await saveThresholds();
}

async function saveSmsRecipients() {
    savingSettings.value = true;

    try {
        const value = settingsForm.value.sms_recipients ?? '';
        await axios.put('/api/settings', { sms_recipients: value });
        savedSettings.value.sms_recipients = value;
        toast.success('SMS recipients saved.');
    } catch (e: any) {
        toast.error(
            e.response?.data?.message || 'Failed to save SMS recipients.',
        );
    } finally {
        savingSettings.value = false;
    }
}

function inputClass() {
    return 'w-full rounded-lg border border-border/50 bg-background/50 px-3 py-2 text-sm text-foreground focus:outline-none focus:ring-2 focus:ring-primary/50';
}

function formatHour(hour: number | string | undefined | null): string {
    const h = Number(hour ?? 0);

    if (isNaN(h)) {
        return '12:00 AM';
    }

    const period = h >= 12 ? 'PM' : 'AM';
    const displayHour = h % 12 === 0 ? 12 : h % 12;

    return `${displayHour}:00 ${period}`;
}
</script>

<template>
    <Head title="Settings" />

    <div
        class="relative flex h-full min-h-[calc(100vh-(--spacing(16)))] flex-1 flex-col bg-linear-to-br from-primary/5 via-background to-secondary/10"
    >
        <div
            class="z-10 mx-auto flex h-full w-full max-w-7xl flex-1 flex-col space-y-8 p-4 md:p-8 md:pt-6"
        >
            <!-- Access Denied -->
            <div
                v-if="!isAdmin"
                class="flex flex-col items-center justify-center py-24 text-center"
            >
                <ShieldX class="mb-4 h-16 w-16 text-destructive opacity-50" />
                <h2 class="text-2xl font-bold text-foreground">
                    Access Denied
                </h2>
                <p class="mt-2 text-muted-foreground">
                    This page is restricted to administrators only.
                </p>
            </div>

            <template v-else>
                <!-- Header -->
                <div>
                    <h1
                        class="bg-linear-to-r from-foreground to-foreground/70 bg-clip-text text-3xl font-bold tracking-tight text-transparent"
                    >
                        System Settings
                    </h1>
                    <p class="mt-1 text-muted-foreground">
                        Manage thresholds, automation, and SMS alert recipients.
                    </p>
                </div>

                <!-- Tabs -->
                <div
                    class="flex flex-wrap gap-2 rounded-2xl border border-border/50 bg-card/60 p-2 backdrop-blur-md"
                >
                    <button
                        v-for="tab in tabs"
                        :key="tab.id"
                        :id="`tab-${tab.id}`"
                        @click="activeTab = tab.id"
                        class="flex items-center gap-2 rounded-xl px-3 py-1.5 text-xs font-medium transition-all sm:px-4 sm:py-2 sm:text-sm"
                        :class="
                            activeTab === tab.id
                                ? 'bg-primary text-primary-foreground shadow-md'
                                : 'text-muted-foreground hover:bg-muted/50 hover:text-foreground'
                        "
                    >
                        <component :is="tab.icon" class="h-4 w-4" />
                        {{ tab.label }}
                    </button>
                </div>

                <!-- ======= SENSOR THRESHOLDS TAB ======= -->
                <form
                    v-if="activeTab === 'thresholds'"
                    class="space-y-6"
                    @submit.prevent="saveThresholds"
                >
                    <!-- Environmental Thresholds -->
                    <div
                        class="rounded-2xl border border-border/50 bg-card/60 p-6 shadow-sm backdrop-blur-md"
                    >
                        <div class="mb-6 flex items-center gap-3">
                            <div
                                class="rounded-lg bg-primary/10 p-2 text-primary shadow-inner"
                            >
                                <Sliders class="h-4 w-4" />
                            </div>
                            <div>
                                <h2 class="font-semibold text-foreground">
                                    ENVIRONMENTAL THRESHOLDS
                                </h2>
                                <p class="text-xs text-muted-foreground">
                                    Target bounds used across the Dashboard,
                                    Cycle breach counts, PDF reports, and SMS
                                    alerts
                                </p>
                            </div>
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <div class="space-y-1">
                                <label
                                    for="threshold-temp-min"
                                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                    >Temp Min (°C)</label
                                >
                                <input
                                    id="threshold-temp-min"
                                    v-model="settingsForm.threshold_temp_min"
                                    type="number"
                                    step="0.1"
                                    :class="inputClass()"
                                    :placeholder="
                                        thresholdPlaceholder(
                                            'threshold_temp_min',
                                        )
                                    "
                                />
                            </div>
                            <div class="space-y-1">
                                <label
                                    for="threshold-temp-max"
                                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                    >Temp Max (°C)</label
                                >
                                <input
                                    id="threshold-temp-max"
                                    v-model="settingsForm.threshold_temp_max"
                                    type="number"
                                    step="0.1"
                                    :class="inputClass()"
                                    :placeholder="
                                        thresholdPlaceholder(
                                            'threshold_temp_max',
                                        )
                                    "
                                />
                            </div>
                            <div class="space-y-1">
                                <label
                                    for="threshold-hum-low"
                                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                    >Target Humidity Min (%)</label
                                >
                                <input
                                    id="threshold-hum-low"
                                    v-model="
                                        settingsForm.threshold_humidity_low
                                    "
                                    type="number"
                                    step="1"
                                    :class="inputClass()"
                                    :placeholder="
                                        thresholdPlaceholder(
                                            'threshold_humidity_low',
                                        )
                                    "
                                />
                                <p class="text-[11px] text-muted-foreground">
                                    SMS alert triggers below this.
                                </p>
                            </div>
                            <div class="space-y-1">
                                <label
                                    for="threshold-hum-high"
                                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                    >Target Humidity Max (%)</label
                                >
                                <input
                                    id="threshold-hum-high"
                                    v-model="
                                        settingsForm.threshold_humidity_high
                                    "
                                    type="number"
                                    step="1"
                                    :class="inputClass()"
                                    :placeholder="
                                        thresholdPlaceholder(
                                            'threshold_humidity_high',
                                        )
                                    "
                                />
                                <p class="text-[11px] text-muted-foreground">
                                    Upper target humidity bound.
                                </p>
                            </div>
                            <div class="space-y-1">
                                <label
                                    for="threshold-co2"
                                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                    >CO₂ Max — SMS Alert (ppm)</label
                                >
                                <input
                                    id="threshold-co2"
                                    v-model="settingsForm.threshold_co2_max"
                                    type="number"
                                    step="1"
                                    :class="inputClass()"
                                    :placeholder="
                                        thresholdPlaceholder(
                                            'threshold_co2_max',
                                        )
                                    "
                                />
                            </div>
                            <div class="space-y-1">
                                <label
                                    for="threshold-light-min"
                                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                    >Light Min — Indirect Light (lux)</label
                                >
                                <input
                                    id="threshold-light-min"
                                    v-model="settingsForm.threshold_light_min"
                                    type="number"
                                    step="1"
                                    :class="inputClass()"
                                    :placeholder="
                                        thresholdPlaceholder(
                                            'threshold_light_min',
                                        )
                                    "
                                />
                            </div>
                            <div class="space-y-1">
                                <label
                                    for="threshold-light-max"
                                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                    >Light Max — Too Bright (lux)</label
                                >
                                <input
                                    id="threshold-light-max"
                                    v-model="settingsForm.threshold_light_max"
                                    type="number"
                                    step="1"
                                    :class="inputClass()"
                                    :placeholder="
                                        thresholdPlaceholder(
                                            'threshold_light_max',
                                        )
                                    "
                                />
                            </div>
                            <div class="space-y-1">
                                <label
                                    for="threshold-soil-warn"
                                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                    >Substrate Moisture Warning (%)</label
                                >
                                <input
                                    id="threshold-soil-warn"
                                    v-model="
                                        settingsForm.threshold_soil_warning
                                    "
                                    type="number"
                                    step="1"
                                    :class="inputClass()"
                                    :placeholder="
                                        thresholdPlaceholder(
                                            'threshold_soil_warning',
                                        )
                                    "
                                />
                            </div>
                            <div class="space-y-1">
                                <label
                                    for="threshold-soil-crit"
                                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                    >Substrate Moisture Critical (%)</label
                                >
                                <input
                                    id="threshold-soil-crit"
                                    v-model="
                                        settingsForm.threshold_soil_critical
                                    "
                                    type="number"
                                    step="1"
                                    :class="inputClass()"
                                    :placeholder="
                                        thresholdPlaceholder(
                                            'threshold_soil_critical',
                                        )
                                    "
                                />
                            </div>
                        </div>

                        <!-- Humidifier Auto ON / OFF -->
                        <div class="mt-6 border-t border-border/40 pt-6">
                            <div class="mb-4 flex items-center gap-3">
                                <div
                                    class="rounded-lg bg-cyan-500/10 p-2 text-cyan-500 shadow-inner"
                                >
                                    <Droplets class="h-4 w-4" />
                                </div>
                                <div>
                                    <h3
                                        class="text-sm font-semibold text-foreground"
                                    >
                                        HUMIDIFIER AUTOMATION
                                    </h3>
                                    <p class="text-xs text-muted-foreground">
                                        Humidity levels where the humidifier
                                        automatically switches ON and OFF
                                    </p>
                                </div>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <div class="space-y-1">
                                    <label
                                        for="humidifier-on-at"
                                        class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                        >Humidifier Auto ON (%)</label
                                    >
                                    <input
                                        id="humidifier-on-at"
                                        v-model="settingsForm.humidifier_on_at"
                                        type="number"
                                        min="40"
                                        max="97"
                                        step="1"
                                        :class="inputClass()"
                                        :placeholder="
                                            thresholdPlaceholder(
                                                'humidifier_on_at',
                                            )
                                        "
                                    />
                                    <p
                                        class="text-[11px] text-muted-foreground"
                                    >
                                        Turns ON at or below this humidity.
                                    </p>
                                </div>
                                <div class="space-y-1">
                                    <label
                                        for="humidifier-off-at"
                                        class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                        >Humidifier Auto OFF (%)</label
                                    >
                                    <input
                                        id="humidifier-off-at"
                                        v-model="settingsForm.humidifier_off_at"
                                        type="number"
                                        min="42"
                                        max="99"
                                        step="1"
                                        :class="inputClass()"
                                        :placeholder="
                                            thresholdPlaceholder(
                                                'humidifier_off_at',
                                            )
                                        "
                                    />
                                    <p
                                        class="text-[11px] text-muted-foreground"
                                    >
                                        Turns OFF at or above this humidity (at
                                        least 2% above Auto ON).
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Grow Light Schedule -->
                        <div class="mt-6 border-t border-border/40 pt-6">
                            <div class="mb-4 flex items-center gap-3">
                                <div
                                    class="rounded-lg bg-yellow-500/10 p-2 text-yellow-500 shadow-inner"
                                >
                                    <Sun class="h-4 w-4" />
                                </div>
                                <div>
                                    <h3
                                        class="text-sm font-semibold text-foreground"
                                    >
                                        GROW LIGHT SCHEDULE
                                    </h3>
                                    <p class="text-xs text-muted-foreground">
                                        Daily automated ON and OFF schedule for
                                        the grow lights
                                    </p>
                                </div>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <div class="space-y-1">
                                    <label
                                        for="sched-on"
                                        class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                        >ON Time</label
                                    >
                                    <select
                                        id="sched-on"
                                        v-model="settingsForm.led_on_hour"
                                        :class="inputClass()"
                                    >
                                        <option
                                            v-for="h in 24"
                                            :key="h - 1"
                                            :value="String(h - 1)"
                                        >
                                            {{ formatHour(h - 1) }}
                                        </option>
                                    </select>
                                </div>
                                <div class="space-y-1">
                                    <label
                                        for="sched-off"
                                        class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                                        >OFF Time</label
                                    >
                                    <select
                                        id="sched-off"
                                        v-model="settingsForm.led_off_hour"
                                        :class="inputClass()"
                                    >
                                        <option
                                            v-for="h in 24"
                                            :key="h - 1"
                                            :value="String(h - 1)"
                                        >
                                            {{ formatHour(h - 1) }}
                                        </option>
                                    </select>
                                </div>
                            </div>
                            <p class="mt-2 text-xs text-muted-foreground">
                                Lights ON at
                                {{ formatHour(settingsForm.led_on_hour ?? 6) }}
                                and OFF at
                                {{ formatHour(settingsForm.led_off_hour ?? 18) }}
                                daily.
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <button
                            id="btn-save-thresholds"
                            type="submit"
                            :disabled="savingSettings"
                            class="rounded-lg bg-primary px-6 py-2 text-sm font-semibold text-primary-foreground transition-all hover:bg-primary/90 disabled:opacity-60"
                        >
                            {{ savingSettings ? 'Saving...' : 'Save Settings' }}
                        </button>
                        <button
                            type="button"
                            :disabled="savingSettings"
                            class="rounded-lg border border-border/60 bg-card px-4 py-2 text-sm font-medium text-muted-foreground transition-all hover:bg-muted hover:text-foreground disabled:opacity-60"
                            @click="resetThresholdDefaults"
                        >
                            Reset to Defaults
                        </button>
                    </div>
                </form>

                <!-- ======= SMS RECIPIENTS TAB ======= -->
                <div
                    v-if="activeTab === 'sms'"
                    class="space-y-6 rounded-2xl border border-border/50 bg-card/60 p-6 shadow-sm backdrop-blur-md"
                >
                    <div class="flex items-center gap-3">
                        <div
                            class="rounded-lg bg-blue-500/10 p-2 text-blue-500 shadow-inner"
                        >
                            <MessageSquare class="h-4 w-4" />
                        </div>
                        <div>
                            <h2 class="font-semibold text-foreground">
                                SMS RECIPIENT NUMBERS
                            </h2>
                            <p class="text-xs text-muted-foreground">
                                Active Admin &amp; Faculty accounts with a
                                contact number receive SMS alerts automatically.
                            </p>
                        </div>
                    </div>

                    <!-- Automatic Recipients (Active Admin & Faculty) -->
                    <div
                        class="rounded-xl border border-border/50 bg-muted/20 p-4"
                    >
                        <p
                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Automatic Recipients (Active Admin &amp; Faculty)
                        </p>
                        <div
                            v-if="activeSmsUsers && activeSmsUsers.length > 0"
                            class="mt-2.5 flex flex-wrap gap-2"
                        >
                            <span
                                v-for="u in activeSmsUsers"
                                :key="u.id"
                                class="inline-flex items-center gap-1.5 rounded-full border border-border/60 bg-card px-3 py-1 text-xs"
                            >
                                <span class="font-medium text-foreground">{{
                                    u.name
                                }}</span>
                                <span
                                    class="font-mono text-muted-foreground"
                                    >{{ u.contact_number }}</span
                                >
                            </span>
                        </div>
                        <p
                            v-else
                            class="mt-1.5 text-xs text-muted-foreground"
                        >
                            No active Admin or Faculty accounts have a contact
                            number saved yet.
                        </p>
                    </div>

                    <div class="space-y-1">
                        <label
                            for="sms-recipients"
                            class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                        >
                            Additional Recipient Numbers (Optional,
                            comma-separated)
                        </label>
                        <textarea
                            id="sms-recipients"
                            v-model="settingsForm.sms_recipients"
                            rows="3"
                            :class="inputClass()"
                            placeholder="09123456789,09987654321"
                        ></textarea>
                        <p class="text-xs text-muted-foreground">
                            Add extra phone numbers outside user accounts (e.g.
                            09123456789 or +63 format, separated by commas).
                            Duplicate numbers are merged automatically.
                        </p>
                    </div>
                    <button
                        id="btn-save-sms"
                        @click="saveSmsRecipients"
                        :disabled="savingSettings"
                        class="rounded-lg bg-primary px-6 py-2 text-sm font-semibold text-primary-foreground transition-all hover:bg-primary/90 disabled:opacity-60"
                    >
                        {{ savingSettings ? 'Saving...' : 'Save Recipients' }}
                    </button>
                </div>
            </template>
        </div>
    </div>
</template>
