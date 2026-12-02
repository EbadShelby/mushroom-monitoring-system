import { ref, onValue } from 'firebase/database';
import type { Unsubscribe } from 'firebase/database';
import { defineStore } from 'pinia';
import { ref as vRef, computed } from 'vue';
import { getDb } from '@/lib/firebase';
import type { SensorData, ActuatorData } from '@/types/sensor';

export interface SensorThresholds {
    temp_min: number;
    temp_max: number;
    humidity_low: number;
    humidity_high: number;
    co2_max: number;
    light_min: number;
    light_max: number;
    soil_warning: number;
    soil_critical: number;
}

const DEFAULT_THRESHOLDS: SensorThresholds = {
    temp_min: 22,
    temp_max: 30,
    humidity_low: 75,
    humidity_high: 95,
    co2_max: 1000,
    light_min: 200,
    light_max: 800,
    soil_warning: 60,
    soil_critical: 40,
};

export const useSensorStore = defineStore('sensor', () => {
    // --- State ---
    const thresholds = vRef<SensorThresholds>({ ...DEFAULT_THRESHOLDS });

    function setThresholds(next?: Partial<SensorThresholds> | null): void {
        if (!next) {
            return;
        }

        thresholds.value = {
            temp_min: Number(next.temp_min ?? DEFAULT_THRESHOLDS.temp_min),
            temp_max: Number(next.temp_max ?? DEFAULT_THRESHOLDS.temp_max),
            humidity_low: Number(
                next.humidity_low ?? DEFAULT_THRESHOLDS.humidity_low,
            ),
            humidity_high: Number(
                next.humidity_high ?? DEFAULT_THRESHOLDS.humidity_high,
            ),
            co2_max: Number(next.co2_max ?? DEFAULT_THRESHOLDS.co2_max),
            light_min: Number(next.light_min ?? DEFAULT_THRESHOLDS.light_min),
            light_max: Number(next.light_max ?? DEFAULT_THRESHOLDS.light_max),
            soil_warning: Number(
                next.soil_warning ?? DEFAULT_THRESHOLDS.soil_warning,
            ),
            soil_critical: Number(
                next.soil_critical ?? DEFAULT_THRESHOLDS.soil_critical,
            ),
        };
    }

    const sensors = vRef<SensorData>({
        temperature: null,
        humidity: null,
        co2_raw: null,
        light_level: null,
        soil_moisture: null,
        soil_status: null,
        last_updated: null,
    });

    const actuators = vRef<ActuatorData>({
        humidifier: 'off',
        led: 'off',
    });

    const isConnected = vRef<boolean>(false);
    const isLoading = vRef<boolean>(true);

    // Holds Firebase unsubscribe handles so we can clean up on unmount
    let unsubscribeSensors: Unsubscribe | null = null;
    let unsubscribeActuators: Unsubscribe | null = null;

    // Offline detection: if no update arrives within 90 seconds, mark as offline
    let offlineTimer: ReturnType<typeof setTimeout> | null = null;

    function resetOfflineTimer(): void {
        if (offlineTimer) {
            clearTimeout(offlineTimer);
        }

        // ESP32 sends every 10 s; flag offline after 30 s of silence
        offlineTimer = setTimeout(() => {
            isConnected.value = false;
        }, 30_000);
    }

    // --- Getters ---
    const lastUpdatedFormatted = computed(() => {
        if (!sensors.value.last_updated) {
            return 'No data yet';
        }

        return new Date(sensors.value.last_updated).toLocaleString('en-PH', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
        });
    });

    const temperatureStatus = computed(
        (): 'normal' | 'warning' | 'critical' => {
            const temp = sensors.value.temperature;
            const t = thresholds.value;

            if (temp === null) {
                return 'critical';
            }

            if (temp < t.temp_min - 2 || temp > t.temp_max + 3) {
                return 'critical';
            }

            if (temp < t.temp_min || temp > t.temp_max) {
                return 'warning';
            }

            return 'normal';
        },
    );

    const humidityStatus = computed((): 'normal' | 'warning' | 'critical' => {
        const hum = sensors.value.humidity;
        const t = thresholds.value;

        if (hum === null) {
            return 'critical';
        }

        if (hum < t.humidity_low - 5) {
            return 'critical';
        }

        if (hum < t.humidity_low || hum > t.humidity_high) {
            return 'warning';
        }

        return 'normal';
    });

    const co2Status = computed((): 'normal' | 'warning' | 'critical' => {
        const co2 = sensors.value.co2_raw;
        const t = thresholds.value;

        if (co2 === null) {
            return 'critical';
        }

        if (co2 > t.co2_max + 500) {
            return 'critical';
        }

        if (co2 > t.co2_max) {
            return 'warning';
        }

        return 'normal';
    });

    const lightStatus = computed((): 'normal' | 'warning' | 'critical' => {
        const light = sensors.value.light_level;
        const t = thresholds.value;

        if (light === null) {
            return 'normal';
        }

        if (light < Math.max(0, t.light_min - 100) || light > t.light_max + 200) {
            return 'critical';
        }

        if (light < t.light_min || light > t.light_max) {
            return 'warning';
        }

        return 'normal';
    });

    const soilStatus = computed((): 'normal' | 'warning' | 'critical' => {
        const soil = sensors.value.soil_moisture;
        const t = thresholds.value;

        if (soil === null) {
            return 'normal';
        }

        if (soil < t.soil_critical) {
            return 'critical';
        }

        if (soil < t.soil_warning) {
            return 'warning';
        }

        return 'normal';
    });

    // --- Actions ---
    function startListening(): void {
        isLoading.value = true;

        const database = getDb();
        const sensorsRef = ref(database, 'sensors');
        const actuatorsRef = ref(database, 'actuators');

        // onValue returns an Unsubscribe function — store it so stopListening can use it
        unsubscribeSensors = onValue(
            sensorsRef,
            (snapshot) => {
                if (snapshot.exists()) {
                    const raw = snapshot.val() as Partial<SensorData>;
                    sensors.value = {
                        temperature: raw.temperature ?? null,
                        humidity: raw.humidity ?? null,
                        co2_raw: raw.co2_raw ?? null,
                        light_level: raw.light_level ?? null,
                        soil_moisture: raw.soil_moisture ?? null,
                        soil_status: raw.soil_status ?? null,
                        last_updated: raw.last_updated ?? null,
                    };
                    isConnected.value = true;
                    resetOfflineTimer();
                }

                isLoading.value = false;
            },
            (error) => {
                console.error('[SensorStore] Firebase sensors error:', error);
                isConnected.value = false;
                isLoading.value = false;
            },
        );

        unsubscribeActuators = onValue(
            actuatorsRef,
            (snapshot) => {
                if (snapshot.exists()) {
                    actuators.value = snapshot.val() as ActuatorData;
                }
            },
            (error) => {
                console.error('[SensorStore] Firebase actuators error:', error);
            },
        );
    }

    function stopListening(): void {
        // Properly detach Firebase listeners
        if (unsubscribeSensors) {
            unsubscribeSensors();
            unsubscribeSensors = null;
        }

        if (unsubscribeActuators) {
            unsubscribeActuators();
            unsubscribeActuators = null;
        }

        if (offlineTimer) {
            clearTimeout(offlineTimer);
            offlineTimer = null;
        }

        isConnected.value = false;
    }

    return {
        // State
        thresholds,
        sensors,
        actuators,
        isConnected,
        isLoading,
        // Getters
        lastUpdatedFormatted,
        temperatureStatus,
        humidityStatus,
        co2Status,
        lightStatus,
        soilStatus,
        // Actions
        setThresholds,
        startListening,
        stopListening,
    };
});
