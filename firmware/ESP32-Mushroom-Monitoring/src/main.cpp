#include <Arduino.h>
#include <esp_system.h>
#include <esp_task_wdt.h>
#include <math.h>
#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <DHT.h>
#include <Wire.h>
#include <BH1750.h>

// ─── WiFi ───────────────────────────────────────────
const char* ssid     = "wifi_username";
const char* password = "wifi_password";

// ─── Server URLs ────────────────────────────────────
const char* sensorUrl   = "https://mycosense.online/api/sensor-data";
const char* actuatorUrl = "https://mycosense.online/api/actuator-commands";
const char* deviceToken = "CHANGE_ME_LONG_RANDOM_TOKEN";   // must match DEVICE_TOKEN in Laravel .env

// ─── Pin Definitions ────────────────────────────────
#define DHTPIN    4
#define DHTTYPE   DHT22
#define MQ135_PIN 34
#define SOIL_PIN  35

// ─── Relay Pin Assignments ─────────────────────────
// N3 = Humidifier, N2 = LED Light
#define RELAY_HUMIDIFIER 14   // N3
#define RELAY_LED        27   // N2

// ─── Soil & CO2 Calibration ─────────────────────────
#define DRY_VALUE           2759
#define WET_VALUE           1255
#define SOIL_DRY            60
#define SOIL_CRITICAL       40
#define MQ135_CLEAN_AIR_RAW 835   // Fresh-air ADC baseline (~400 ppm)
#define ADC_MEDIAN_SAMPLES  15    // Multi-sample median filter to reject WiFi/relay EMI spikes
#define ADC_SAMPLE_DELAY_MS 10

int readAnalogMedian(uint8_t pin) {
  int samples[ADC_MEDIAN_SAMPLES];
  for (int i = 0; i < ADC_MEDIAN_SAMPLES; i++) {
    samples[i] = analogRead(pin);
    if (i < ADC_MEDIAN_SAMPLES - 1) {
      delay(ADC_SAMPLE_DELAY_MS);
    }
  }

  // Insertion sort for small fixed sample buffer
  for (int i = 1; i < ADC_MEDIAN_SAMPLES; i++) {
    int key = samples[i];
    int j = i - 1;
    while (j >= 0 && samples[j] > key) {
      samples[j + 1] = samples[j];
      j--;
    }
    samples[j + 1] = key;
  }

  return samples[ADC_MEDIAN_SAMPLES / 2];
}

int readCo2Ppm(int raw) {
  int clamped = constrain(raw, 1, 4094);
  float rs = (4095.0f - clamped) / (float)clamped;
  float r0 = (4095.0f - MQ135_CLEAN_AIR_RAW) / (float)MQ135_CLEAN_AIR_RAW;
  float ppm = 400.0f * powf(rs / r0, -2.89f);

  return constrain((int)roundf(ppm), 350, 4095);
}

// ─── Objects ───────────────────────────────────────
DHT    dht(DHTPIN, DHTTYPE);
BH1750 lightMeter;

// ─── Timing & Recovery ──────────────────────────────
unsigned long lastSend = 0;
unsigned long lastDhtReinitMs = 0;
const unsigned long SEND_INTERVAL        = 10000; // 10 seconds
const unsigned long WIFI_TIMEOUT_MS      = 20000; // restart if WiFi fails to connect on boot
const unsigned long DHT_CACHE_MAX_AGE_MS = 30000; // tolerate transient DHT22 NaN reads up to 30s
const unsigned long DHT_REINIT_INTERVAL  = 30000; // retry dht.begin() every 30s while unresponsive
const unsigned long DHT_JUMP_WINDOW_MS   = 60000; // apply spike jump filter only when baseline is recent
const float DHT_MAX_TEMP_JUMP            = 5.0f;  // °C max single-step jump before requiring confirmation
const float DHT_MAX_HUM_JUMP             = 20.0f; // % RH max single-step jump before requiring confirmation
const int MAX_CONSECUTIVE_FAILURES       = 10;    // auto-restart after ~2 mins of WiFi/HTTP failures
const uint32_t WDT_TIMEOUT_SECONDS       = 30;    // hardware watchdog reset if loop() hangs
int consecutiveFailures = 0;

float lastValidTemp          = NAN;
float lastValidHum           = NAN;
unsigned long lastValidDhtMs = 0;
float pendingDhtTemp         = NAN;
float pendingDhtHum          = NAN;

const char* resetReasonName(esp_reset_reason_t reason) {
  switch (reason) {
    case ESP_RST_POWERON:  return "POWERON";
    case ESP_RST_SW:       return "SW_RESTART";
    case ESP_RST_PANIC:    return "PANIC";
    case ESP_RST_INT_WDT:  return "INT_WDT";
    case ESP_RST_TASK_WDT: return "TASK_WDT";
    case ESP_RST_WDT:      return "WDT";
    case ESP_RST_BROWNOUT: return "BROWNOUT";
    default:               return "OTHER";
  }
}

bool sendSensorData(float temp, float hum, int co2,
                    float light, int soil, String soilStatus);
void pollActuatorCommands();

void setup() {
  Serial.begin(115200);
  esp_reset_reason_t resetReason = esp_reset_reason();
  Serial.println("=== IoT Mushroom Monitoring System ===");
  Serial.println("Gray Oyster Mushroom — Pleurotus ostreatus");
  Serial.println("Relay: N3=Humidifier | N2=LED");
  Serial.printf("ℹ️  Reset reason: %s (%d)\n", resetReasonName(resetReason), (int)resetReason);

  pinMode(RELAY_HUMIDIFIER, OUTPUT); digitalWrite(RELAY_HUMIDIFIER, HIGH);
  pinMode(RELAY_LED,        OUTPUT); digitalWrite(RELAY_LED,        HIGH);
  Serial.println("✅ Relays initialized — all OFF");

  dht.begin();
  Serial.println("✅ DHT22 ready");

  Wire.begin(21, 22);
  Wire.setTimeOut(1000);
  if (lightMeter.begin(BH1750::CONTINUOUS_HIGH_RES_MODE)) {
    Serial.println("✅ BH1750 ready");
  } else {
    Serial.println("❌ BH1750 failed — check wiring");
  }

  Serial.println("✅ MQ-135 ready");
  Serial.println("✅ Soil sensor ready");

  if (resetReason == ESP_RST_POWERON) {
    Serial.println("⏳ Warming up MQ-135 (30 seconds)...");
    for (int i = 30; i > 0; i--) {
      Serial.printf("   %d seconds remaining...\n", i);
      delay(1000);
    }
    Serial.println("✅ MQ-135 warmup complete");
  } else {
    Serial.println("⚡ Warm restart — skipping 30s MQ-135 warmup");
  }

  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(ssid, password);
  Serial.print("📶 Connecting to WiFi");
  unsigned long wifiStart = millis();
  while (WiFi.status() != WL_CONNECTED) {
    if (millis() - wifiStart > WIFI_TIMEOUT_MS) {
      Serial.println("\n❌ WiFi timeout — restarting...");
      delay(1000);
      ESP.restart();
    }
    delay(500);
    Serial.print(".");
  }

  WiFi.setSleep(false);

  Serial.println("\n✅ WiFi connected!");
  Serial.println("📍 IP: " + WiFi.localIP().toString());
  Serial.println("======================================");

  // Enable hardware watchdog after boot warmup/WiFi connect so hung I2C/TLS calls auto-recover
#if defined(ESP_IDF_VERSION_MAJOR) && ESP_IDF_VERSION_MAJOR >= 5
  esp_task_wdt_config_t wdtConfig = {
    .timeout_ms = WDT_TIMEOUT_SECONDS * 1000,
    .idle_core_mask = 0,
    .trigger_panic = true,
  };
  esp_task_wdt_reconfigure(&wdtConfig);
#else
  esp_task_wdt_init(WDT_TIMEOUT_SECONDS, true);
#endif
  esp_task_wdt_add(NULL);

  // Restore relay states immediately on boot before the first sensor POST
  pollActuatorCommands();
  esp_task_wdt_reset();
}

void loop() {
  esp_task_wdt_reset();
  float humidity    = dht.readHumidity();
  float temperature = dht.readTemperature();

  float lux = lightMeter.readLightLevel();

  int mq135Raw = readAnalogMedian(MQ135_PIN);
  int co2Raw   = readCo2Ppm(mq135Raw);

  int soilRaw      = readAnalogMedian(SOIL_PIN);
  int soilMoisture = map(soilRaw, DRY_VALUE, WET_VALUE, 0, 100);
  soilMoisture     = constrain(soilMoisture, 0, 100);

  String soilStatus;
  if (soilMoisture < SOIL_CRITICAL) {
    soilStatus = "critical";
  } else if (soilMoisture < SOIL_DRY) {
    soilStatus = "dry";
  } else {
    soilStatus = "moist";
  }

  String airQuality;
  if (co2Raw < 1000) {
    airQuality = "Good";
  } else if (co2Raw < 2000) {
    airQuality = "Moderate";
  } else {
    airQuality = "Poor";
  }

  String lightCondition;
  if (lux < 10) {
    lightCondition = "Dark";
  } else if (lux < 200) {
    lightCondition = "Dim";
  } else if (lux < 1000) {
    lightCondition = "Moderate";
  } else {
    lightCondition = "Bright";
  }

  Serial.println("========================================");
  Serial.println("       SENSOR READINGS SUMMARY          ");
  Serial.println("========================================");

  unsigned long readNow = millis();
  if (!isnan(temperature) && !isnan(humidity)) {
    bool hasRecentBaseline = !isnan(lastValidTemp) && !isnan(lastValidHum) &&
                             (readNow - lastValidDhtMs <= DHT_JUMP_WINDOW_MS);
    bool isSpike = hasRecentBaseline &&
                   (fabsf(temperature - lastValidTemp) > DHT_MAX_TEMP_JUMP ||
                    fabsf(humidity - lastValidHum) > DHT_MAX_HUM_JUMP);

    if (isSpike) {
      bool confirmed = !isnan(pendingDhtTemp) && !isnan(pendingDhtHum) &&
                       fabsf(temperature - pendingDhtTemp) <= DHT_MAX_TEMP_JUMP &&
                       fabsf(humidity - pendingDhtHum) <= DHT_MAX_HUM_JUMP;

      if (confirmed) {
        lastValidTemp  = temperature;
        lastValidHum   = humidity;
        lastValidDhtMs = readNow;
        pendingDhtTemp = NAN;
        pendingDhtHum  = NAN;
        Serial.printf("🌡️  Temperature : %.1f °C (confirmed shift)\n", temperature);
        Serial.printf("💧 Humidity    : %.1f %% \n", humidity);
      } else {
        pendingDhtTemp = temperature;
        pendingDhtHum  = humidity;
        Serial.printf("⚠️  DHT22: Rejected spike (%.1f °C / %.1f %% vs %.1f °C / %.1f %%) — awaiting confirmation\n",
                      temperature, humidity, lastValidTemp, lastValidHum);
        temperature = NAN;
        humidity    = NAN;
      }
    } else {
      lastValidTemp  = temperature;
      lastValidHum   = humidity;
      lastValidDhtMs = readNow;
      pendingDhtTemp = NAN;
      pendingDhtHum  = NAN;
      Serial.printf("🌡️  Temperature : %.1f °C\n", temperature);
      Serial.printf("💧 Humidity    : %.1f %% \n", humidity);
    }
  } else {
    pendingDhtTemp = NAN;
    pendingDhtHum  = NAN;
    Serial.println("❌ DHT22: Failed to read");
  }

  Serial.printf("☀️  Light       : %.1f lux (%s)\n", lux, lightCondition.c_str());
  Serial.printf("💨 CO2         : %d ppm | Raw: %d (%s)\n", co2Raw, mq135Raw, airQuality.c_str());
  Serial.printf("🌱 Soil        : %d%% | Raw: %d | Status: %s\n",
                soilMoisture, soilRaw, soilStatus.c_str());

  Serial.println("----------------------------------------");
  Serial.printf("💦 Humidifier (N3) : %s\n",
    digitalRead(RELAY_HUMIDIFIER) == LOW ? "ON" : "OFF");
  Serial.printf("💡 LED Light (N2)  : %s\n",
    digitalRead(RELAY_LED) == LOW ? "ON" : "OFF");
  Serial.println("========================================");

  unsigned long now = millis();
  if (now - lastSend >= SEND_INTERVAL) {
    lastSend = now;

    bool hasFreshDht  = !isnan(temperature) && !isnan(humidity);
    bool hasCachedDht = !hasFreshDht && !isnan(lastValidTemp) && !isnan(lastValidHum) &&
                        (now - lastValidDhtMs <= DHT_CACHE_MAX_AGE_MS);

    if (WiFi.status() != WL_CONNECTED) {
      Serial.println("⚠️  WiFi disconnected — attempting reconnect...");
      WiFi.reconnect();
      consecutiveFailures++;
    } else {
      float sendTemp = NAN;
      float sendHum  = NAN;

      if (hasFreshDht) {
        sendTemp = temperature;
        sendHum  = humidity;
      } else if (hasCachedDht) {
        sendTemp = lastValidTemp;
        sendHum  = lastValidHum;
        Serial.printf("ℹ️  Using cached DHT22 reading (%lus old)\n",
                      (now - lastValidDhtMs) / 1000);
      } else {
        Serial.println("⚠️  DHT22 unresponsive for >30s — sending null temp/humidity with live CO2/light/soil");
        if (now - lastDhtReinitMs >= DHT_REINIT_INTERVAL) {
          lastDhtReinitMs = now;
          dht.begin();
          Serial.println("🔄 Re-initialized DHT22 bus");
        }
      }

      bool ok = sendSensorData(sendTemp, sendHum, co2Raw,
                               lux, soilMoisture, soilStatus);
      esp_task_wdt_reset();

      if (ok) {
        consecutiveFailures = 0;
      } else {
        consecutiveFailures++;
      }

      delay(1000);
      pollActuatorCommands();
      esp_task_wdt_reset();
    }

    if (consecutiveFailures >= MAX_CONSECUTIVE_FAILURES) {
      Serial.println("🔄 Too many consecutive WiFi/HTTP failures — restarting ESP32...");
      delay(1000);
      ESP.restart();
    }
  }

  delay(2000); // DHT22 minimum interval
}

bool sendSensorData(float temp, float hum, int co2,
                    float light, int soil, String soilStatus) {
  WiFiClientSecure client;
  client.setInsecure();

  HTTPClient http;
  http.setTimeout(10000);
  http.begin(client, sensorUrl);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("Accept", "application/json");
  http.addHeader("X-Device-Token", deviceToken);

  String tempJson  = isnan(temp)  ? "null" : String(temp, 1);
  String humJson   = isnan(hum)   ? "null" : String(hum, 1);
  String lightJson = (isnan(light) || light < 0.0f) ? "null" : String(light, 1);

  String body = "{";
  body += "\"temperature\":"   + tempJson          + ",";
  body += "\"humidity\":"      + humJson           + ",";
  body += "\"co2_raw\":"       + String(co2)       + ",";
  body += "\"light_level\":"   + lightJson         + ",";
  body += "\"soil_moisture\":" + String(soil)      + ",";
  body += "\"soil_status\":\"" + soilStatus        + "\"";
  body += "}";

  Serial.println("📡 Sending to Laravel...");
  Serial.println("   Payload: " + body);

  int code = http.POST(body);
  Serial.printf("   Response: HTTP %d\n", code);
  if (code > 0) {
    Serial.println("   Body: " + http.getString());
  }
  http.end();

  return code >= 200 && code < 300;
}

void pollActuatorCommands() {
  WiFiClientSecure client;
  client.setInsecure();

  HTTPClient http;
  http.setTimeout(10000);
  http.begin(client, actuatorUrl);
  http.addHeader("Accept", "application/json");
  http.addHeader("X-Device-Token", deviceToken);

  Serial.println("🔁 Polling actuator commands...");

  int code = http.GET();
  if (code == 200) {
    String payload = http.getString();
    Serial.println("   Commands: " + payload);

    if (payload.indexOf("\"humidifier\":\"on\"") >= 0) {
      digitalWrite(RELAY_HUMIDIFIER, LOW);
      Serial.println("   💦 Humidifier (N3) → ON");
    } else if (payload.indexOf("\"humidifier\":\"off\"") >= 0) {
      digitalWrite(RELAY_HUMIDIFIER, HIGH);
      Serial.println("   💦 Humidifier (N3) → OFF");
    }

    if (payload.indexOf("\"led\":\"on\"") >= 0) {
      digitalWrite(RELAY_LED, LOW);
      Serial.println("   💡 LED (N2) → ON");
    } else if (payload.indexOf("\"led\":\"off\"") >= 0) {
      digitalWrite(RELAY_LED, HIGH);
      Serial.println("   💡 LED (N2) → OFF");
    }

  } else {
    Serial.printf("   ⚠️  HTTP %d — no commands\n", code);
  }
  http.end();
}
