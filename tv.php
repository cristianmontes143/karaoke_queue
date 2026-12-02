<?php
declare(strict_types=1);

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/includes/QueueStore.php';

function detectLanHost(string $fallbackHost): string
{
    $hostOnly = preg_replace('/:\d+$/', '', $fallbackHost) ?? $fallbackHost;
    $port = '';
    if (preg_match('/:(\d+)$/', $fallbackHost, $m)) {
        $port = ':' . $m[1];
    }

    // If already accessed via a LAN IP (not localhost/127.0.0.1), keep it as-is
    if (!in_array(strtolower($hostOnly), ['localhost', '127.0.0.1', '::1'], true) && !str_ends_with(strtolower($hostOnly), '.test')) {
        return $fallbackHost;
    }

    // Prefer UDP route lookup to find active Wi-Fi/LAN IPv4
    if (function_exists('socket_create')) {
        $sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($sock !== false) {
            if (@socket_connect($sock, '8.8.8.8', 53)) {
                $localIp = '';
                if (@socket_getsockname($sock, $localIp) && filter_var($localIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $localIp !== '127.0.0.1') {
                    @socket_close($sock);
                    return $localIp . $port;
                }
            }
            @socket_close($sock);
        }
    }

    // Fallback to gethostbynamel
    $ips = @gethostbynamel(gethostname() ?: '');
    if (is_array($ips)) {
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !str_starts_with($ip, '127.') && !str_starts_with($ip, '169.254.')) {
                return $ip . $port;
            }
        }
    }

    return $fallbackHost;
}

$roomCode = QueueStore::sanitizeRoomCode((string) ($_GET['room'] ?? 'MAIN'));
$roomQuery = $roomCode !== 'MAIN' ? ('?room=' . rawurlencode($roomCode)) : '';

$store = new QueueStore($config, $roomCode);
$initialState = $store->getState();
$partyTitle = $initialState['settings']['party_title'] ?? $config['app_name'];
$activeTheme = $initialState['settings']['theme'] ?? 'neon';

$forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
$isHttps = ($forwardedProto === 'https') || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
$scheme = $isHttps ? 'https' : 'http';
$rawHost = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost'))[0]);
$lanHost = detectLanHost($rawHost);
$dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$joinUrl = $scheme . '://' . $lanHost . ($dir !== '' ? $dir : '') . '/' . $roomQuery;
$qrImgUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&margin=6&data=' . rawurlencode($joinUrl);

$initialPayload = json_encode([
    'room' => $roomCode,
    'is_host' => false,
    'state' => $initialState,
    'join_url' => $joinUrl,
    'qr_url' => $qrImgUrl,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#ec4899">
    <link rel="manifest" href="manifest.json">
    <link rel="icon" href="assets/icons/icon.svg" type="image/svg+xml">
    <title>TV Display — <?= htmlspecialchars($partyTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body data-page="tv" data-theme="<?= htmlspecialchars($activeTheme, ENT_QUOTES, 'UTF-8') ?>" class="tv-body">
    <div class="bg-glow bg-glow-1" aria-hidden="true"></div>
    <div class="bg-glow bg-glow-2" aria-hidden="true"></div>
    <canvas id="confettiCanvas" class="confetti-canvas" aria-hidden="true"></canvas>
    <div id="reactionLayer" class="reaction-layer reaction-layer-tv" aria-hidden="true"></div>

    <!-- Host Flash Broadcast Banner -->
    <div id="tvBroadcastBanner" class="tv-broadcast-banner hidden" role="alert" aria-live="assertive">
        <span class="tv-bc-emoji" id="tvBcEmoji">📣</span>
        <span class="tv-bc-msg" id="tvBcMsg">Announcement</span>
    </div>

    <!-- Remote Control OSD Indicator -->
    <div id="tvOsdToast" class="tv-osd hidden" aria-live="polite"></div>

    <!-- Classic Videoke Score Celebration Overlay -->
    <div id="scoreCelebrationOverlay" class="score-overlay hidden" role="dialog" aria-live="assertive">
        <div class="score-card">
            <div class="score-trophy">🏆</div>
            <div class="score-eyebrow">VIDEOKE SCORE</div>
            <div class="score-singer" id="scoreSingerName">Singer</div>
            <div class="score-song muted" id="scoreSongTitle">Song Title</div>
            <div class="score-number-wrap">
                <span class="score-number" id="scoreNumber">95</span>
                <span class="score-denom">/ 100</span>
            </div>
            <div class="score-label" id="scoreLabel">SUPERSTAR PERFORMANCE! 🌟</div>
            <div class="score-reactions-line" id="scoreReactionsLine">🔥 0 Crowd Reactions</div>
            <button type="button" id="scoreDismissBtn" class="btn btn-primary btn-sm" style="margin-top: 14px;">Continue ▶</button>
        </div>
    </div>

    <div class="tv-shell">
        <header class="tv-header">
            <div class="tv-brand">
                <span class="tv-mic">🎤</span>
                <div>
                    <h1 id="tvPartyTitle"><?= htmlspecialchars($partyTitle, ENT_QUOTES, 'UTF-8') ?><?= $roomCode !== 'MAIN' ? ' <span class="badge badge-cyan" style="font-size:0.9rem; vertical-align:middle;">ROOM ' . htmlspecialchars($roomCode, ENT_QUOTES, 'UTF-8') . '</span>' : '' ?></h1>
                    <p id="tvAnnouncement"><?= htmlspecialchars($initialState['settings']['announcement'] ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
            <div class="tv-meta">
                <div class="tv-qr-card" title="Scan with your cellphone camera to queue songs and react live!">
                    <img src="<?= htmlspecialchars($qrImgUrl, ENT_QUOTES, 'UTF-8') ?>" alt="Scan QR to join karaoke queue" class="tv-qr-img" width="68" height="68">
                    <div class="tv-qr-text">
                        <span class="muted small">📱 SCAN TO JOIN &amp; REACT</span>
                        <strong id="tvJoinUrl"><?= htmlspecialchars($joinUrl, ENT_QUOTES, 'UTF-8') ?></strong>
                    </div>
                </div>
                <button type="button" id="tvFullscreenBtn" class="btn btn-outline btn-sm">⛶ Fullscreen</button>
            </div>
        </header>

        <main class="tv-grid">
            <!-- Main Stage Spotlight (Persistent YouTube Player + Info) -->
            <section class="tv-stage" id="tvStage">
                <div class="stage-player-col hidden" id="stagePlayerCol">
                    <div class="player-shell tv-player-shell">
                        <div id="stagePlayerMount" class="player-mount"></div>
                        <div id="playerErrorOverlay" class="player-overlay hidden">
                            <div class="player-overlay-box">
                                <div class="overlay-icon">⚠️</div>
                                <strong id="playerErrorTitle">Video cannot be embedded</strong>
                                <p class="muted small" id="playerErrorMsg">The uploader restricted embedded playback.</p>
                                <div class="overlay-actions">
                                    <button type="button" id="playerTryAltBtn" class="btn btn-secondary btn-sm">🔄 Try Another Version</button>
                                    <a id="playerOpenYtLink" href="#" target="_blank" rel="noopener" class="btn btn-outline btn-sm">Open on YouTube ↗</a>
                                    <button type="button" id="playerSkipErrBtn" class="btn btn-primary btn-sm">⏭ Next Song</button>
                                </div>
                            </div>
                        </div>
                        <div id="autoNextOverlay" class="player-overlay hidden">
                            <div class="player-overlay-box">
                                <div class="overlay-eyebrow">UP NEXT</div>
                                <strong id="autoNextTitle" class="overlay-next-title">Next Singer</strong>
                                <p id="autoNextCountdown" class="muted">Starting in 3s...</p>
                                <div class="overlay-actions">
                                    <button type="button" id="autoNextNowBtn" class="btn btn-primary btn-sm">▶ Play Now</button>
                                    <button type="button" id="autoNextCancelBtn" class="btn btn-outline btn-sm">Cancel</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div id="tvStageMeta"></div>
            </section>

            <!-- Up Next & Top Singer Sidebar -->
            <aside class="tv-sidebar">
                <div id="tvTopSingerBanner" class="tv-leader-banner hidden"></div>
                <div class="tv-sidebar-header">
                    <h2>🔥 On Deck</h2>
                    <span class="badge badge-accent" id="tvQueueCount">0 waiting</span>
                </div>
                <div id="tvUpNextList" class="tv-queue-list"></div>
            </aside>
        </main>
    </div>

    <div id="toastContainer" class="toast-container" aria-live="polite"></div>

    <script>
        window.__INITIAL_KARAOKE__ = <?= $initialPayload ?>;
    </script>
    <script src="assets/js/app.js"></script>
</body>
</html>
