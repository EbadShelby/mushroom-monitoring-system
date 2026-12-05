<?php

namespace App\Services;

use App\Models\ActuatorLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FirebaseService
{
    public const ACTUATORS_CACHE_KEY = 'firebase_actuators_state';

    public const ACTUATORS_FRESH_CACHE_KEY = 'firebase_actuators_fresh';

    public const ACTUATORS_DIRTY_CACHE_KEY = 'firebase_actuators_dirty';

    private const KNOWN_ACTUATORS = ['humidifier', 'led'];

    private string $baseUrl;

    private ?string $serviceAccountPath;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.firebase.database_url'), '/');
        $this->serviceAccountPath = config('services.firebase.service_account_path')
            ? base_path((string) config('services.firebase.service_account_path'))
            : null;
    }

    /**
     * Push the latest sensor readings to Firebase (merges fields, does not delete others).
     *
     * @param  array<string, mixed>  $data
     */
    public function updateSensors(array $data): void
    {
        $this->patch('/sensors', $data);
    }

    /**
     * Set a single actuator state ("on" or "off") in Firebase and persist it in
     * the local cache so intermittent Firebase timeouts never revert relays to
     * "off" on the next ESP32 poll.
     */
    public function setActuator(string $actuator, string $state): void
    {
        $cached = Cache::get(self::ACTUATORS_CACHE_KEY);
        $states = is_array($cached) ? $cached : $this->latestLoggedActuatorStates();
        $states[$actuator] = $state;

        Cache::forever(self::ACTUATORS_CACHE_KEY, $states);
        Cache::put(self::ACTUATORS_FRESH_CACHE_KEY, $states, now()->addMinutes(5));

        if (! $this->put("/actuators/{$actuator}", $state)) {
            Cache::forever(self::ACTUATORS_DIRTY_CACHE_KEY, true);
        }
    }

    /**
     * Read the current actuator commands.
     *
     * Serves from a short-lived local cache first (all actuator writes flow
     * through Laravel) so the ESP32's 10-second polling loop doesn't stall on
     * repeated Firebase round-trips. When refreshing from Firebase, falls back
     * to the last known cached state or the latest ActuatorLog rows in MySQL if
     * Firebase is unreachable, and re-pushes locally updated states if an
     * earlier Firebase write failed.
     *
     * @return array<string, string>
     */
    public function getActuators(int $timeoutSeconds = 5): array
    {
        $fresh = Cache::get(self::ACTUATORS_FRESH_CACHE_KEY);

        if (is_array($fresh) && $fresh !== []) {
            return $fresh;
        }

        $cached = Cache::get(self::ACTUATORS_CACHE_KEY);

        if (Cache::get(self::ACTUATORS_DIRTY_CACHE_KEY) === true && is_array($cached) && $cached !== []) {
            if ($this->patch('/actuators', $cached)) {
                Cache::forget(self::ACTUATORS_DIRTY_CACHE_KEY);
                Cache::put(self::ACTUATORS_FRESH_CACHE_KEY, $cached, now()->addMinutes(5));
            } else {
                Cache::put(self::ACTUATORS_FRESH_CACHE_KEY, $cached, now()->addSeconds(30));
            }

            return $cached;
        }

        $response = $this->get('/actuators', $timeoutSeconds);

        if (is_array($response) && $response !== []) {
            Cache::forever(self::ACTUATORS_CACHE_KEY, $response);
            Cache::put(self::ACTUATORS_FRESH_CACHE_KEY, $response, now()->addMinutes(5));

            return $response;
        }

        $fallback = $cached;

        if (! is_array($fallback) || $fallback === []) {
            $fallback = $this->latestLoggedActuatorStates();

            if ($fallback !== []) {
                Cache::forever(self::ACTUATORS_CACHE_KEY, $fallback);
            }
        }

        if ($fallback !== []) {
            // Short cooldown so we don't hammer a struggling connection every 10s
            Cache::put(self::ACTUATORS_FRESH_CACHE_KEY, $fallback, now()->addSeconds(30));

            return $fallback;
        }

        return [];
    }

    /**
     * Reconstruct the last commanded state for each actuator from MySQL logs.
     *
     * @return array<string, string>
     */
    private function latestLoggedActuatorStates(): array
    {
        $states = [];

        foreach (self::KNOWN_ACTUATORS as $actuator) {
            $latestAction = ActuatorLog::query()
                ->where('actuator', $actuator)
                ->orderByDesc('triggered_at')
                ->orderByDesc('id')
                ->value('action');

            if (in_array($latestAction, ['on', 'off'], true)) {
                $states[$actuator] = $latestAction;
            }
        }

        return $states;
    }

    // ─── OAuth 2.0 token (service account) ───────────────────────────────────

    /**
     * Returns a short-lived Bearer token for the Firebase Realtime Database scope.
     * Cached for 55 minutes (tokens expire in 60 min).
     */
    private function accessToken(): ?string
    {
        if (! $this->serviceAccountPath || ! file_exists($this->serviceAccountPath)) {
            Log::warning('Firebase service account JSON not found — unauthenticated request will be sent', [
                'path' => $this->serviceAccountPath,
            ]);

            return null;
        }

        $cachedToken = Cache::get('firebase_access_token');

        if (is_string($cachedToken) && $cachedToken !== '') {
            return $cachedToken;
        }

        $fileContents = file_get_contents($this->serviceAccountPath);

        if ($fileContents === false) {
            Log::error('Firebase service account JSON could not be read');

            return null;
        }

        $sa = json_decode($fileContents, true);

        $now = time();
        $payload = [
            'iss' => $sa['client_email'],
            'sub' => $sa['client_email'],
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
            'scope' => 'https://www.googleapis.com/auth/firebase.database https://www.googleapis.com/auth/userinfo.email',
        ];

        $headerJson = json_encode(['alg' => 'RS256', 'typ' => 'JWT']);
        $payloadJson = json_encode($payload);

        if ($headerJson === false || $payloadJson === false) {
            Log::error('Firebase JWT JSON encoding failed');

            return null;
        }

        $header = $this->base64url($headerJson);
        $body = $this->base64url($payloadJson);
        $signingInput = "{$header}.{$body}";

        $privateKey = openssl_pkey_get_private($sa['private_key']);

        if ($privateKey === false) {
            Log::error('Firebase private key could not be loaded');

            return null;
        }

        openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        $jwt = "{$signingInput}.".$this->base64url($signature);

        try {
            $response = Http::asForm()
                ->connectTimeout(3)
                ->timeout(6)
                ->post('https://oauth2.googleapis.com/token', [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);
        } catch (\Throwable $e) {
            Log::error('Firebase OAuth token request exception', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            Log::error('Firebase OAuth token exchange failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $token = $response->json('access_token');

        if (is_string($token) && $token !== '') {
            Cache::put('firebase_access_token', $token, now()->addMinutes(55));

            return $token;
        }

        return null;
    }

    private function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    // ─── HTTP helpers ─────────────────────────────────────────────────────────

    private function url(string $path): string
    {
        return "{$this->baseUrl}{$path}.json";
    }

    /** @return array<string, string>|null */
    private function headers(): ?array
    {
        $requiresAuth = $this->serviceAccountPath && file_exists($this->serviceAccountPath);
        $token = $this->accessToken();

        if ($requiresAuth && $token === null) {
            return null;
        }

        return array_filter([
            'Content-Type' => 'application/json',
            'Authorization' => $token ? "Bearer {$token}" : null,
        ]);
    }

    /**
     * PATCH — merges fields without deleting existing keys.
     *
     * @param  array<string, mixed>  $data
     */
    private function patch(string $path, array $data): bool
    {
        try {
            $headers = $this->headers();

            if ($headers === null) {
                return false;
            }

            $response = Http::connectTimeout(3)
                ->timeout(5)
                ->withHeaders($headers)
                ->patch($this->url($path), $data);

            if ($response->successful()) {
                return true;
            }

            Log::warning('Firebase PATCH failed', [
                'path' => $path,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Firebase PATCH exception', ['path' => $path, 'error' => $e->getMessage()]);
        }

        return false;
    }

    /**
     * PUT — overwrites the node at the given path.
     */
    private function put(string $path, mixed $data): bool
    {
        try {
            $headers = $this->headers();

            if ($headers === null) {
                return false;
            }

            $response = Http::connectTimeout(3)
                ->timeout(5)
                ->withHeaders($headers)
                ->put($this->url($path), $data);

            if ($response->successful()) {
                return true;
            }

            Log::warning('Firebase PUT failed', [
                'path' => $path,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Firebase PUT exception', ['path' => $path, 'error' => $e->getMessage()]);
        }

        return false;
    }

    /**
     * GET — reads data from Firebase.
     */
    private function get(string $path, int $timeoutSeconds = 5): mixed
    {
        try {
            $headers = $this->headers();

            if ($headers === null) {
                return null;
            }

            $response = Http::connectTimeout(min(3, $timeoutSeconds))
                ->timeout($timeoutSeconds)
                ->withHeaders($headers)
                ->get($this->url($path));

            if ($response->successful()) {
                return $response->json();
            }

            Log::warning('Firebase GET failed', [
                'path' => $path,
                'status' => $response->status(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Firebase GET exception', ['path' => $path, 'error' => $e->getMessage()]);
        }

        return null;
    }
}
