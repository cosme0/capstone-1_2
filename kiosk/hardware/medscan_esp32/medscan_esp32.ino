/*
  MedScan Kiosk - ESP32 dispenser (Wi-Fi)

  Libraries (Library Manager): WiFi (built in), HTTPClient (built in),
  ArduinoJson (Benoit Blanchon, version 6.x).

  Wiring (A4988 / DRV8825 driver):
    STEP   -> GPIO 26
    DIR    -> GPIO 27
    ENABLE -> GPIO 25 (LOW = driver on)
    IR break-beam OUT -> GPIO 34 (input only; a pill blocks the beam -> HIGH)

  Change WIFI_SSID, WIFI_PASSWORD and KIOSK_URL below. KIOSK_URL must
  point to the PHP server on your PC, for example:
    http://192.168.1.20:8000/api/arduino/next.php?token=medscan-demo-token
*/

#include <WiFi.h>
#include <HTTPClient.h>
#include <ArduinoJson.h>

const char* WIFI_SSID = "YOUR_WIFI";
const char* WIFI_PASSWORD = "YOUR_PASSWORD";
const char* KIOSK_URL = "http://192.168.1.20:8000/api/arduino/next.php?token=medscan-demo-token";
const char* ACK_URL = "http://192.168.1.20:8000/api/arduino/ack.php";
const char* ARDUINO_TOKEN = "medscan-demo-token";

const int PIN_STEP = 26;
const int PIN_DIR = 27;
const int PIN_ENABLE = 25;
const int PIN_SENSOR = 34;

const int STEPS_PER_PILL = 200;
const unsigned long STEP_DELAY_US = 1200;
const unsigned long PILL_TIMEOUT_MS = 5000;
const int MAX_ATTEMPTS = 3;
const unsigned long POLL_INTERVAL_MS = 1000;

unsigned long lastPoll = 0;

void setup() {
  Serial.begin(115200);
  pinMode(PIN_STEP, OUTPUT);
  pinMode(PIN_DIR, OUTPUT);
  pinMode(PIN_ENABLE, OUTPUT);
  pinMode(PIN_SENSOR, INPUT);
  digitalWrite(PIN_ENABLE, LOW);

  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  Serial.print("Connecting to Wi-Fi");
  while (WiFi.status() != WL_CONNECTED) {
    delay(500);
    Serial.print(".");
  }
  Serial.println();
  Serial.print("Ready. IP: ");
  Serial.println(WiFi.localIP());
}

void loop() {
  if (WiFi.status() != WL_CONNECTED) {
    WiFi.reconnect();
    delay(1000);
    return;
  }

  if (millis() - lastPoll < POLL_INTERVAL_MS) return;
  lastPoll = millis();

  String payload;
  int code = getJson(KIOSK_URL, payload);
  if (code != 200) return;

  StaticJsonDocument<256> doc;
  if (deserializeJson(doc, payload) != DeserializationError::Ok) return;

  String id = doc["id"] | "";
  String slot = doc["slot"] | "";
  int qty = doc["qty"] | 0;
  if (id.length() == 0 || qty < 1 || qty > 20) return;

  Serial.printf("Dispense %s from %s, qty %d\n", id.c_str(), slot.c_str(), qty);
  int dispensed = dispensePills(qty);
  bool ok = dispensed == qty;

  postAck(id, ok ? "ok" : "jam", dispensed);
}

int getJson(const String& url, String& out) {
  HTTPClient http;
  http.begin(url);
  http.addHeader("X-Kiosk-Token", ARDUINO_TOKEN);
  int code = http.GET();
  if (code == 200) out = http.getString();
  http.end();
  return code;
}

void postAck(const String& id, const char* result, int count) {
  HTTPClient http;
  http.begin(ACK_URL);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Kiosk-Token", ARDUINO_TOKEN);

  StaticJsonDocument<192> doc;
  doc["id"] = id;
  doc["result"] = result;
  doc["sensor_count"] = count;
  String body;
  serializeJson(doc, body);

  int code = http.POST(body);
  Serial.printf("Ack %s -> HTTP %d\n", result, code);
  http.end();
}

int dispensePills(int qty) {
  int counted = 0;
  int attempt = 0;

  while (counted < qty && attempt < MAX_ATTEMPTS) {
    attempt++;
    unsigned long start = millis();
    bool seen = false;

    while (millis() - start < PILL_TIMEOUT_MS) {
      if (digitalRead(PIN_SENSOR) == HIGH) {
        seen = true;
        break;
      }
      digitalWrite(PIN_STEP, HIGH);
      delayMicroseconds(STEP_DELAY_US);
      digitalWrite(PIN_STEP, LOW);
      delayMicroseconds(STEP_DELAY_US);
    }

    if (seen) {
      counted++;
      delay(250);
    }
  }
  return counted;
}
