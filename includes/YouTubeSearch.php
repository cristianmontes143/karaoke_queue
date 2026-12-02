<?php
declare(strict_types=1);

class YouTubeSearch
{
    private string $apiKey;
    private string $cacheFile;
    private int $cacheTtl;

    public function __construct(string $apiKey = '', string $cacheFile = '', int $cacheTtl = 86400)
    {
        $this->apiKey = trim($apiKey);
        $this->cacheFile = trim($cacheFile);
        $this->cacheTtl = max(60, $cacheTtl);
    }

    /**
     * Search YouTube for karaoke tracks and filter out videos that block embedding.
     * Uses a 24-hour file cache to save YouTube Data API quota on repeated searches.
     *
     * @param string[] $excludeIds Video IDs to skip (e.g. already failed to play)
     */
    public function search(string $query, bool $appendKaraoke = true, int $limit = 8, array $excludeIds = []): array
    {
        $query = trim($query);
        if ($query === '') {
            throw new InvalidArgumentException('Please enter a song or artist to search.');
        }

        $searchQuery = $query;
        if ($appendKaraoke && !preg_match('/\b(karaoke|instrumental|lyrics|sing[\s-]?along)\b/i', $query)) {
            $searchQuery .= ' karaoke';
        }

        $limit = max(1, min(15, $limit));
        $excludeMap = array_fill_keys(array_map('strval', $excludeIds), true);
        $cacheKey = mb_strtolower(preg_replace('/\s+/', ' ', $searchQuery) ?? $searchQuery);

        // Try 24-hour search cache first (saves YouTube API quota & loads instantly)
        $cachedResults = $this->readCache($cacheKey);
        if ($cachedResults !== null) {
            $filtered = empty($excludeMap)
                ? $cachedResults
                : array_values(array_filter(
                    $cachedResults,
                    static fn(array $v): bool => !isset($excludeMap[$v['video_id'] ?? ''])
                ));
            if (!empty($filtered)) {
                return [
                    'query' => $searchQuery,
                    'results' => array_slice($filtered, 0, $limit),
                    'cached' => true,
                ];
            }
        }

        // Fetch extra candidates so after removing non-embeddable videos we still have plenty
        $fetchCount = min(24, max($limit * 3, 16));

        if ($this->apiKey !== '') {
            $candidates = $this->searchViaApi($searchQuery, $fetchCount);
        } else {
            $candidates = $this->searchViaWeb($searchQuery, $fetchCount);
        }

        // Verify embeddability in parallel so videos with "Embedding disabled" don't appear
        $allPlayable = $this->filterEmbeddable($candidates, max($limit, 10));

        // Save verified playable results into cache
        if (!empty($allPlayable)) {
            $this->writeCache($cacheKey, $allPlayable);
        }

        // Drop excluded IDs for this specific request
        if (!empty($excludeMap)) {
            $allPlayable = array_values(array_filter(
                $allPlayable,
                static fn(array $v): bool => !isset($excludeMap[$v['video_id'] ?? ''])
            ));
        }

        return [
            'query' => $searchQuery,
            'results' => array_slice($allPlayable, 0, $limit),
            'cached' => false,
        ];
    }

    private function readCache(string $key): ?array
    {
        if ($this->cacheFile === '' || !file_exists($this->cacheFile)) {
            return null;
        }
        $fp = @fopen($this->cacheFile, 'r');
        if ($fp === false) {
            return null;
        }
        try {
            flock($fp, LOCK_SH);
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
            if (!is_array($decoded) || !isset($decoded[$key]) || !is_array($decoded[$key])) {
                return null;
            }
            $entry = $decoded[$key];
            if ((time() - (int) ($entry['saved_at'] ?? 0)) > $this->cacheTtl) {
                return null;
            }
            return is_array($entry['results'] ?? null) ? $entry['results'] : null;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function writeCache(string $key, array $results): void
    {
        if ($this->cacheFile === '') {
            return;
        }
        $dir = dirname($this->cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fp = @fopen($this->cacheFile, 'c+');
        if ($fp === false) {
            return;
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                return;
            }
            $raw = stream_get_contents($fp);
            $cache = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : [];
            if (!is_array($cache)) {
                $cache = [];
            }

            $now = time();
            // Prune expired entries
            foreach ($cache as $k => $v) {
                if (!is_array($v) || ($now - (int) ($v['saved_at'] ?? 0)) > $this->cacheTtl) {
                    unset($cache[$k]);
                }
            }

            $cache[$key] = [
                'saved_at' => $now,
                'results' => $results,
            ];

            // Keep cache capped at 150 most recent queries
            if (count($cache) > 150) {
                uasort($cache, static fn($a, $b) => ((int) ($b['saved_at'] ?? 0)) <=> ((int) ($a['saved_at'] ?? 0)));
                $cache = array_slice($cache, 0, 150, true);
            }

            $encoded = json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded !== false) {
                rewind($fp);
                ftruncate($fp, 0);
                fwrite($fp, $encoded);
                fflush($fp);
            }
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Check embeddability for a batch of candidate videos in parallel using YouTube's embed endpoint.
     */
    public function filterEmbeddable(array $candidates, int $limit): array
    {
        if (empty($candidates)) {
            return [];
        }

        if (!function_exists('curl_multi_init')) {
            return array_slice($candidates, 0, $limit);
        }

        // Check in batches of 12 to keep response fast (~300-600ms)
        $batch = array_slice($candidates, 0, min(count($candidates), max($limit + 8, 14)));
        $statuses = $this->checkEmbedBatch($batch);

        $playable = [];
        foreach ($batch as $video) {
            $vid = $video['video_id'];
            $status = $statuses[$vid] ?? 'unknown';
            if ($status === 'blocked') {
                continue;
            }
            $video['embeddable'] = ($status === 'ok');
            $playable[] = $video;
            if (count($playable) >= $limit) {
                break;
            }
        }

        return $playable;
    }

    public static function isEmbedHtmlBlocked(string $html): bool
    {
        if ($html === '') {
            return false;
        }

        $blockMarkers = [
            '"playableInEmbed":false',
            '"playableInEmbed": false',
            '"status":"UNPLAYABLE"',
            '"status": "UNPLAYABLE"',
            '"status":"LOGIN_REQUIRED"',
            '"status": "LOGIN_REQUIRED"',
            '"status":"ERROR"',
            '"status": "ERROR"',
            'Playback on other websites has been disabled',
            'Watch on YouTube',
            'UNPLAYABLE',
        ];

        // "Watch on YouTube" can appear in normal UI labels, so handle it specifically with error context
        $strictMarkers = array_slice($blockMarkers, 0, 9);
        foreach ($strictMarkers as $marker) {
            if (stripos($html, $marker) !== false) {
                return true;
            }
        }

        // Check embedded_player_response JSON status if present
        if (preg_match('/"playabilityStatus"\s*:\s*\{[^}]*"status"\s*:\s*"([^"]+)"/', $html, $m)) {
            if (strtoupper($m[1]) !== 'OK') {
                return true;
            }
        }

        return false;
    }

    private function checkEmbedBatch(array $videos): array
    {
        $runMulti = function (bool $verifySsl) use ($videos): array {
            $mh = curl_multi_init();
            $handles = [];

            foreach ($videos as $video) {
                $vid = $video['video_id'];
                $ch = curl_init('https://www.youtube.com/embed/' . rawurlencode($vid) . '?hl=en');
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 2,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_TIMEOUT => 5,
                    CURLOPT_ENCODING => '',
                    CURLOPT_SSL_VERIFYPEER => $verifySsl,
                    CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                    CURLOPT_HTTPHEADER => [
                        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                        'Accept-Language: en-US,en;q=0.9',
                    ],
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[$vid] = $ch;
            }

            $active = null;
            do {
                $mrc = curl_multi_exec($mh, $active);
                if ($active) {
                    curl_multi_select($mh, 0.2);
                }
            } while ($active && $mrc === CURLM_OK);

            $results = [];
            $sslFailureCount = 0;

            foreach ($handles as $vid => $ch) {
                $errno = curl_errno($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $body = curl_multi_getcontent($ch);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);

                if (in_array($errno, [60, 77], true)) {
                    $sslFailureCount++;
                    $results[$vid] = 'unknown';
                    continue;
                }

                if ($errno !== 0 || !is_string($body) || $body === '') {
                    $results[$vid] = 'unknown';
                    continue;
                }

                if ($httpCode >= 400 || self::isEmbedHtmlBlocked($body)) {
                    $results[$vid] = 'blocked';
                } else {
                    $results[$vid] = 'ok';
                }
            }

            curl_multi_close($mh);
            return [$results, $sslFailureCount];
        };

        [$results, $sslErrors] = $runMulti(true);
        if ($sslErrors > 0 && $sslErrors === count($videos)) {
            [$results] = $runMulti(false);
        }

        return $results;
    }

    private function httpGet(string $url, array $headers = []): string
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for YouTube search.');
        }

        $attempt = function (bool $verifySsl) use ($url, $headers): array {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_ENCODING => '',
                CURLOPT_SSL_VERIFYPEER => $verifySsl,
                CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                CURLOPT_HTTPHEADER => array_merge([
                    'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                    'Accept-Language: en-US,en;q=0.9',
                ], $headers),
            ]);
            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            return [$body, $errno, $error, $status];
        };

        [$body, $errno, $error, $status] = $attempt(true);

        // Local Windows/Laragon PHP often lacks curl.cainfo CA bundle (errno 60/77)
        if ($body === false && in_array($errno, [60, 77], true)) {
            [$body, $errno, $error, $status] = $attempt(false);
        }

        if ($body === false || $errno !== 0) {
            throw new RuntimeException('Could not reach YouTube right now: ' . $error);
        }

        if ($status >= 400) {
            throw new RuntimeException('YouTube returned HTTP ' . $status . '.');
        }

        return (string) $body;
    }

    private function searchViaApi(string $searchQuery, int $limit): array
    {
        $url = 'https://www.googleapis.com/youtube/v3/search?' . http_build_query([
            'part' => 'snippet',
            'type' => 'video',
            'videoEmbeddable' => 'true',
            'maxResults' => min(25, $limit),
            'q' => $searchQuery,
            'key' => $this->apiKey,
        ]);

        $raw = $this->httpGet($url, ['Accept: application/json']);
        $json = json_decode($raw, true);
        if (!is_array($json) || !isset($json['items']) || !is_array($json['items'])) {
            throw new RuntimeException('Unexpected response from YouTube API.');
        }

        $results = [];
        foreach ($json['items'] as $item) {
            $videoId = (string) ($item['id']['videoId'] ?? '');
            if (!preg_match('/^[a-zA-Z0-9_-]{11}$/', $videoId)) {
                continue;
            }
            $snippet = $item['snippet'] ?? [];
            $title = html_entity_decode((string) ($snippet['title'] ?? 'Untitled'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $channel = html_entity_decode((string) ($snippet['channelTitle'] ?? 'YouTube'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            $results[] = [
                'video_id' => $videoId,
                'title' => $title,
                'channel' => $channel,
                'duration' => '',
                'views' => '',
                'thumbnail' => 'https://i.ytimg.com/vi/' . $videoId . '/mqdefault.jpg',
                'url' => 'https://www.youtube.com/watch?v=' . $videoId,
            ];
        }

        return $results;
    }

    private function searchViaWeb(string $searchQuery, int $limit): array
    {
        $url = 'https://www.youtube.com/results?search_query=' . rawurlencode($searchQuery) . '&hl=en';
        $html = $this->httpGet($url);

        $jsonStr = $this->extractInitialDataJson($html);
        if ($jsonStr === null) {
            throw new RuntimeException('Could not parse YouTube search results.');
        }

        $data = json_decode($jsonStr, true);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid YouTube search payload.');
        }

        $results = [];
        $seen = [];
        $this->collectVideoRenderers($data, $results, $seen, $limit);

        return $results;
    }

    private function extractInitialDataJson(string $html): ?string
    {
        $markers = [
            'var ytInitialData = ',
            'window["ytInitialData"] = ',
            'ytInitialData = ',
        ];

        foreach ($markers as $marker) {
            $pos = strpos($html, $marker);
            if ($pos === false) {
                continue;
            }
            $start = strpos($html, '{', $pos + strlen($marker));
            if ($start === false) {
                continue;
            }

            $len = strlen($html);
            $depth = 0;
            $inString = false;
            $escape = false;

            for ($i = $start; $i < $len; $i++) {
                $ch = $html[$i];
                if ($inString) {
                    if ($escape) {
                        $escape = false;
                    } elseif ($ch === '\\') {
                        $escape = true;
                    } elseif ($ch === '"') {
                        $inString = false;
                    }
                    continue;
                }

                if ($ch === '"') {
                    $inString = true;
                } elseif ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return substr($html, $start, $i - $start + 1);
                    }
                }
            }
        }

        return null;
    }

    private function collectVideoRenderers(array $node, array &$results, array &$seen, int $limit): void
    {
        if (count($results) >= $limit) {
            return;
        }

        if (isset($node['videoRenderer']) && is_array($node['videoRenderer'])) {
            $vr = $node['videoRenderer'];
            $videoId = (string) ($vr['videoId'] ?? '');
            if (preg_match('/^[a-zA-Z0-9_-]{11}$/', $videoId) && !isset($seen[$videoId])) {
                $title = $this->readText($vr['title'] ?? null);
                $channel = $this->readText($vr['ownerText'] ?? ($vr['longBylineText'] ?? null));
                $duration = $this->readText($vr['lengthText'] ?? null);
                $views = $this->readText($vr['shortViewCountText'] ?? ($vr['viewCountText'] ?? null));

                // Skip live streams (no duration)
                if ($title !== '' && $duration !== '') {
                    $seen[$videoId] = true;
                    $results[] = [
                        'video_id' => $videoId,
                        'title' => $title,
                        'channel' => $channel !== '' ? $channel : 'YouTube',
                        'duration' => $duration,
                        'views' => $views,
                        'thumbnail' => 'https://i.ytimg.com/vi/' . $videoId . '/mqdefault.jpg',
                        'url' => 'https://www.youtube.com/watch?v=' . $videoId,
                    ];
                }
            }
            return;
        }

        foreach ($node as $value) {
            if (is_array($value)) {
                $this->collectVideoRenderers($value, $results, $seen, $limit);
                if (count($results) >= $limit) {
                    return;
                }
            }
        }
    }

    private function readText($field): string
    {
        if (!is_array($field)) {
            return '';
        }
        if (isset($field['simpleText']) && is_string($field['simpleText'])) {
            return trim($field['simpleText']);
        }
        if (isset($field['runs']) && is_array($field['runs'])) {
            $parts = [];
            foreach ($field['runs'] as $run) {
                if (isset($run['text']) && is_string($run['text'])) {
                    $parts[] = $run['text'];
                }
            }
            return trim(implode('', $parts));
        }
        return '';
    }
}
