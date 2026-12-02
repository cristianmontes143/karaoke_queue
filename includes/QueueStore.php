<?php
declare(strict_types=1);

class QueueStore
{
    private string $filePath;
    private array $config;
    private string $roomCode;

    public static function sanitizeRoomCode(string $raw): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', trim($raw)) ?? '');
        $clean = trim($clean, '-');
        if ($clean === '' || $clean === 'MAIN' || strlen($clean) < 2) {
            return 'MAIN';
        }
        return substr($clean, 0, 20);
    }

    public function __construct(array $config, string $roomCode = '')
    {
        $this->config = $config;
        $this->roomCode = self::sanitizeRoomCode($roomCode);

        if ($this->roomCode === 'MAIN') {
            $this->filePath = $config['data_file'];
        } else {
            $baseDir = rtrim((string) ($config['data_dir'] ?? dirname((string) $config['data_file'])), '/\\');
            $this->filePath = $baseDir . '/rooms/room_' . $this->roomCode . '.json';
        }

        $dir = dirname($this->filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        if (!file_exists($this->filePath)) {
            $this->writeInitialData();
        }
    }

    public function getRoomCode(): string
    {
        return $this->roomCode;
    }

    private function getDefaultData(): array
    {
        $defaultTitle = $this->roomCode === 'MAIN' ? 'Karaoke Queue' : 'Room ' . $this->roomCode . ' Karaoke';
        return [
            'settings' => [
                'party_title' => $defaultTitle,
                'theme' => 'neon',
                'is_paused' => false,
                'fair_rotation' => true,
                'lock_guest_controls' => false,
                'skip_vote_threshold' => 3,
                'max_per_singer' => (int) ($this->config['default_max_per_singer'] ?? 5),
                'avg_song_minutes' => (int) ($this->config['avg_song_minutes'] ?? 4),
                'announcement' => 'Scan QR or search YouTube to add songs & react live!',
            ],
            'items' => [],
            'reactions' => [],
            'sfx' => [],
            'last_score' => null,
            'remote_cmd' => null,
            'broadcast' => null,
            'playback' => null,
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

    public function getState(string $clientToken = '', bool $isHost = false): array
    {
        $fp = fopen($this->filePath, 'r');
        if ($fp === false) {
            return $this->formatState($this->getDefaultData(), $clientToken, $isHost);
        }

        try {
            flock($fp, LOCK_SH);
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
            if (!is_array($decoded) || !isset($decoded['items'], $decoded['settings'])) {
                return $this->formatState($this->getDefaultData(), $clientToken, $isHost);
            }
            return $this->formatState($decoded, $clientToken, $isHost);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function canControlStageData(array $data, bool $isHost, string $clientToken): bool
    {
        if ($isHost) {
            return true;
        }
        $locked = !empty($data['settings']['lock_guest_controls']);
        if (!$locked) {
            return true;
        }
        if ($clientToken === '') {
            return false;
        }
        foreach ($data['items'] as $item) {
            if (($item['status'] ?? '') === 'singing') {
                $itemToken = (string) ($item['client_token'] ?? '');
                return $itemToken !== '' && hash_equals($itemToken, $clientToken);
            }
        }
        return false;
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

    public function formatState(array $data, string $clientToken = '', bool $isHost = false): array
    {
        $settings = array_merge([
            'party_title' => $this->roomCode === 'MAIN' ? 'Karaoke Queue' : 'Room ' . $this->roomCode . ' Karaoke',
            'theme' => 'neon',
            'is_paused' => false,
            'fair_rotation' => true,
            'lock_guest_controls' => false,
            'skip_vote_threshold' => 3,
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
            $skipVoters = is_array($item['skip_voters'] ?? null) ? $item['skip_voters'] : [];
            $publicItem = $item;
            unset($publicItem['client_token'], $publicItem['skip_voters']);
            $publicItem['can_cancel'] = ($status === 'queued' && $clientToken !== '' && $itemToken !== '' && hash_equals($itemToken, $clientToken));
            $publicItem['skip_votes_count'] = count($skipVoters);
            $publicItem['has_voted_skip'] = ($clientToken !== '' && in_array($clientToken, $skipVoters, true));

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

        $sfxCutoffMs = $nowMs - 12000;
        $rawSfx = is_array($data['sfx'] ?? null) ? $data['sfx'] : [];
        $recentSfx = array_values(array_filter(
            $rawSfx,
            static fn($s): bool => is_array($s) && ((int) ($s['created_at_ms'] ?? 0)) >= $sfxCutoffMs
        ));

        $playback = is_array($data['playback'] ?? null) ? $data['playback'] : null;
        if ($nowSinging) {
            if (!$playback || ($playback['song_id'] ?? '') !== ($nowSinging['id'] ?? '')) {
                $startedMs = ((int) ($nowSinging['started_at'] ?? time())) * 1000;
                $playback = [
                    'song_id' => $nowSinging['id'],
                    'is_playing' => true,
                    'position' => 0.0,
                    'updated_at_ms' => $startedMs,
                    'rev' => 'pb_init_' . $nowSinging['id'],
                    'by' => '',
                ];
            }
        } else {
            $playback = null;
        }

        $completedHistory = array_values(array_filter($history, static fn($h) => ($h['status'] ?? '') === 'completed'));
        $highestScoreSong = null;
        $mostReactedSong = null;
        $totalReactions = 0;

        foreach ($completedHistory as $h) {
            $ch = max(0, (int) ($h['cheers'] ?? 0));
            $sc = max(0, (int) ($h['score'] ?? 0));
            $totalReactions += $ch;
            if ($sc > 0 && ($highestScoreSong === null || $sc > $highestScoreSong['score'])) {
                $highestScoreSong = [
                    'singer' => $h['singer'] ?? '',
                    'title' => $h['title'] ?? '',
                    'score' => $sc,
                ];
            }
            if ($ch > 0 && ($mostReactedSong === null || $ch > $mostReactedSong['cheers'])) {
                $mostReactedSong = [
                    'singer' => $h['singer'] ?? '',
                    'title' => $h['title'] ?? '',
                    'cheers' => $ch,
                ];
            }
        }
        if ($nowSinging) {
            $totalReactions += max(0, (int) ($nowSinging['cheers'] ?? 0));
        }

        $recap = [
            'total_songs' => count($completedHistory),
            'unique_singers' => count($leaderboard),
            'total_reactions' => $totalReactions,
            'top_singers' => array_slice($leaderboard, 0, 3),
            'highest_score_song' => $highestScoreSong,
            'most_reacted_song' => $mostReactedSong,
        ];

        $broadcast = is_array($data['broadcast'] ?? null) ? $data['broadcast'] : null;
        if ($broadcast && ((int) ($broadcast['created_at_ms'] ?? 0)) < ($nowMs - 14000)) {
            $broadcast = null;
        }

        return [
            'room' => $this->roomCode,
            'can_control_stage' => $this->canControlStageData($data, $isHost, $clientToken),
            'settings' => $settings,
            'now_singing' => $nowSinging,
            'upcoming' => $upcoming,
            'history' => array_slice($history, 0, 50),
            'leaderboard' => array_slice($leaderboard, 0, 20),
            'recap' => $recap,
            'reactions' => array_slice($recentReactions, -40),
            'sfx' => array_slice($recentSfx, -12),
            'last_score' => $lastScore,
            'remote_cmd' => $remoteCmd,
            'broadcast' => $broadcast,
            'playback' => $playback,
            'server_time_ms' => $nowMs,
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
        $duetOpen = !empty($input['duet_open']) || mb_strtolower($keyNote) === 'duet';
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

        $data = $this->withLock(function (array $data) use ($singer, $title, $artist, $keyNote, $youtubeUrl, $youtubeId, $duration, $duetOpen, $isHost, $forceQueue, $allowDuplicate, $token, $autoStartFirst, &$createdItem, &$startedImmediately) {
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
                'duet_open' => $duetOpen,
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

            if ($shouldStartNow) {
                $this->resetPlaybackForSong($data, $createdItem, $singer);
            }

            return $data;
        });

        $publicCreated = $createdItem;
        unset($publicCreated['client_token']);

        return [
            'item' => $publicCreated,
            'started_immediately' => $startedImmediately,
            'state' => $this->formatState($data, $token, $isHost),
        ];
    }

    public function joinDuet(string $id, string $partnerName, string $clientToken = '', bool $isHost = false): array
    {
        $partnerName = mb_substr(trim($partnerName), 0, 36);
        if ($partnerName === '') {
            throw new InvalidArgumentException('Please enter your name first to join the duet.');
        }

        $joinedSong = null;

        $data = $this->withLock(function (array $data) use ($id, $partnerName, &$joinedSong) {
            $found = false;
            foreach ($data['items'] as &$item) {
                if (($item['id'] ?? '') === $id) {
                    $found = true;
                    if (!in_array($item['status'] ?? '', ['queued', 'singing'], true)) {
                        throw new RuntimeException('This song is no longer active.');
                    }
                    if (empty($item['duet_open'])) {
                        throw new RuntimeException('This duet already has a partner!');
                    }
                    $curSinger = trim((string) ($item['singer'] ?? ''));
                    if (mb_strtolower($curSinger) === mb_strtolower($partnerName)) {
                        throw new RuntimeException('You are already singing this song!');
                    }
                    $item['singer'] = mb_substr($curSinger . ' & ' . $partnerName, 0, 60);
                    $item['duet_open'] = false;
                    $item['duet_partner'] = $partnerName;
                    if (stripos((string) ($item['key_note'] ?? ''), 'duet') === false) {
                        $item['key_note'] = 'Duet';
                    }
                    $joinedSong = $item;
                    unset($joinedSong['client_token']);
                    break;
                }
            }
            unset($item);

            if (!$found) {
                throw new InvalidArgumentException('Song not found.');
            }
            return $data;
        });

        return [
            'item' => $joinedSong,
            'state' => $this->formatState($data, $clientToken, $isHost),
        ];
    }

    public function reorderQueue(array $orderedIds): array
    {
        $data = $this->withLock(function (array $data) use ($orderedIds) {
            $queuedById = [];
            $queuedIndices = [];
            foreach ($data['items'] as $idx => $item) {
                if (($item['status'] ?? '') === 'queued') {
                    $queuedById[$item['id']] = $item;
                    $queuedIndices[] = $idx;
                }
            }

            if (empty($queuedIndices)) {
                return $data;
            }

            $reordered = [];
            $placed = [];
            foreach ($orderedIds as $rawId) {
                $id = (string) $rawId;
                if (isset($queuedById[$id]) && !isset($placed[$id])) {
                    $reordered[] = $queuedById[$id];
                    $placed[$id] = true;
                }
            }
            // Append any queued items not in $orderedIds (e.g. concurrently added)
            foreach ($queuedById as $id => $item) {
                if (!isset($placed[$id])) {
                    $reordered[] = $item;
                }
            }

            foreach ($queuedIndices as $pos => $itemIdx) {
                if (isset($reordered[$pos])) {
                    $data['items'][$itemIdx] = $reordered[$pos];
                }
            }

            return $data;
        });

        return $this->formatState($data, '', true);
    }

    public function sendBroadcast(string $message, string $emoji = '📣'): array
    {
        $message = mb_substr(trim($message), 0, 120);
        if ($message === '') {
            throw new InvalidArgumentException('Please enter a message to broadcast on TV.');
        }
        $emoji = mb_substr(trim($emoji), 0, 8);
        if ($emoji === '') {
            $emoji = '📣';
        }

        $event = null;
        $data = $this->withLock(function (array $data) use ($message, $emoji, &$event) {
            $event = [
                'id' => 'bc_' . bin2hex(random_bytes(5)),
                'message' => $message,
                'emoji' => $emoji,
                'created_at_ms' => (int) round(microtime(true) * 1000),
            ];
            $data['broadcast'] = $event;
            return $data;
        });

        return [
            'broadcast' => $event,
            'state' => $this->formatState($data, '', true),
        ];
    }

    public function voteSkipCurrent(string $songId, string $clientToken, bool $isHost = false): array
    {
        $clientToken = trim($clientToken);
        if ($clientToken === '') {
            throw new InvalidArgumentException('Device token required to vote.');
        }

        $skipped = false;
        $votesCount = 0;
        $threshold = 3;

        $data = $this->withLock(function (array $data) use ($songId, $clientToken, &$skipped, &$votesCount, &$threshold) {
            $threshold = (int) ($data['settings']['skip_vote_threshold'] ?? 3);
            if ($threshold <= 0) {
                throw new RuntimeException('Vote to Skip is disabled by the Host.');
            }

            $now = time();
            $foundIdx = null;
            foreach ($data['items'] as $idx => $item) {
                if (($item['status'] ?? '') === 'singing' && ($songId === '' || ($item['id'] ?? '') === $songId)) {
                    $foundIdx = $idx;
                    break;
                }
            }

            if ($foundIdx === null) {
                throw new InvalidArgumentException('That song is no longer on stage.');
            }

            $voters = is_array($data['items'][$foundIdx]['skip_voters'] ?? null)
                ? $data['items'][$foundIdx]['skip_voters']
                : [];

            if (in_array($clientToken, $voters, true)) {
                throw new RuntimeException('You already voted to skip this song!');
            }

            $voters[] = $clientToken;
            $data['items'][$foundIdx]['skip_voters'] = $voters;
            $votesCount = count($voters);

            if ($votesCount >= $threshold) {
                $skipped = true;
                $data['items'][$foundIdx]['status'] = 'skipped';
                $data['items'][$foundIdx]['finished_at'] = $now;

                $nextSong = null;
                foreach ($data['items'] as &$qItem) {
                    if (($qItem['status'] ?? '') === 'queued') {
                        $qItem['status'] = 'singing';
                        $qItem['started_at'] = $now;
                        $nextSong = $qItem;
                        break;
                    }
                }
                unset($qItem);

                $this->resetPlaybackForSong($data, $nextSong);
            }

            return $data;
        });

        return [
            'skipped' => $skipped,
            'votes' => $votesCount,
            'threshold' => $threshold,
            'state' => $this->formatState($data, $clientToken, $isHost),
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

    private function resetPlaybackForSong(array &$data, ?array $song, string $by = ''): void
    {
        if (!$song || empty($song['id'])) {
            $data['playback'] = null;
            return;
        }
        $data['playback'] = [
            'song_id' => (string) $song['id'],
            'is_playing' => true,
            'position' => 0.0,
            'updated_at_ms' => (int) round(microtime(true) * 1000),
            'rev' => 'pb_' . bin2hex(random_bytes(5)),
            'by' => mb_substr(trim($by), 0, 32),
        ];
    }

    private function estimateCurrentPlaybackPos(array $data, string $songId, int $nowMs): float
    {
        $pb = is_array($data['playback'] ?? null) ? $data['playback'] : null;
        if (!$pb || ($pb['song_id'] ?? '') !== $songId) {
            return 0.0;
        }
        $pos = max(0.0, (float) ($pb['position'] ?? 0.0));
        if (!empty($pb['is_playing'])) {
            $elapsed = max(0.0, ($nowMs - (int) ($pb['updated_at_ms'] ?? $nowMs)) / 1000.0);
            return round($pos + $elapsed, 2);
        }
        return round($pos, 2);
    }

    public function syncPlayback(string $songId, bool $isPlaying, ?float $position = null, string $sender = '', bool $isHost = false, string $clientToken = ''): array
    {
        $sender = mb_substr(trim($sender), 0, 32);
        $playback = null;

        $data = $this->withLock(function (array $data) use ($songId, $isPlaying, $position, $sender, $isHost, $clientToken, &$playback) {
            if (!$this->canControlStageData($data, $isHost, $clientToken)) {
                throw new RuntimeException('Playback controls are locked by the Host.');
            }

            $current = null;
            foreach ($data['items'] as $item) {
                if (($item['status'] ?? '') === 'singing') {
                    $current = $item;
                    break;
                }
            }
            if (!$current || ($songId !== '' && ($current['id'] ?? '') !== $songId)) {
                return $data;
            }

            $nowMs = (int) round(microtime(true) * 1000);
            $activeId = (string) $current['id'];
            $pos = $position !== null ? max(0.0, round($position, 2)) : $this->estimateCurrentPlaybackPos($data, $activeId, $nowMs);

            $playback = [
                'song_id' => $activeId,
                'is_playing' => $isPlaying,
                'position' => $pos,
                'updated_at_ms' => $nowMs,
                'rev' => 'pb_' . bin2hex(random_bytes(5)),
                'by' => $sender,
            ];
            $data['playback'] = $playback;
            return $data;
        });

        return [
            'playback' => $playback,
            'state' => $this->formatState($data, $clientToken, $isHost),
        ];
    }

    public function sendTvCommand(string $cmd, string $sender = '', ?int $value = null, bool $isHost = false, string $clientToken = ''): array
    {
        $allowed = ['toggle_pause', 'play', 'pause', 'restart', 'vol_up', 'vol_down', 'mute', 'unmute'];
        $cmd = strtolower(trim($cmd));
        if (!in_array($cmd, $allowed, true)) {
            throw new InvalidArgumentException('Unknown TV remote command.');
        }

        $sender = mb_substr(trim($sender), 0, 32);
        $remoteCmd = null;

        $data = $this->withLock(function (array $data) use ($cmd, $sender, $value, $isHost, $clientToken, &$remoteCmd) {
            if (!$this->canControlStageData($data, $isHost, $clientToken)) {
                throw new RuntimeException('TV remote is locked by the Host (only the Host or current singer can control playback).');
            }
            $nowMs = (int) round(microtime(true) * 1000);
            $remoteCmd = [
                'id' => 'cmd_' . bin2hex(random_bytes(5)),
                'cmd' => $cmd,
                'sender' => $sender,
                'value' => $value,
                'created_at_ms' => $nowMs,
            ];
            $data['remote_cmd'] = $remoteCmd;

            // Keep shared playback state in sync for BOTH TV and Guest preview
            $current = null;
            foreach ($data['items'] as $item) {
                if (($item['status'] ?? '') === 'singing') {
                    $current = $item;
                    break;
                }
            }
            if ($current && in_array($cmd, ['toggle_pause', 'play', 'pause', 'restart'], true)) {
                $curId = (string) $current['id'];
                $prevPlaying = is_array($data['playback'] ?? null) && (($data['playback']['song_id'] ?? '') === $curId)
                    ? (bool) ($data['playback']['is_playing'] ?? true)
                    : true;
                $curPos = $this->estimateCurrentPlaybackPos($data, $curId, $nowMs);

                if ($cmd === 'restart') {
                    $nextPlaying = true;
                    $curPos = 0.0;
                } elseif ($cmd === 'pause') {
                    $nextPlaying = false;
                } elseif ($cmd === 'play') {
                    $nextPlaying = true;
                } else {
                    $nextPlaying = !$prevPlaying;
                }

                $data['playback'] = [
                    'song_id' => $curId,
                    'is_playing' => $nextPlaying,
                    'position' => $curPos,
                    'updated_at_ms' => $nowMs,
                    'rev' => 'pb_' . bin2hex(random_bytes(5)),
                    'by' => $sender,
                ];
            }

            return $data;
        });

        return [
            'remote_cmd' => $remoteCmd,
            'state' => $this->formatState($data, $clientToken, $isHost),
        ];
    }

    public function playSfx(string $sfx, string $sender = '', string $clientToken = '', bool $isHost = false): array
    {
        $allowed = [
            'applause' => ['emoji' => '👏', 'label' => 'Applause'],
            'airhorn' => ['emoji' => '📯', 'label' => 'Airhorn'],
            'drumroll' => ['emoji' => '🥁', 'label' => 'Drumroll'],
            'cheer' => ['emoji' => '🎉', 'label' => 'Party Cheer'],
            'rimshot' => ['emoji' => '😂', 'label' => 'Ba-Dum-Tss!'],
        ];

        $sfx = strtolower(trim($sfx));
        if (!isset($allowed[$sfx])) {
            throw new InvalidArgumentException('Unknown sound effect.');
        }

        $sender = mb_substr(trim($sender), 0, 32);
        $event = null;

        $data = $this->withLock(function (array $data) use ($sfx, $allowed, $sender, &$event) {
            $nowMs = (int) round(microtime(true) * 1000);
            $existing = is_array($data['sfx'] ?? null) ? $data['sfx'] : [];

            // 1.8s global room cooldown to prevent soundboard spam
            if (!empty($existing)) {
                $last = end($existing);
                if (is_array($last) && ($nowMs - (int) ($last['created_at_ms'] ?? 0)) < 1800) {
                    throw new RuntimeException('Soundboard cooling down — wait 2 seconds!');
                }
            }

            $cutoffMs = $nowMs - 12000;
            $existing = array_values(array_filter(
                $existing,
                static fn($s): bool => is_array($s) && ((int) ($s['created_at_ms'] ?? 0)) >= $cutoffMs
            ));

            $event = [
                'id' => 'sfx_' . bin2hex(random_bytes(5)),
                'sfx' => $sfx,
                'emoji' => $allowed[$sfx]['emoji'],
                'label' => $allowed[$sfx]['label'],
                'sender' => $sender,
                'created_at_ms' => $nowMs,
            ];

            $existing[] = $event;
            $data['sfx'] = array_slice($existing, -12);
            return $data;
        });

        return [
            'sfx_event' => $event,
            'state' => $this->formatState($data, $clientToken, $isHost),
        ];
    }

    /**
     * Advance to the next queued song ONLY if $currentId is still the song on stage.
     * Prevents double-advancing when multiple tabs/devices fire video-ended simultaneously.
     */
    public function advanceIfCurrent(string $currentId, bool $skipped = false, string $clientToken = '', bool $isHost = false, bool $isManual = false): array
    {
        $advanced = false;
        $nextSong = null;
        $scoreEvent = null;

        $data = $this->withLock(function (array $data) use ($currentId, $skipped, $clientToken, $isHost, $isManual, &$advanced, &$nextSong, &$scoreEvent) {
            if ($isManual && !$this->canControlStageData($data, $isHost, $clientToken)) {
                throw new RuntimeException('Skip/Next is locked by the Host (only the Host or current singer can advance songs).');
            }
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

            $this->resetPlaybackForSong($data, $nextSong);
            return $data;
        });

        return [
            'advanced' => $advanced,
            'next_song' => $nextSong,
            'score_event' => $scoreEvent,
            'state' => $this->formatState($data, $clientToken, $isHost),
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
            $startedSong = null;
            foreach ($data['items'] as &$item) {
                if (($item['status'] ?? '') === 'queued') {
                    $item['status'] = 'singing';
                    $item['started_at'] = $now;
                    $startedSong = $item;
                    break;
                }
            }
            unset($item);

            $this->resetPlaybackForSong($data, $startedSong);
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

            $startedSong = null;
            foreach ($data['items'] as &$item) {
                if (($item['status'] ?? '') === 'singing' && ($item['id'] ?? '') !== $id) {
                    $item['status'] = 'completed';
                    $item['finished_at'] = $now;
                }
                if (($item['id'] ?? '') === $id) {
                    $item['status'] = 'singing';
                    $item['started_at'] = $now;
                    $item['finished_at'] = null;
                    $startedSong = $item;
                }
            }
            unset($item);

            $this->resetPlaybackForSong($data, $startedSong);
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
            if (isset($input['theme'])) {
                $theme = strtolower(trim((string) $input['theme']));
                if (in_array($theme, ['neon', 'gold', 'sunset', 'cyber', 'rose'], true)) {
                    $data['settings']['theme'] = $theme;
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
            if (array_key_exists('lock_guest_controls', $input)) {
                $data['settings']['lock_guest_controls'] = (bool) $input['lock_guest_controls'];
            }
            if (isset($input['max_per_singer'])) {
                $max = (int) $input['max_per_singer'];
                $data['settings']['max_per_singer'] = max(0, min(20, $max));
            }
            if (isset($input['avg_song_minutes'])) {
                $mins = (int) $input['avg_song_minutes'];
                $data['settings']['avg_song_minutes'] = max(1, min(15, $mins));
            }
            if (isset($input['skip_vote_threshold'])) {
                $thresh = (int) $input['skip_vote_threshold'];
                $data['settings']['skip_vote_threshold'] = max(0, min(10, $thresh));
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
