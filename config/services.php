<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'firebase' => [
        'database_url' => env('FIREBASE_DATABASE_URL'),
        // Path to the service account JSON downloaded from Firebase Console →
        // Project Settings → Service Accounts → Generate new private key.
        // Store it in storage/app/ and NEVER commit it to git.
        'service_account_path' => env('FIREBASE_SERVICE_ACCOUNT_PATH'),
    ],

    'semaphore' => [
        'api_key' => env('SEMAPHORE_API_KEY'),
        'sender_name' => env('SEMAPHORE_SENDER_NAME', 'MushroomIoT'),
    ],

    'camera' => [
        // Shared secret the ESP32-CAM sends in the X-Camera-Token header.
        'token' => env('CAMERA_TOKEN'),
    ],

    'device' => [
        // Shared secret the main ESP32 sends in the X-Device-Token header.
        'token' => env('DEVICE_TOKEN'),
    ],

    'vision' => [
        // 'yolo' (local offline YOLOv11 on host GPU/CPU) or 'gemini' (cloud Gemini API)
        'driver' => env('VISION_DRIVER', 'yolo'),
        'auto_analyze' => filter_var(env('VISION_AUTO_ANALYZE', true), FILTER_VALIDATE_BOOLEAN),
        // Calibrated from 84 cm inner chamber width spanning ~665 px at 800x600 SVGA
        'px_per_cm_at_800' => (float) env('VISION_PX_PER_CM', 7.92),
        'chamber_width_cm' => (float) env('VISION_CHAMBER_WIDTH_CM', 84.0),
        'yolo' => [
            'python' => env('YOLO_PYTHON_PATH', storage_path('app/yolo/.venv/bin/python')),
            'script' => resource_path('python/detect_mushrooms.py'),
            'model' => env('YOLO_MODEL_PATH', storage_path('app/yolo/best.pt')),
            'model_name' => env('YOLO_MODEL_NAME', 'yolo11s'),
            'conf' => (float) env('YOLO_CONF', 0.40),
            'iou' => (float) env('YOLO_IOU', 0.45),
            'imgsz' => (int) env('YOLO_IMGSZ', 800),
            'max_det' => (int) env('YOLO_MAX_DET', 6),
            'timeout_seconds' => (int) env('YOLO_TIMEOUT_SECONDS', 120),
        ],
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-4-hydrogen'),
        'fallback_models' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('GEMINI_FALLBACK_MODELS', '')),
        ))),
        'auto_analyze' => filter_var(env('VISION_AUTO_ANALYZE', true), FILTER_VALIDATE_BOOLEAN),
        // Calibrated from 84 cm inner chamber width spanning ~665 px at 800x600 SVGA
        'px_per_cm_at_800' => (float) env('VISION_PX_PER_CM', 7.92),
        'chamber_width_cm' => (float) env('VISION_CHAMBER_WIDTH_CM', 84.0),
        'timeout_seconds' => (int) env('GEMINI_TIMEOUT_SECONDS', 75),
        'retry_attempts' => max(1, (int) env('GEMINI_RETRY_ATTEMPTS', 3)),
        'retry_delay_seconds' => max(0, (int) env('GEMINI_RETRY_DELAY_SECONDS', 3)),
    ],

];
