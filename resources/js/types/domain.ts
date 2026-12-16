export interface FruitingBag {
    variety: string;
    count: number;
}

export interface FlushProgress {
    flush_number: number;
    bags_harvested: number;
}

export interface GrowingCycle {
    id: number;
    name: string;
    mushroom_variety: string;
    fruiting_bags?: FruitingBag[] | null;
    substrate_type: string;
    start_date: string;
    end_date: string | null;
    status: 'active' | 'completed' | 'cancelled';
    notes: string | null;
    day_count?: number;
    measurements_count?: number;
    measurements_sum_bags_harvested?: number | string | null;
    flush_progress?: FlushProgress[];
    created_at?: string;
    updated_at?: string;
}

export interface GrowthDetection {
    label: string;
    height_cm: number;
    cap_diameter_cm: number;
    body_box: number[];
    cap_box: number[];
}

export type GrowthStage = 'none' | 'pinning' | 'developing' | 'harvest_ready';

export interface GrowthDelta {
    is_baseline: boolean;
    previous_snapshot_id: number | null;
    previous_captured_at: string | null;
    hours_since_previous: number | null;
    max_height_cm: number | null;
    max_cap_diameter_cm: number | null;
    avg_height_cm: number | null;
    avg_cap_diameter_cm: number | null;
}

export interface CameraSnapshot {
    id: number;
    growing_cycle_id: number | null;
    file_path: string;
    file_name: string;
    captured_date?: string;
    created_at?: string;
    flush_number?: number;
    snapshot_number?: number;
    notes?: string | null;
    uploaded_by?: number | null;
    growing_cycle?: { id: number; name: string };
    ai_status?: 'pending' | 'completed' | 'failed' | null;
    ai_model?: string | null;
    ai_growth_stage?: GrowthStage | null;
    ai_summary?: string | null;
    ai_pin_count?: number | null;
    ai_avg_height_cm?: number | null;
    ai_max_height_cm?: number | null;
    ai_avg_cap_diameter_cm?: number | null;
    ai_max_cap_diameter_cm?: number | null;
    ai_detections?: GrowthDetection[] | null;
    ai_annotated_path?: string | null;
    ai_error?: string | null;
    ai_analyzed_at?: string | null;
    ai_delta?: GrowthDelta | null;
}

export interface AlertLog {
    id: number;
    growing_cycle_id?: number | null;
    growing_cycle?: { id: number; name: string } | null;
    sensor: string;
    value_at_alert: number;
    threshold_exceeded: string;
    recipient_number: string;
    message: string;
    status: string;
    sent_at: string;
}

export interface ActuatorLog {
    id: number;
    actuator: string;
    action: 'on' | 'off';
    trigger: 'auto' | 'manual' | 'schedule';
    triggered_by: string | null;
    triggered_at: string;
    duration_seconds?: number | null;
    mist_ml?: number | null;
}

export interface HumidifierMist {
    as_of: string;
    rate_ml_per_second: number;
    unit_rate_ml_per_second: number;
    unit_count: number;
    running: boolean;
    today: { seconds: number; ml: number };
    week: { date: string; label: string; seconds: number; ml: number }[];
    tank: {
        tracking: boolean;
        capacity_ml: number;
        used_ml: number;
        remaining_ml: number;
        percent: number;
        low_percent: number;
        runtime_left_seconds: number;
        refilled_at: string | null;
    };
}

export type HumidifierTank = HumidifierMist['tank'];

export interface UserLog {
    id: number;
    user_id: number;
    user?: {
        id: number;
        name: string;
        email: string;
        role: string;
    };
    action: string;
    details: string | null;
    ip_address: string | null;
    performed_at: string;
}

export interface AppUser {
    id: number;
    name: string;
    email: string;
    role: 'admin' | 'faculty' | 'student';
    contact_number: string | null;
    is_active: boolean;
    created_at: string;
}

export interface SystemSettings {
    // Environmental thresholds
    threshold_temp_min?: string;
    threshold_temp_max?: string;
    threshold_humidity_low?: string;
    threshold_humidity_high?: string;
    threshold_co2_max?: string;
    threshold_light_min?: string;
    threshold_light_max?: string;
    threshold_soil_warning?: string;
    threshold_soil_critical?: string;
    // Humidifier automation
    humidifier_on_at?: string;
    humidifier_off_at?: string;
    // Other
    led_on_hour?: string;
    led_off_hour?: string;
    sms_recipients?: string;
    system_name?: string;
}

export interface LedSchedule {
    on_hour: number;
    off_hour: number;
}

export interface Thresholds {
    temp_min: number;
    temp_max: number;
    humidity_low: number;
    humidity_high: number;
    humidifier_on_at: number;
    humidifier_off_at: number;
    co2_max: number;
    light_min: number;
    light_max: number;
    soil_warning: number;
    soil_critical: number;
    boost_enabled: boolean;
    boost_times: string[];
    boost_max_start_humidity: number;
    boost_duration_minutes: number;
    boost_min_idle_hours: number;
}

export interface ActuatorOverrides {
    humidifier: boolean;
    led: boolean;
}

export interface SensorReading {
    id: number;
    recorded_at: string;
    temperature: number | null;
    humidity: number | null;
    co2_raw: number | null;
    light_level: number | null;
    soil_moisture: number | null;
    soil_status: string | null;
}

export interface HistoricalChartPoint {
    time: string;
    temperature?: number | null;
    humidity?: number | null;
    co2_raw?: number | null;
    light_level?: number | null;
    soil_moisture?: number | null;
}

export interface PinMeasurement {
    height_cm: number | null;
    width_cm: number | null;
    cap_diameter_cm: number | null;
}

export interface MushroomMeasurement {
    id: number;
    growing_cycle_id: number;
    user_id: number;
    user?: { id: number; name: string };
    observed_date: string;
    flush_number: number;
    weight_g: number | null;
    height_cm: number | null;
    width_cm: number | null;
    cap_diameter_cm: number | null;
    pin_measurements?: PinMeasurement[] | null;
    fruiting_body_count: number | null;
    bags_harvested: number | null;
    notes: string | null;
}

export interface DailySensorAverage {
    date: string;
    avg_temperature: number | null;
    avg_humidity: number | null;
    avg_co2: number | null;
    avg_light: number | null;
}

export interface ThresholdBreachSummary {
    temperature: number;
    humidity: number;
    co2: number;
    soil_moisture: number;
    total_readings: number;
}

/** Generic Laravel paginator shape */
export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: { url: string | null; label: string; active: boolean }[];
}
