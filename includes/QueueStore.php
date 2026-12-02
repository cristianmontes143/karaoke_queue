<?php
declare(strict_types=1);

class QueueStore
{
    private string $filePath;
    private array $config;

    public function __construct(array $config)
    {
        $this->config = $config;
        $this->filePath = $config['data_file'];

        $dir = dirname($this->filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        if (!file_exists($this->filePath)) {
            $this->writeInitialData();
        }
    }

    private function getDefaultData(): array
    {
        return [
            'settings' => [
                'party_title' => 'Karaoke Queue',
                'is_paused' => false,
                'fair_rotation' => true,
                'max_per_singer' => (int) ($this->config['default_max_per_singer'] ?? 5),
                'avg_song_minutes' => (int) ($this->config['avg_song_minutes'] ?? 4),
                'announcement' => 'Scan QR or search YouTube to add songs & react live!',
            ],
            'items' => [],
            'reactions' => [],
            'last_score' => null,
            'remote_cmd' => null,
            'updated_at' => (int) round(microtime(true) * 1000),
        ];
    }

    private function writeInitialData(): void
    {
        $this->withLock(function () {
            return $this->getDefaultData();
        }, true);
    }

    /**
     * Execute a read-modify-write callback under an exclusive file lock.
     */
    private function withLock(callable $callback, bool $init = false): array
    {
        $fp = fopen($this->filePath, 'c+');
        if ($fp === false) {
            throw new RuntimeException('Unable to open queue storage file.');
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                throw new RuntimeException('Unable to acquire storage lock.');
            }

            if ($init) {
                $data = $callback([]);
            } else {
                $raw = stream_get_contents($fp);
                $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
                if (!is_array($decoded) || !isset($decoded['items'], $decoded['settings'])) {
                    $decoded = $this->getDefaultData();
                }
                $data = $callback($decoded);
            }

            $data['updated_at'] = (int) round(microtime(true) * 1000);
            $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                throw new RuntimeException('Failed to encode queue JSON.');
            }

            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, $encoded);
            fflush($fp);

            return $data;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public function getState(string $clientToken = ''): array
    {
        $fp = fopen($this->filePath, 'r');
        if ($fp === false) {
            return $this->formatState($this->getDefaultData(), $clientToken);
        }

        try {
            flock($fp, LOCK_SH);
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
            if (!is_array($decoded) || !isset($decoded['items'], $decoded['settings'])) {
                return $this->formatState($this->getDefaultData(), $clientToken);
            }
            return $this->formatState($decoded, $clientToken);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function computeVideokeScore(array $song): array
    {
        $cheers = max(0, (int) ($song['cheers'] ?? 0));
        $base = random_int(82, 94);
        $bonus = min(10, $cheers * 2);
        $score = min(100, $base + $bonus);

        if ($score >= 98) {
            $label = 'LEGENDARY VOCALS! 👑';
        } elseif ($score >= 94) {
            $label = 'SUPERSTAR PERFORMANCE! 🌟';
        } elseif ($score >= 89) {
            $label = 'CROWD FAVORITE! 🔥';
        } else {
            $label = 'GREAT VIBES! 🎤';
        }

        return ['score' => $score, 'label' => $label];
    }

    public function formatState(array $data, string $clientToken = ''): array
    {
        $settings = array_merge([
            'party_title' => 'Karaoke Queue',
            'is_paused' => false,
            'fair_rotation' => true,
            'max_per_singer' => (int) ($this->config['default_max_per_singer'] ?? 5),
            'avg_song_minutes' => (int) ($this->config['avg_song_minutes'] ?? 4),
            'announcement' => 'Scan QR or search YouTube to add songs & react live!',
        ], is_array($data['settings'] ?? null) ? $data['settings'] : []);

        $nowSinging = null;
        $upcoming = [];
        $history = [];
        $singerCounts = [];
        $leaderMap = [];

        foreach ($data['items'] as $item) {
            $status = $item['status'] ?? 'queued';
            $itemToken = (string) ($item['client_token'] ?? '');
            $publicItem = $item;
            unset($publicItem['client_token']);
            $publicItem['can_cancel'] = ($status === 'queued' && $clientToken !== '' && $itemToken !== '' && hash_equals($itemToken, $clientToken));

            if ($status === 'singing' && $nowSinging === null) {
                $nowSinging = $publicItem;
            } elseif ($status === 'queued') {
                $upcoming[] = $publicItem;
                $singerKey = mb_strtolower(trim((string) ($item['singer'] ?? '')));
                if ($singerKey !== '') {
                    $singerCounts[$singerKey] = ($singerCounts[$singerKey] ?? 0) + 1;
                }
            } else {
                $history[] = $publicItem;
                if ($status === 'completed') {
                    $singerName = trim((string) ($item['singer'] ?? ''));
                    $sKey = mb_strtolower($singerName);
                    if ($sKey !== '') {
                        if (!isset($leaderMap[$sKey])) {
                            $leaderMap[$sKey] = [
                                'singer' => $singerName,
                                'songs_sung' => 0,
                                'best_score' => 0,
                                'score_sum' => 0,
                                'scored_count' => 0,
                                'total_reactions' => 0,
                            ];
                        }
                        $leaderMap[$sKey]['songs_sung']++;
                        $leaderMap[$sKey]['total_reactions'] += max(0, (int) ($item['cheers'] ?? 0));
                        $sc = (int) ($item['score'] ?? 0);
                        if ($sc > 0) {
                            $leaderMap[$sKey]['best_score'] = max($leaderMap[$sKey]['best_score'], $sc);
                            $leaderMap[$sKey]['score_sum'] += $sc;
                            $leaderMap[$sKey]['scored_count']++;
                        }
                    }
                }
            }
        }

        $leaderboard = [];
        foreach ($leaderMap as $entry) {
            $leaderboard[] = [
                'singer' => $entry['singer'],
                'songs_sung' => $entry['songs_sung'],
                'best_score' => $entry['best_score'],
                'avg_score' => $entry['scored_count'] > 0 ? (int) round($entry['score_sum'] / $entry['scored_count']) : 0,
                'total_reactions' => $entry['total_reactions'],
            ];
        }
        usort($leaderboard, static function (array $a, array $b): int {
            if ($b['best_score'] !== $a['best_score']) {
                return $b['best_score'] <=> $a['best_score'];
            }
            if ($b['total_reactions'] !== $a['total_reactions']) {
                return $b['total_reactions'] <=> $a['total_reactions'];
            }
            return $b['songs_sung'] <=> $a['songs_sung'];
        });

        // Most recently finished first for history
        usort($history, static function (array $a, array $b): int {
            return ((int) ($b['finished_at'] ?? $b['created_at'] ?? 0)) <=> ((int) ($a['finished_at'] ?? $a['created_at'] ?? 0));
        });

        $avgMinutes = max(1, (int) ($settings['avg_song_minutes'] ?? 4));
        $baseOffset = $nowSinging ? max(1, (int) ceil($avgMinutes / 2)) : 0;

        foreach ($upcoming as $idx => &$song) {
            $song['position'] = $idx + 1;
            $song['est_wait_min'] = $baseOffset + ($idx * $avgMinutes);
            $singerKey = mb_strtolower(trim((string) ($song['singer'] ?? '')));
            $song['singer_active_count'] = $singerCounts[$singerKey] ?? 1;
        }
        unset($song);

        $nowMs = (int) round(microtime(true) * 1000);
        $cutoffMs = $nowMs - 18000;
        $rawReactions = is_array($data['reactions'] ?? null) ? $data['reactions'] : [];
        $recentReactions = array_values(array_filter(
            $rawReactions,
            static fn($r): bool => is_array($r) && ((int) ($r['created_at_ms'] ?? 0)) >= $cutoffMs
        ));

        $lastScore = is_array($data['last_score'] ?? null) ? $data['last_score'] : null;
        if ($lastScore && ((int) ($lastScore['created_at_ms'] ?? 0)) < ($nowMs - 16000)) {
            $lastScore = null;
        }

        $remoteCmd = is_array($data['remote_cmd'] ?? null) ? $data['remote_cmd'] : null;
        if ($remoteCmd && ((int) ($remoteCmd['created_at_ms'] ?? 0)) < ($nowMs - 15000)) {
            $remoteCmd = null;
        }

        return [
            'settings' => $settings,
            'now_singing' => $nowSinging,
            'upcoming' => $upcoming,
            'history' => array_slice($history, 0, 50),
            'leaderboard' => array_slice($leaderboard, 0, 20),
            'reactions' => array_slice($recentReactions, -40),
            'last_score' => $lastScore,
            'remote_cmd' => $remoteCmd,
            'stats' => [
                'queued_count' => count($upcoming),
                'completed_count' => count(array_filter($history, static fn($h) => ($h['status'] ?? '') === 'completed')),
                'est_total_wait_min' => $baseOffset + (count($upcoming) * $avgMinutes),
            ],
            'updated_at' => $data['updated_at'] ?? $nowMs,
        ];
    }

    public static function extractYoutubeId(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $patterns = [
            '/(?:youtube\.com\/watch\?(?:.*&)?v=|youtu\.be\/|youtube\.com\/embed\/|youtube\.com\/shorts\/)([a-zA-Z0-9_-]{11})/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $url, $matches)) {
                return $matches[1];
            }
        }

        return '';
    }

    public function addSong(array $input, bool $isHost = false, string $clientToken = ''): array
    {
        $singer = trim((string) ($input['singer'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $artist = trim((string) ($input['artist'] ?? ''));
        $keyNote = trim((string) ($input['key_note'] ?? 'Original Key'));
        $youtubeUrl = trim((string) ($input['youtube_url'] ?? ''));
        $duration = trim((string) ($input['duration'] ?? ''));
        $forceQueue = !empty($input['force_queue']);
        $allowDuplicate = !empty($input['allow_duplicate']);
        $token = mb_substr(trim($clientToken !== '' ? $clientToken : (string) ($input['client_token'] ?? '')), 0, 64);

        if ($singer === '' || mb_strlen($singer) > 60) {
            throw new InvalidArgumentException('Please enter a singer name (1–60 characters).');
        }
        if ($title === '' || mb_strlen($title) > 140) {
            throw new InvalidArgumentException('Please enter a song title (1–140 characters).');
        }
        if (mb_strlen($artist) > 80) {
            $artist = mb_substr($artist, 0, 80);
        }
        if ($keyNote === '') {
            $keyNote = 'Original Key';
        } elseif (mb_strlen($keyNote) > 40) {
            $keyNote = mb_substr($keyNote, 0, 40);
        }

        $youtubeId = '';
        if ($youtubeUrl !== '') {
            $youtubeId = self::extractYoutubeId($youtubeUrl);
            if ($youtubeId === '') {
                throw new InvalidArgumentException('Please enter a valid YouTube URL (or leave it blank).');
            }
            $youtubeUrl = 'https://www.youtube.com/watch?v=' . $youtubeId;
        }

        $createdItem = null;
        $startedImmediately = false;
        $autoStartFirst = (bool) ($this->config['auto_start_first'] ?? true);

        $data = $this->withLock(function (array $data) use ($singer, $title, $artist, $keyNote, $youtubeUrl, $youtubeId, $duration, $isHost, $forceQueue, $allowDuplicate, $token, $autoStartFirst, &$createdItem, &$startedImmediately) {
            if (!$isHost && !empty($data['settings']['is_paused'])) {
                throw new RuntimeException('The karaoke queue is currently paused by the host.');
            }

            $now = time();
            $hasSinging = false;
            $singerKey = mb_strtolower($singer);
            $titleKey = mb_strtolower($title);
            $activeForSinger = 0;

            foreach ($data['items'] as $existing) {
                $st = $existing['status'] ?? '';
                if ($st === 'singing') {
                    $hasSinging = true;
                }
                if ($st === 'singing' || $st === 'queued') {
                    $exYt = (string) ($existing['youtube_id'] ?? '');
                    $exSinger = mb_strtolower(trim((string) ($existing['singer'] ?? '')));
                    $exTitle = mb_strtolower(trim((string) ($existing['title'] ?? '')));

                    if (!$allowDuplicate) {
                        if ($youtubeId !== '' && $exYt === $youtubeId) {
                            throw new RuntimeException('This YouTube karaoke track is already on stage or in the queue!');
                        }
                        if ($exSinger === $singerKey && $exTitle === $titleKey && ($now - (int) ($existing['created_at'] ?? 0)) < 30) {
                            throw new RuntimeException('You just added this song! Check the queue list.');
                        }
                    }

                    if ($st === 'queued' && $exSinger === $singerKey) {
                        $activeForSinger++;
                    }
                }
            }

            $maxPerSinger = (int) ($data['settings']['max_per_singer'] ?? 5);
            if (!$isHost && $maxPerSinger > 0 && $hasSinging && $activeForSinger >= $maxPerSinger) {
                throw new RuntimeException("Fair-play limit: {$singer} already has {$maxPerSinger} song(s) in the queue. Wait until one finishes!");
            }

            $shouldStartNow = $autoStartFirst && !$forceQueue && !$hasSinging;
            $startedImmediately = $shouldStartNow;

            $createdItem = [
                'id' => 'song_' . bin2hex(random_bytes(5)),
                'singer' => $singer,
                'title' => $title,
                'artist' => $artist !== '' ? $artist : 'Unknown Artist',
                'key_note' => $keyNote,
                'youtube_url' => $youtubeUrl,
                'youtube_id' => $youtubeId,
                'duration' => mb_substr($duration, 0, 16),
                'status' => $shouldStartNow ? 'singing' : 'queued',
                'cheers' => 0,
                'reaction_counts' => [],
                'client_token' => $token,
                'created_at' => $now,
                'started_at' => $shouldStartNow ? $now : null,
                'finished_at' => null,
            ];

            // Fair-play round-robin insertion when enabled
            $fairRotation = array_key_exists('fair_rotation', $data['settings'])
                ? (bool) $data['settings']['fair_rotation']
                : true;

            if (!$shouldStartNow && $fairRotation) {
                $myRound = $activeForSinger; // 0 = first queued song, 1 = second, etc.
                $seenRounds = [];
                $insertAt = null;
                foreach ($data['items'] as $idx => $existing) {
                    if (($existing['status'] ?? '') !== 'queued') {
                        continue;
                    }
                    $exKey = mb_strtolower(trim((string) ($existing['singer'] ?? '')));
                    $exRound = $seenRounds[$exKey] ?? 0;
                    $seenRounds[$exKey] = $exRound + 1;
                    if ($exRound > $myRound) {
                        $insertAt = $idx;
                        break;
                    }
                }

                if ($insertAt !== null) {
                    array_splice($data['items'], $insertAt, 0, [$createdItem]);
                } else {
                    $data['items'][] = $createdItem;
                }
            } else {
                $data['items'][] = $createdItem;
            }

            return $data;
        });

        $publicCreated = $createdItem;
        unset($publicCreated['client_token']);

        return [
            'item' => $publicCreated,
            'started_immediately' => $startedImmediately,
            'state' => $this->formatState($data, $token),
        ];
    }

    public function cancelOwnSong(string $id, string $clientToken): array
    {
        $clientToken = trim($clientToken);
        if ($clientToken === '') {
            throw new InvalidArgumentException('Client token missing.');
        }

        $data = $this->withLock(function (array $data) use ($id, $clientToken) {
            $removed = false;
            $newItems = [];
            foreach ($data['items'] as $item) {
                if (($item['id'] ?? '') === $id) {
                    if (($item['status'] ?? '') !== 'queued') {
                        throw new RuntimeException('Only waiting songs in the queue can be cancelled.');
                    }
                    $itemToken = (string) ($item['client_token'] ?? '');
                    if ($itemToken === '' || !hash_equals($itemToken, $clientToken)) {
                        throw new RuntimeException('You can only cancel songs that you added from this device.');
                    }
                    $removed = true;
                    continue;
                }
                $newItems[] = $item;
            }

            if (!$removed) {
                throw new InvalidArgumentException('Song not found in the queue.');
            }
            $data['items'] = $newItems;
            return $data;
        });

        return $this->formatState($data, $clientToken);
    }

    public function sendTvCommand(string $cmd, string $sender = '', ?int $value = null): array
    {
        $allowed = ['toggle_pause', 'play', 'pause', 'restart', 'vol_up', 'vol_down', 'mute', 'unmute'];
        $cmd = strtolower(trim($cmd));
        if (!in_array($cmd, $allowed, true)) {
            throw new InvalidArgumentException('Unknown TV remote command.');
        }

        $sender = mb_substr(trim($sender), 0, 32);
        $remoteCmd = null;

        $data = $this->withLock(function (array $data) use ($cmd, $sender, $value, &$remoteCmd) {
            $remoteCmd = [
                'id' => 'cmd_' . bin2hex(random_bytes(5)),
                'cmd' => $cmd,
                'sender' => $sender,
                'value' => $value,
                'created_at_ms' => (int) round(microtime(true) * 1000),
            ];
            $data['remote_cmd'] = $remoteCmd;
            return $data;
        });

        return [
            'remote_cmd' => $remoteCmd,
            'state' => $this->formatState($data),
        ];
    }

    /**
     * Advance to the next queued song ONLY if $currentId is still the song on stage.
     * Prevents double-advancing when multiple tabs/devices fire video-ended simultaneously.
     */
    public function advanceIfCurrent(string $currentId, bool $skipped = false, string $clientToken = ''): array
    {
        $advanced = false;
        $nextSong = null;
        $scoreEvent = null;

        $data = $this->withLock(function (array $data) use ($currentId, $skipped, &$advanced, &$nextSong, &$scoreEvent) {
            $now = time();
            $matchesCurrent = false;

            foreach ($data['items'] as &$item) {
                if (($item['status'] ?? '') === 'singing' && ($item['id'] ?? '') === $currentId) {
                    $item['status'] = $skipped ? 'skipped' : 'completed';
                    $item['finished_at'] = $now;
                    if (!$skipped) {
                        $scored = $this->computeVideokeScore($item);
                        $item['score'] = $scored['score'];
                        $item['score_label'] = $scored['label'];
                        $scoreEvent = [
                            'id' => 'sc_' . bin2hex(random_bytes(5)),
                            'song_id' => $item['id'],
                            'singer' => $item['singer'],
                            'title' => $item['title'],
                            'score' => $scored['score'],
                            'label' => $scored['label'],
                            'cheers' => (int) ($item['cheers'] ?? 0),
                            'created_at_ms' => (int) round(microtime(true) * 1000),
                        ];
                        $data['last_score'] = $scoreEvent;
                    }
                    $matchesCurrent = true;
                    break;
                }
            }
            unset($item);

            if (!$matchesCurrent) {
                return $data;
            }

            $advanced = true;
            foreach ($data['items'] as &$item) {
                if (($item['status'] ?? '') === 'queued') {
                    $item['status'] = 'singing';
                    $item['started_at'] = $now;
                    $nextSong = $item;
                    unset($nextSong['client_token']);
                    break;
                }
            }
            unset($item);

            return $data;
        });

        return [
            'advanced' => $advanced,
            'next_song' => $nextSong,
            'score_event' => $scoreEvent,
            'state' => $this->formatState($data, $clientToken),
        ];
    }

    public function cheerSong(string $id): array
    {
        $data = $this->withLock(function (array $data) use ($id) {
            $found = false;
            foreach ($data['items'] as &$item) {
                if (($item['id'] ?? '') === $id) {
                    $item['cheers'] = ((int) ($item['cheers'] ?? 0)) + 1;
                    $found = true;
                    break;
                }
            }
            unset($item);

            if (!$found) {
                throw new InvalidArgumentException('Song not found.');
            }
            return $data;
        });

        return $this->formatState($data);
    }

    public function addReaction(string $type, string $sender = '', string $message = ''): array
    {
        $allowed = [
            'fire' => '🔥',
            'clap' => '👏',
            'heart' => '❤️',
            'mic' => '🎤',
            'laugh' => '🤣',
            'rose' => '🌹',
            'star' => '⭐',
        ];

        $type = strtolower(trim($type));
        if (!isset($allowed[$type])) {
            $type = 'fire';
        }
        $emoji = $allowed[$type];
        $sender = mb_substr(trim($sender), 0, 32);
        $message = mb_substr(trim($message), 0, 60);

        $event = null;

        $data = $this->withLock(function (array $data) use ($type, $emoji, $sender, $message, &$event) {
            $nowMs = (int) round(microtime(true) * 1000);
            $cutoffMs = $nowMs - 18000;

            $currentSongId = '';
            foreach ($data['items'] as &$item) {
                if (($item['status'] ?? '') === 'singing') {
                    $currentSongId = (string) ($item['id'] ?? '');
                    $item['cheers'] = ((int) ($item['cheers'] ?? 0)) + 1;
                    if (!isset($item['reaction_counts']) || !is_array($item['reaction_counts'])) {
                        $item['reaction_counts'] = [];
                    }
                    $item['reaction_counts'][$type] = ((int) ($item['reaction_counts'][$type] ?? 0)) + 1;
                    break;
                }
            }
            unset($item);

            $existing = is_array($data['reactions'] ?? null) ? $data['reactions'] : [];
            $existing = array_values(array_filter(
                $existing,
                static fn($r): bool => is_array($r) && ((int) ($r['created_at_ms'] ?? 0)) >= $cutoffMs
            ));

            $event = [
                'id' => 'rx_' . bin2hex(random_bytes(5)),
                'song_id' => $currentSongId,
                'type' => $type,
                'emoji' => $emoji,
                'sender' => $sender,
                'message' => $message,
                'created_at_ms' => $nowMs,
            ];

            $existing[] = $event;
            $data['reactions'] = array_slice($existing, -40);
            return $data;
        });

        return [
            'reaction' => $event,
            'state' => $this->formatState($data),
        ];
    }

    public function nextSong(bool $markCurrentSkipped = false): array
    {
        $data = $this->withLock(function (array $data) use ($markCurrentSkipped) {
            $now = time();

            // Finish whoever is currently singing
            foreach ($data['items'] as &$item) {
                if (($item['status'] ?? '') === 'singing') {
                    $item['status'] = $markCurrentSkipped ? 'skipped' : 'completed';
                    $item['finished_at'] = $now;
                    if (!$markCurrentSkipped) {
                        $scored = $this->computeVideokeScore($item);
                        $item['score'] = $scored['score'];
                        $item['score_label'] = $scored['label'];
                        $data['last_score'] = [
                            'id' => 'sc_' . bin2hex(random_bytes(5)),
                            'song_id' => $item['id'],
                            'singer' => $item['singer'],
                            'title' => $item['title'],
                            'score' => $scored['score'],
                            'label' => $scored['label'],
                            'cheers' => (int) ($item['cheers'] ?? 0),
                            'created_at_ms' => (int) round(microtime(true) * 1000),
                        ];
                    }
                }
            }
            unset($item);

            // Start the first queued song
            foreach ($data['items'] as &$item) {
                if (($item['status'] ?? '') === 'queued') {
                    $item['status'] = 'singing';
                    $item['started_at'] = $now;
                    break;
                }
            }
            unset($item);

            return $data;
        });

        return $this->formatState($data);
    }

    public function finishCurrent(bool $skipped = false): array
    {
        $data = $this->withLock(function (array $data) use ($skipped) {
            $now = time();
            foreach ($data['items'] as &$item) {
                if (($item['status'] ?? '') === 'singing') {
                    $item['status'] = $skipped ? 'skipped' : 'completed';
                    $item['finished_at'] = $now;
                    if (!$skipped) {
                        $scored = $this->computeVideokeScore($item);
                        $item['score'] = $scored['score'];
                        $item['score_label'] = $scored['label'];
                        $data['last_score'] = [
                            'id' => 'sc_' . bin2hex(random_bytes(5)),
                            'song_id' => $item['id'],
                            'singer' => $item['singer'],
                            'title' => $item['title'],
                            'score' => $scored['score'],
                            'label' => $scored['label'],
                            'cheers' => (int) ($item['cheers'] ?? 0),
                            'created_at_ms' => (int) round(microtime(true) * 1000),
                        ];
                    }
                }
            }
            unset($item);
            return $data;
        });

        return $this->formatState($data);
    }

    public function startSpecific(string $id): array
    {
        $data = $this->withLock(function (array $data) use ($id) {
            $now = time();
            $targetExists = false;

            foreach ($data['items'] as $item) {
                if (($item['id'] ?? '') === $id) {
                    $targetExists = true;
                    break;
                }
            }

            if (!$targetExists) {
                throw new InvalidArgumentException('Song not found.');
            }

            foreach ($data['items'] as &$item) {
                if (($item['status'] ?? '') === 'singing' && ($item['id'] ?? '') !== $id) {
                    $item['status'] = 'completed';
                    $item['finished_at'] = $now;
                }
                if (($item['id'] ?? '') === $id) {
                    $item['status'] = 'singing';
                    $item['started_at'] = $now;
                    $item['finished_at'] = null;
                }
            }
            unset($item);

            return $data;
        });

        return $this->formatState($data);
    }

    public function moveQueuedSong(string $id, string $direction): array
    {
        $data = $this->withLock(function (array $data) use ($id, $direction) {
            $queuedIndices = [];
            foreach ($data['items'] as $idx => $item) {
                if (($item['status'] ?? '') === 'queued') {
                    $queuedIndices[] = $idx;
                }
            }

            $posInQueued = null;
            foreach ($queuedIndices as $qPos => $itemIdx) {
                if (($data['items'][$itemIdx]['id'] ?? '') === $id) {
                    $posInQueued = $qPos;
                    break;
                }
            }

            if ($posInQueued === null) {
                throw new InvalidArgumentException('Queued song not found.');
            }

            if ($direction === 'up' && $posInQueued > 0) {
                $idxA = $queuedIndices[$posInQueued];
                $idxB = $queuedIndices[$posInQueued - 1];
                [$data['items'][$idxA], $data['items'][$idxB]] = [$data['items'][$idxB], $data['items'][$idxA]];
            } elseif ($direction === 'down' && $posInQueued < count($queuedIndices) - 1) {
                $idxA = $queuedIndices[$posInQueued];
                $idxB = $queuedIndices[$posInQueued + 1];
                [$data['items'][$idxA], $data['items'][$idxB]] = [$data['items'][$idxB], $data['items'][$idxA]];
            } elseif ($direction === 'top' && $posInQueued > 0) {
                $targetIdx = $queuedIndices[$posInQueued];
                $targetItem = $data['items'][$targetIdx];
                array_splice($data['items'], $targetIdx, 1);
                $firstQueuedIdx = $queuedIndices[0];
                array_splice($data['items'], $firstQueuedIdx, 0, [$targetItem]);
            }

            return $data;
        });

        return $this->formatState($data);
    }

    public function editSong(string $id, array $input): array
    {
        $singer = trim((string) ($input['singer'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $artist = trim((string) ($input['artist'] ?? ''));
        $keyNote = trim((string) ($input['key_note'] ?? 'Original Key'));
        $youtubeUrl = trim((string) ($input['youtube_url'] ?? ''));

        if ($singer === '' || $title === '') {
            throw new InvalidArgumentException('Singer and song title are required.');
        }

        $youtubeId = '';
        if ($youtubeUrl !== '') {
            $youtubeId = self::extractYoutubeId($youtubeUrl);
            if ($youtubeId === '') {
                throw new InvalidArgumentException('Please enter a valid YouTube URL.');
            }
            $youtubeUrl = 'https://www.youtube.com/watch?v=' . $youtubeId;
        }

        $data = $this->withLock(function (array $data) use ($id, $singer, $title, $artist, $keyNote, $youtubeUrl, $youtubeId) {
            $found = false;
            foreach ($data['items'] as &$item) {
                if (($item['id'] ?? '') === $id) {
                    $item['singer'] = mb_substr($singer, 0, 60);
                    $item['title'] = mb_substr($title, 0, 100);
                    $item['artist'] = mb_substr($artist !== '' ? $artist : 'Unknown Artist', 0, 80);
                    $item['key_note'] = mb_substr($keyNote !== '' ? $keyNote : 'Original Key', 0, 40);
                    $item['youtube_url'] = $youtubeUrl;
                    $item['youtube_id'] = $youtubeId;
                    $found = true;
                    break;
                }
            }
            unset($item);

            if (!$found) {
                throw new InvalidArgumentException('Song not found.');
            }

            return $data;
        });

        return $this->formatState($data);
    }

    public function requeueSong(string $id): array
    {
        $data = $this->withLock(function (array $data) use ($id) {
            $source = null;
            foreach ($data['items'] as $item) {
                if (($item['id'] ?? '') === $id) {
                    $source = $item;
                    break;
                }
            }
            if ($source === null) {
                throw new InvalidArgumentException('Song not found.');
            }

            $copy = $source;
            $copy['id'] = 'song_' . bin2hex(random_bytes(5));
            $copy['status'] = 'queued';
            $copy['cheers'] = 0;
            $copy['created_at'] = time();
            $copy['started_at'] = null;
            $copy['finished_at'] = null;

            $data['items'][] = $copy;
            return $data;
        });

        return $this->formatState($data);
    }

    public function replaceSongVideo(string $id, string $youtubeUrl, string $artist = '', string $duration = '', string $clientToken = ''): array
    {
        $youtubeId = self::extractYoutubeId($youtubeUrl);
        if ($youtubeId === '') {
            throw new InvalidArgumentException('Valid YouTube URL required.');
        }
        $normalizedUrl = 'https://www.youtube.com/watch?v=' . $youtubeId;

        $data = $this->withLock(function (array $data) use ($id, $youtubeId, $normalizedUrl, $artist, $duration) {
            $found = false;
            foreach ($data['items'] as &$item) {
                if (($item['id'] ?? '') === $id) {
                    $item['youtube_id'] = $youtubeId;
                    $item['youtube_url'] = $normalizedUrl;
                    if ($artist !== '') {
                        $item['artist'] = mb_substr($artist, 0, 80);
                    }
                    if ($duration !== '') {
                        $item['duration'] = mb_substr($duration, 0, 16);
                    }
                    $found = true;
                    break;
                }
            }
            unset($item);

            if (!$found) {
                throw new InvalidArgumentException('Song not found.');
            }
            return $data;
        });

        return $this->formatState($data, $clientToken);
    }

    public function deleteSong(string $id): array
    {
        $data = $this->withLock(function (array $data) use ($id) {
            $before = count($data['items']);
            $data['items'] = array_values(array_filter(
                $data['items'],
                static fn(array $item): bool => ($item['id'] ?? '') !== $id
            ));

            if (count($data['items']) === $before) {
                throw new InvalidArgumentException('Song not found.');
            }
            return $data;
        });

        return $this->formatState($data);
    }

    public function updateSettings(array $input): array
    {
        $data = $this->withLock(function (array $data) use ($input) {
            if (isset($input['party_title'])) {
                $title = trim((string) $input['party_title']);
                if ($title !== '') {
                    $data['settings']['party_title'] = mb_substr($title, 0, 60);
                }
            }
            if (isset($input['announcement'])) {
                $data['settings']['announcement'] = mb_substr(trim((string) $input['announcement']), 0, 160);
            }
            if (array_key_exists('is_paused', $input)) {
                $data['settings']['is_paused'] = (bool) $input['is_paused'];
            }
            if (array_key_exists('fair_rotation', $input)) {
                $data['settings']['fair_rotation'] = (bool) $input['fair_rotation'];
            }
            if (isset($input['max_per_singer'])) {
                $max = (int) $input['max_per_singer'];
                $data['settings']['max_per_singer'] = max(0, min(20, $max));
            }
            if (isset($input['avg_song_minutes'])) {
                $mins = (int) $input['avg_song_minutes'];
                $data['settings']['avg_song_minutes'] = max(1, min(15, $mins));
            }
            return $data;
        });

        return $this->formatState($data);
    }

    public function clearHistory(): array
    {
        $data = $this->withLock(function (array $data) {
            $data['items'] = array_values(array_filter(
                $data['items'],
                static fn(array $item): bool => in_array($item['status'] ?? '', ['singing', 'queued'], true)
            ));
            return $data;
        });

        return $this->formatState($data);
    }

    public function resetQueue(): array
    {
        $data = $this->withLock(function (array $existing) {
            $fresh = $this->getDefaultData();
            if (!empty($existing['settings']['party_title'])) {
                $fresh['settings']['party_title'] = $existing['settings']['party_title'];
            }
            return $fresh;
        });

        return $this->formatState($data);
    }
}
