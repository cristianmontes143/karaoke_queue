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
    'data_dir' => $dataDir,
    'data_file' => $dataDir . '/queue.json',
    'yt_cache_file' => $dataDir . '/yt_cache.json',
    'yt_cache_ttl' => 86400, // 24 hours search cache to save YouTube API quota
    'avg_song_minutes' => 4,
    'default_max_per_singer' => 5,
    'auto_start_first' => true,
    'youtube_api_key' => $env('YOUTUBE_API_KEY', ''),
];
