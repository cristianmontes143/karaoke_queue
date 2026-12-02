<?php
declare(strict_types=1);

session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/includes/QueueStore.php';
require_once __DIR__ . '/includes/YouTubeSearch.php';

function jsonResponse(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function isHostAuthenticated(): bool
{
    return !empty($_SESSION['karaoke_is_host']);
}

function requireHost(): void
{
    if (!isHostAuthenticated()) {
        jsonResponse(['ok' => false, 'error' => 'Host authentication required.'], 403);
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = [];
if ($method === 'POST') {
    $rawBody = file_get_contents('php://input');
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }
    if (empty($input)) {
        $input = $_POST;
    }
}

$clientToken = trim((string) ($_GET['client_token'] ?? $_SERVER['HTTP_X_CLIENT_TOKEN'] ?? $input['client_token'] ?? ''));
$roomCode = QueueStore::sanitizeRoomCode((string) ($_GET['room'] ?? $_SERVER['HTTP_X_ROOM_CODE'] ?? $input['room'] ?? 'MAIN'));

$store = new QueueStore($config, $roomCode);
$ytSearch = new YouTubeSearch(
    (string) ($config['youtube_api_key'] ?? ''),
    (string) ($config['yt_cache_file'] ?? ''),
    (int) ($config['yt_cache_ttl'] ?? 86400)
);

if ($method === 'GET') {
    $action = $_GET['action'] ?? 'state';
    if ($action === 'state') {
        jsonResponse([
            'ok' => true,
            'is_host' => isHostAuthenticated(),
            'state' => $store->getState($clientToken, isHostAuthenticated()),
        ]);
    }
    if ($action === 'yt_search') {
        $q = trim((string) ($_GET['q'] ?? ''));
        $appendKaraoke = ($_GET['karaoke'] ?? '1') !== '0';
        $limit = (int) ($_GET['limit'] ?? 8);
        try {
            $data = $ytSearch->search($q, $appendKaraoke, $limit);
            jsonResponse([
                'ok' => true,
                'query' => $data['query'],
                'cached' => !empty($data['cached']),
                'results' => $data['results'],
            ]);
        } catch (InvalidArgumentException $e) {
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
        } catch (Throwable $e) {
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 502);
        }
    }
    jsonResponse(['ok' => false, 'error' => 'Unknown GET action.'], 400);
}

if ($method !== 'POST') {
    jsonResponse(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

$action = (string) ($input['action'] ?? $_GET['action'] ?? '');

try {
    switch ($action) {
        case 'add':
            $result = $store->addSong($input, isHostAuthenticated(), $clientToken);
            jsonResponse([
                'ok' => true,
                'message' => !empty($result['started_immediately']) ? 'Now playing on stage!' : 'Song added to the queue!',
                'started_immediately' => !empty($result['started_immediately']),
                'item' => $result['item'],
                'state' => $result['state'],
            ]);
            break;

        case 'cancel_mine':
            $id = (string) ($input['id'] ?? '');
            $state = $store->cancelOwnSong($id, $clientToken);
            jsonResponse([
                'ok' => true,
                'message' => 'Your song was removed from the queue.',
                'state' => $state,
            ]);
            break;

        case 'join_duet':
            $id = (string) ($input['id'] ?? '');
            $partner = (string) ($input['partner'] ?? '');
            $result = $store->joinDuet($id, $partner, $clientToken, isHostAuthenticated());
            jsonResponse([
                'ok' => true,
                'message' => 'Joined the duet!',
                'item' => $result['item'],
                'state' => $result['state'],
            ]);
            break;

        case 'vote_skip':
            $songId = trim((string) ($input['song_id'] ?? ''));
            $result = $store->voteSkipCurrent($songId, $clientToken, isHostAuthenticated());
            jsonResponse([
                'ok' => true,
                'skipped' => $result['skipped'],
                'votes' => $result['votes'],
                'threshold' => $result['threshold'],
                'message' => $result['skipped']
                    ? '⏭ Crowd voted to skip — moving to next singer!'
                    : "🗳️ Skip vote recorded ({$result['votes']}/{$result['threshold']})",
                'state' => $result['state'],
            ]);
            break;

        case 'broadcast':
            requireHost();
            $message = (string) ($input['message'] ?? '');
            $emoji = (string) ($input['emoji'] ?? '📣');
            $result = $store->sendBroadcast($message, $emoji);
            jsonResponse([
                'ok' => true,
                'broadcast' => $result['broadcast'],
                'message' => '📣 Announcement flashed on TV!',
                'state' => $result['state'],
            ]);
            break;

        case 'tv_control':
            $cmd = (string) ($input['cmd'] ?? '');
            $sender = (string) ($input['sender'] ?? '');
            $value = isset($input['value']) ? (int) $input['value'] : null;
            $result = $store->sendTvCommand($cmd, $sender, $value, isHostAuthenticated(), $clientToken);
            jsonResponse([
                'ok' => true,
                'remote_cmd' => $result['remote_cmd'],
                'state' => $result['state'],
            ]);
            break;

        case 'playback_sync':
            $songId = trim((string) ($input['song_id'] ?? ''));
            $isPlaying = !empty($input['is_playing']);
            $position = isset($input['position']) && is_numeric($input['position']) ? (float) $input['position'] : null;
            $sender = (string) ($input['sender'] ?? '');
            $result = $store->syncPlayback($songId, $isPlaying, $position, $sender, isHostAuthenticated(), $clientToken);
            jsonResponse([
                'ok' => true,
                'playback' => $result['playback'],
                'state' => $result['state'],
            ]);
            break;

        case 'play_sfx':
            $sfx = (string) ($input['sfx'] ?? '');
            $sender = (string) ($input['sender'] ?? '');
            $result = $store->playSfx($sfx, $sender, $clientToken, isHostAuthenticated());
            jsonResponse([
                'ok' => true,
                'sfx_event' => $result['sfx_event'],
                'state' => $result['state'],
            ]);
            break;

        case 'auto_next':
            $currentId = trim((string) ($input['current_id'] ?? ''));
            if ($currentId === '') {
                throw new InvalidArgumentException('current_id is required.');
            }
            $skip = !empty($input['skip']);
            $isManual = !empty($input['manual']);
            $result = $store->advanceIfCurrent($currentId, $skip, $clientToken, isHostAuthenticated(), $isManual);
            jsonResponse([
                'ok' => true,
                'advanced' => $result['advanced'],
                'next_song' => $result['next_song'],
                'score_event' => $result['score_event'],
                'state' => $result['state'],
            ]);
            break;

        case 'find_alternative':
            $songId = trim((string) ($input['id'] ?? ''));
            $failedIds = is_array($input['failed_ids'] ?? null) ? array_values(array_map('strval', $input['failed_ids'])) : [];
            $curState = $store->getState($clientToken);
            $target = $curState['now_singing'] ?? null;
            if (!$target || ($target['id'] ?? '') !== $songId) {
                jsonResponse(['ok' => true, 'replaced' => false, 'state' => $curState]);
            }

            if (!empty($target['youtube_id']) && !in_array($target['youtube_id'], $failedIds, true)) {
                $failedIds[] = (string) $target['youtube_id'];
            }

            // Clean noisy parentheses/tags from title so we find other embeddable uploaders
            $rawTitle = (string) ($target['title'] ?? '');
            $cleanTitle = preg_replace('/[\(\[\{].*?[\)\]\}]/', ' ', $rawTitle) ?? $rawTitle;
            $cleanTitle = preg_replace('/\b(hd|official|lyrics?|karaoke|videoke|instrumental|version|music\s*video)\b/i', ' ', $cleanTitle) ?? $cleanTitle;
            $cleanTitle = trim(preg_replace('/\s+/', ' ', $cleanTitle) ?? $cleanTitle);
            if ($cleanTitle === '') {
                $cleanTitle = $rawTitle;
            }

            $searchData = $ytSearch->search($cleanTitle, true, 5, $failedIds);
            $alt = $searchData['results'][0] ?? null;

            if (!$alt) {
                jsonResponse([
                    'ok' => false,
                    'replaced' => false,
                    'error' => 'No other embeddable karaoke version was found for this song.',
                ], 404);
            }

            $newState = $store->replaceSongVideo(
                $songId,
                (string) $alt['url'],
                (string) ($alt['channel'] ?? ''),
                (string) ($alt['duration'] ?? ''),
                $clientToken
            );

            jsonResponse([
                'ok' => true,
                'replaced' => true,
                'alternative' => $alt,
                'message' => 'Switched to a playable karaoke version!',
                'state' => $newState,
            ]);
            break;

        case 'cheer':
            $id = (string) ($input['id'] ?? '');
            $state = $store->cheerSong($id);
            jsonResponse([
                'ok' => true,
                'state' => $state,
            ]);
            break;

        case 'react':
            $type = (string) ($input['type'] ?? 'fire');
            $sender = (string) ($input['sender'] ?? '');
            $message = (string) ($input['message'] ?? '');
            $result = $store->addReaction($type, $sender, $message);
            jsonResponse([
                'ok' => true,
                'reaction' => $result['reaction'],
                'state' => $result['state'],
            ]);
            break;

        case 'host_login':
            $pin = trim((string) ($input['pin'] ?? ''));
            if (hash_equals((string) $config['host_pin'], $pin)) {
                session_regenerate_id(true);
                $_SESSION['karaoke_is_host'] = true;
                jsonResponse([
                    'ok' => true,
                    'is_host' => true,
                    'message' => 'Welcome, Host!',
                    'state' => $store->getState(),
                ]);
            }
            jsonResponse(['ok' => false, 'error' => 'Incorrect Host PIN.'], 401);
            break;

        case 'host_logout':
            $_SESSION['karaoke_is_host'] = false;
            unset($_SESSION['karaoke_is_host']);
            jsonResponse([
                'ok' => true,
                'is_host' => false,
                'message' => 'Signed out of Host mode.',
            ]);
            break;

        case 'next':
            requireHost();
            $skip = !empty($input['skip']);
            $state = $store->nextSong($skip);
            jsonResponse(['ok' => true, 'message' => $skip ? 'Skipped to next singer.' : 'Moved to next singer!', 'state' => $state]);
            break;

        case 'finish_current':
            requireHost();
            $skip = !empty($input['skip']);
            $state = $store->finishCurrent($skip);
            jsonResponse(['ok' => true, 'message' => 'Stage cleared.', 'state' => $state]);
            break;

        case 'start':
            requireHost();
            $id = (string) ($input['id'] ?? '');
            $state = $store->startSpecific($id);
            jsonResponse(['ok' => true, 'message' => 'Now on stage!', 'state' => $state]);
            break;

        case 'move':
            requireHost();
            $id = (string) ($input['id'] ?? '');
            $direction = (string) ($input['direction'] ?? '');
            if (!in_array($direction, ['up', 'down', 'top'], true)) {
                throw new InvalidArgumentException('Invalid move direction.');
            }
            $state = $store->moveQueuedSong($id, $direction);
            jsonResponse(['ok' => true, 'state' => $state]);
            break;

        case 'reorder':
            requireHost();
            $ids = is_array($input['ids'] ?? null) ? $input['ids'] : [];
            $state = $store->reorderQueue($ids);
            jsonResponse(['ok' => true, 'message' => 'Queue order updated.', 'state' => $state]);
            break;

        case 'edit':
            requireHost();
            $id = (string) ($input['id'] ?? '');
            $state = $store->editSong($id, $input);
            jsonResponse(['ok' => true, 'message' => 'Song updated.', 'state' => $state]);
            break;

        case 'requeue':
            requireHost();
            $id = (string) ($input['id'] ?? '');
            $state = $store->requeueSong($id);
            jsonResponse(['ok' => true, 'message' => 'Song added back to queue.', 'state' => $state]);
            break;

        case 'delete':
            requireHost();
            $id = (string) ($input['id'] ?? '');
            $state = $store->deleteSong($id);
            jsonResponse(['ok' => true, 'message' => 'Song removed.', 'state' => $state]);
            break;

        case 'update_settings':
            requireHost();
            $state = $store->updateSettings($input);
            jsonResponse(['ok' => true, 'message' => 'Settings saved.', 'state' => $state]);
            break;

        case 'clear_history':
            requireHost();
            $state = $store->clearHistory();
            jsonResponse(['ok' => true, 'message' => 'History cleared.', 'state' => $state]);
            break;

        case 'reset_queue':
            requireHost();
            $state = $store->resetQueue();
            jsonResponse(['ok' => true, 'message' => 'Queue reset.', 'state' => $state]);
            break;

        default:
            jsonResponse(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (RuntimeException $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 409);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => 'Server error occurred.'], 500);
}
