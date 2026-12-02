<?php
declare(strict_types=1);

$env = static function (string $key, string $default = ''): string {
    $val = getenv($key);
    if ($val === false || trim($val) === '') {
        return $default;
    }
    return trim($val);
};

$dataDir = rtrim($env('DATA_DIR', __DIR__ . '/data'), '/\\');

return [
    'app_name' => $env('APP_NAME', 'NeonMic Karaoke'),
    'host_pin' => $env('HOST_PIN', '1234'), // Set HOST_PIN in Render Environment Variables
    'data_file' => $dataDir . '/queue.json',
    'avg_song_minutes' => 4,
    'default_max_per_singer' => 5,
    'auto_start_first' => true, // Automatically start playing when queue is idle
    'youtube_api_key' => $env('YOUTUBE_API_KEY', ''), // Recommended on Render (YouTube Data API v3 key)
];
