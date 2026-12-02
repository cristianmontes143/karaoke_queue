<?php
declare(strict_types=1);

session_start();

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/includes/QueueStore.php';

$roomCode = QueueStore::sanitizeRoomCode((string) ($_GET['room'] ?? 'MAIN'));
$roomQuery = $roomCode !== 'MAIN' ? ('?room=' . rawurlencode($roomCode)) : '';
$isHost = !empty($_SESSION['karaoke_is_host']);

$store = new QueueStore($config, $roomCode);
$initialState = $store->getState('', $isHost);
$partyTitle = $initialState['settings']['party_title'] ?? $config['app_name'];
$activeTheme = $initialState['settings']['theme'] ?? 'neon';

$initialPayload = json_encode([
    'room' => $roomCode,
    'is_host' => $isHost,
    'state' => $initialState,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#ec4899">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="manifest" href="manifest.json">
    <link rel="icon" href="assets/icons/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="assets/icons/icon.svg">
    <title><?= htmlspecialchars($partyTitle, ENT_QUOTES, 'UTF-8') ?> — Karaoke Queue</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body data-page="guest" data-theme="<?= htmlspecialchars($activeTheme, ENT_QUOTES, 'UTF-8') ?>">
    <div class="bg-glow bg-glow-1" aria-hidden="true"></div>
    <div class="bg-glow bg-glow-2" aria-hidden="true"></div>

    <header class="topbar">
        <div class="container topbar-inner">
            <a href="index.php<?= htmlspecialchars($roomQuery, ENT_QUOTES, 'UTF-8') ?>" class="brand">
                <span class="brand-icon" aria-hidden="true">🎤</span>
                <div>
                    <div class="brand-title" id="partyTitle"><?= htmlspecialchars($partyTitle, ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="brand-sub" id="partyAnnouncement"><?= htmlspecialchars($initialState['settings']['announcement'] ?? '', ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            </a>

            <nav class="nav-links">
                <span id="queueStatusPill" class="status-pill status-open">Queue Open</span>
                <button type="button" id="installAppBtn" class="btn btn-secondary btn-sm hidden" title="Install Karaoke Remote to your Home Screen">📲 Install App</button>
                <button type="button" id="openWheelBtn" class="btn btn-ghost btn-sm" title="Spin the Karaoke Vibe or Dare Wheel!">🎰 Spin Wheel</button>
                <button type="button" id="openRecapBtn" class="btn btn-ghost btn-sm" title="View & share tonight's party recap">🏆 Recap</button>
                <button type="button" id="openRoomModalBtn" class="btn btn-outline btn-sm" title="Create or join a private karaoke room">
                    🏠 Room: <strong id="currentRoomLabel"><?= htmlspecialchars($roomCode, ENT_QUOTES, 'UTF-8') ?></strong>
                </button>
                <a href="tv.php<?= htmlspecialchars($roomQuery, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-ghost btn-sm" target="_blank" rel="noopener">📺 TV View</a>
                <a href="host.php<?= htmlspecialchars($roomQuery, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline btn-sm">🎛️ Host Panel</a>
            </nav>
        </div>
    </header>

    <main class="container main-content">
        <!-- Live "You're Up Next / On Stage" Cellphone Turn Alert -->
        <div id="turnAlertBanner" class="turn-alert hidden" role="alert">
            <div class="turn-alert-body">
                <span class="turn-alert-icon" id="turnAlertIcon">🎤</span>
                <div>
                    <strong id="turnAlertTitle">You're Up Next!</strong>
                    <div id="turnAlertMsg" class="small">Get ready to grab the mic!</div>
                </div>
            </div>
            <button type="button" id="dismissTurnAlertBtn" class="icon-btn" aria-label="Dismiss alert">✕</button>
        </div>
        <!-- Now Singing Stage (Silent Preview on Guest/Phone + Live Reactions + Soundboard) -->
        <section class="stage-card stage-with-player" id="nowSingingSection" aria-live="polite">
            <div id="reactionLayer" class="reaction-layer" aria-hidden="true"></div>
            <div class="stage-layout">
                <!-- Persistent YouTube Player Container (Silent on Guest/Phone — Audio plays on TV View) -->
                <div class="stage-player-col hidden" id="stagePlayerCol">
                    <div class="player-shell">
                        <div id="stagePlayerMount" class="player-mount"></div>
                        <div class="silent-badge" title="Muted on this page so audio only plays on the TV Display">
                            🔇 Silent here (Audio on TV)
                        </div>
                        <div id="playerErrorOverlay" class="player-overlay hidden">
                            <div class="player-overlay-box">
                                <div class="overlay-icon">⚠️</div>
                                <strong id="playerErrorTitle">Video cannot be embedded</strong>
                                <p class="muted small" id="playerErrorMsg">The uploader restricted embedded playback for this video.</p>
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

                <!-- Dynamic Now-Singing Metadata & Controls -->
                <div class="stage-info-col">
                    <div id="stageMetaMount"></div>

                    <!-- Persistent Reaction Bar, Soundboard & TV Remote (never interrupted by polling) -->
                    <div id="stageReactionBox" class="reaction-box hidden">
                        <div class="reaction-box-header">
                            <span class="reaction-label">🎉 React live to the singer (shows on TV!)</span>
                        </div>
                        <div class="reaction-buttons" id="reactionButtons">
                            <button type="button" class="rx-btn" data-react="fire" aria-label="Fire reaction">🔥 <span data-rx-count="fire">0</span></button>
                            <button type="button" class="rx-btn" data-react="clap" aria-label="Clap reaction">👏 <span data-rx-count="clap">0</span></button>
                            <button type="button" class="rx-btn" data-react="heart" aria-label="Love reaction">❤️ <span data-rx-count="heart">0</span></button>
                            <button type="button" class="rx-btn" data-react="mic" aria-label="Great vocals reaction">🎤 <span data-rx-count="mic">0</span></button>
                            <button type="button" class="rx-btn" data-react="laugh" aria-label="Laugh reaction">🤣 <span data-rx-count="laugh">0</span></button>
                            <button type="button" class="rx-btn" data-react="rose" aria-label="Rose reaction">🌹 <span data-rx-count="rose">0</span></button>
                        </div>

                        <form id="shoutoutForm" class="shoutout-form" autocomplete="off">
                            <input type="text" id="shoutoutInput" maxlength="60" placeholder="Send a live shoutout to the TV screen (e.g. Galing!! 🎉)...">
                            <button type="submit" class="btn btn-secondary btn-sm">Send ⭐</button>
                        </form>

                        <!-- Party Soundboard (plays live through TV speakers!) -->
                        <div class="soundboard-bar" aria-label="Party Soundboard">
                            <span class="remote-label">🔊 TV Sound FX:</span>
                            <button type="button" class="sfx-btn" data-sfx="applause">👏 Applause</button>
                            <button type="button" class="sfx-btn" data-sfx="airhorn">📯 Airhorn</button>
                            <button type="button" class="sfx-btn" data-sfx="drumroll">🥁 Drumroll</button>
                            <button type="button" class="sfx-btn" data-sfx="cheer">🎉 Cheer</button>
                            <button type="button" class="sfx-btn" data-sfx="rimshot">😂 Rimshot</button>
                        </div>

                        <!-- TV Remote Control -->
                        <div id="tvRemoteBar" class="tv-remote-bar" aria-label="TV Remote Control">
                            <span class="remote-label">📺 TV Remote:</span>
                            <button type="button" class="btn btn-outline btn-xs" data-tv-cmd="toggle_pause" title="Play or Pause TV">⏯ Play/Pause</button>
                            <button type="button" class="btn btn-outline btn-xs" data-tv-cmd="restart" title="Restart Song on TV">↺ Restart</button>
                            <button type="button" class="btn btn-outline btn-xs" data-tv-cmd="vol_down" title="Volume Down on TV">🔉 Vol-</button>
                            <button type="button" class="btn btn-outline btn-xs" data-tv-cmd="vol_up" title="Volume Up on TV">🔊 Vol+</button>
                            <button type="button" class="btn btn-outline btn-xs" data-tv-cmd="mute" title="Mute TV">🔇</button>
                            <button type="button" class="btn btn-outline btn-xs" data-tv-cmd="unmute" title="Unmute TV">🔊</button>
                        </div>
                        <div id="tvRemoteLockedNote" class="remote-locked-note hidden">
                            🔒 TV Remote &amp; Skip are locked by the Host (only the Host or current singer can control playback).
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Stats Strip -->
        <section class="stats-strip">
            <div class="stat-chip">
                <span class="stat-label">In Queue</span>
                <strong class="stat-value" id="statQueued">0</strong>
            </div>
            <div class="stat-chip">
                <span class="stat-label">Est. Wait (New Song)</span>
                <strong class="stat-value" id="statWait">0 min</strong>
            </div>
            <div class="stat-chip">
                <span class="stat-label">Sung Tonight</span>
                <strong class="stat-value" id="statCompleted">0</strong>
            </div>
        </section>

        <!-- Main Grid: YouTube Search / Favorites / Manual + Live Queue -->
        <div class="content-grid">
            <!-- Left Column: Search YouTube, Favorites & Queue While Singing -->
            <div class="left-col">
                <section class="panel">
                    <div class="panel-header">
                        <h2>🔎 Queue Next Song</h2>
                        <span class="badge badge-subtle" id="limitHint">Max 5 / singer</span>
                    </div>

                    <div id="pausedBanner" class="alert alert-warning hidden">
                        ⏸️ The host has temporarily paused new song requests.
                    </div>

                    <!-- Mode Switcher: YouTube Search vs My Favorites vs Manual Entry -->
                    <div class="mode-tabs mode-tabs-3" role="tablist">
                        <button type="button" class="mode-tab-btn active" data-request-mode="youtube" role="tab" aria-selected="true">
                            ▶ YouTube
                        </button>
                        <button type="button" class="mode-tab-btn" data-request-mode="favorites" role="tab" aria-selected="false">
                            ⭐ Favorites <span class="tab-count" id="favTabCount">0</span>
                        </button>
                        <button type="button" class="mode-tab-btn" data-request-mode="manual" role="tab" aria-selected="false">
                            ✍️ Manual
                        </button>
                    </div>

                    <!-- Shared Singer Name Input -->
                    <div class="form-group" style="margin-bottom: 14px;">
                        <label for="singerInput">Your Name / Stage Name *</label>
                        <input type="text" id="singerInput" name="singer" maxlength="60" placeholder="e.g., Alex or Alex & Sam" required>
                    </div>

                    <!-- YouTube Search Mode -->
                    <div id="youtubeSearchMode">
                        <form id="ytSearchForm" class="yt-search-form" autocomplete="off">
                            <div class="yt-search-row">
                                <input type="search" id="ytQueryInput" placeholder="Search YouTube song or artist..." required>
                                <button type="submit" id="ytSearchBtn" class="btn btn-primary btn-sm">Search</button>
                            </div>
                            <div class="yt-options-row">
                                <label class="checkbox-inline">
                                    <input type="checkbox" id="ytAutoKaraoke" checked>
                                    <span>Auto-add <strong>"karaoke"</strong></span>
                                </label>
                                <label class="checkbox-inline" title="Let a friend tap 'Join Duet' from their phone!">
                                    <input type="checkbox" id="ytOpenDuet">
                                    <span>🤝 Open for <strong>Duet</strong></span>
                                </label>
                            </div>
                        </form>

                        <div id="ytSearchStatus" class="yt-search-status muted small">
                            Search YouTube while singing — songs you add will automatically play next!
                        </div>

                        <div id="ytResultsList" class="yt-results-list"></div>
                    </div>

                    <!-- Personal Favorites Mode (Saved on this phone/browser) -->
                    <div id="favoritesMode" class="hidden">
                        <div class="muted small" style="margin-bottom: 10px;">
                            Your starred karaoke hits saved on this device — queue in 1 tap (uses zero YouTube quota!).
                        </div>
                        <div id="favoritesList" class="yt-results-list"></div>
                    </div>

                    <!-- Manual Entry Mode -->
                    <form id="requestForm" class="form-stack hidden" autocomplete="off">
                        <div class="form-row">
                            <div class="form-group">
                                <label for="titleInput">Song Title *</label>
                                <input type="text" id="titleInput" name="title" maxlength="140" placeholder="e.g., Bohemian Rhapsody" required>
                            </div>
                            <div class="form-group">
                                <label for="artistInput">Artist</label>
                                <input type="text" id="artistInput" name="artist" maxlength="80" placeholder="e.g., Queen">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="keyNoteSelect">Key / Style Note</label>
                                <select id="keyNoteSelect" name="key_note">
                                    <option value="Original Key">Original Key</option>
                                    <option value="+1 Semitone">+1 Semitone</option>
                                    <option value="+2 Semitones">+2 Semitones</option>
                                    <option value="-1 Semitone">-1 Semitone</option>
                                    <option value="-2 Semitones">-2 Semitones</option>
                                    <option value="Duet">Duet</option>
                                    <option value="Group Sing-Along">Group Sing-Along</option>
                                    <option value="Acoustic / Slow">Acoustic / Slow</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="youtubeInput">YouTube Karaoke Link <span class="muted">(optional)</span></label>
                                <input type="url" id="youtubeInput" name="youtube_url" placeholder="https://youtu.be/...">
                            </div>
                        </div>

                        <button type="submit" id="submitSongBtn" class="btn btn-primary btn-block">
                            ✨ Add Me to the Queue
                        </button>
                    </form>
                </section>
            </div>

            <!-- Right Column: Live Queue, History & Top Singers -->
            <div class="right-col">
                <section class="panel">
                    <div class="panel-header queue-header">
                        <div class="tab-group" role="tablist">
                            <button type="button" class="tab-btn active" data-tab="upcoming" role="tab" aria-selected="true">
                                Up Next <span class="tab-count" id="upcomingTabCount">0</span>
                            </button>
                            <button type="button" class="tab-btn" data-tab="history" role="tab" aria-selected="false">
                                Sung Tonight <span class="tab-count" id="historyTabCount">0</span>
                            </button>
                            <button type="button" class="tab-btn" data-tab="leaderboard" role="tab" aria-selected="false">
                                👑 Top Singers <span class="tab-count" id="leaderTabCount">0</span>
                            </button>
                        </div>
                        <div class="live-indicator" title="Auto-updates live">
                            <span class="pulse-dot"></span> Live
                        </div>
                    </div>

                    <div id="upcomingPanel" class="queue-list"></div>
                    <div id="historyPanel" class="queue-list hidden"></div>
                    <div id="leaderboardPanel" class="queue-list hidden"></div>
                </section>
            </div>
        </div>
    </main>

    <!-- Private Room Switcher Modal -->
    <div id="roomModal" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="roomModalTitle">
        <div class="modal-backdrop" data-close-modal></div>
        <div class="modal-card">
            <div class="modal-header">
                <h3 id="roomModalTitle">🏠 Private Karaoke Rooms</h3>
                <button type="button" class="icon-btn" data-close-modal aria-label="Close">✕</button>
            </div>
            <p class="muted small" style="margin-top:0;">
                Create a private room code so only your party can queue songs, react, and control your TV.
            </p>
            <div class="room-current-box">
                <div>
                    <span class="muted small">CURRENT ROOM</span>
                    <div><strong id="modalRoomCode"><?= htmlspecialchars($roomCode, ENT_QUOTES, 'UTF-8') ?></strong></div>
                </div>
                <button type="button" id="copyRoomLinkBtn" class="btn btn-outline btn-xs">📋 Copy Invite Link</button>
            </div>
            <form id="joinRoomForm" class="form-stack" style="margin-top: 14px;">
                <div class="form-group">
                    <label for="roomCodeInput">Enter Room Code (letters &amp; numbers)</label>
                    <input type="text" id="roomCodeInput" maxlength="20" placeholder="e.g., PARTY1 or FAMILY" autocomplete="off">
                </div>
                <div class="modal-actions" style="justify-content: space-between; flex-wrap: wrap;">
                    <div style="display:flex; gap:8px;">
                        <button type="button" id="createRandomRoomBtn" class="btn btn-secondary btn-sm">🎲 New Private Room</button>
                        <button type="button" id="goMainRoomBtn" class="btn btn-ghost btn-sm">Main Room</button>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Join Room →</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Spin the Karaoke Wheel Modal -->
    <div id="wheelModal" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="wheelModalTitle">
        <div class="modal-backdrop" data-close-modal></div>
        <div class="modal-card wheel-modal-card">
            <div class="modal-header">
                <h3 id="wheelModalTitle">🎰 Spin the Karaoke Wheel</h3>
                <button type="button" class="icon-btn" data-close-modal aria-label="Close">✕</button>
            </div>

            <div class="mode-tabs" style="margin-bottom: 14px;">
                <button type="button" class="mode-tab-btn active" data-wheel-mode="vibe">🎶 Song Vibe</button>
                <button type="button" class="mode-tab-btn" data-wheel-mode="dare">🎭 Party Dare</button>
            </div>

            <div class="wheel-stage">
                <div class="wheel-pointer" aria-hidden="true">▼</div>
                <canvas id="wheelCanvas" width="320" height="320" class="wheel-canvas"></canvas>
            </div>

            <div id="wheelResultBox" class="wheel-result hidden">
                <div class="wheel-result-label" id="wheelResultLabel">Winner!</div>
                <div class="wheel-result-actions">
                    <button type="button" id="wheelActionBtn" class="btn btn-secondary btn-sm">🔎 Search This Vibe on YouTube</button>
                </div>
            </div>

            <div class="modal-actions" style="justify-content: center; margin-top: 14px;">
                <button type="button" id="spinWheelBtn" class="btn btn-primary">🎰 Spin the Wheel!</button>
            </div>
        </div>
    </div>

    <!-- End-of-Night Party Recap Modal -->
    <div id="recapModal" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="recapModalTitle">
        <div class="modal-backdrop" data-close-modal></div>
        <div class="modal-card recap-modal-card">
            <div class="modal-header">
                <h3 id="recapModalTitle">🏆 Tonight's Karaoke Recap</h3>
                <button type="button" class="icon-btn" data-close-modal aria-label="Close">✕</button>
            </div>
            <div id="recapContent"></div>
            <div class="modal-actions" style="margin-top: 16px;">
                <button type="button" class="btn btn-ghost btn-sm" data-close-modal>Close</button>
                <button type="button" id="copyRecapBtn" class="btn btn-primary btn-sm">📋 Copy Recap for Group Chat</button>
            </div>
        </div>
    </div>

    <!-- YouTube Preview Modal -->
    <div id="videoModal" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="videoModalTitle">
        <div class="modal-backdrop" data-close-modal></div>
        <div class="modal-card modal-video">
            <div class="modal-header">
                <h3 id="videoModalTitle">Karaoke Video</h3>
                <button type="button" class="icon-btn" data-close-modal aria-label="Close">✕</button>
            </div>
            <div class="video-frame-wrap" id="videoFrameWrap"></div>
        </div>
    </div>

    <div id="toastContainer" class="toast-container" aria-live="polite"></div>

    <script>
        window.__INITIAL_KARAOKE__ = <?= $initialPayload ?>;
    </script>
    <script src="assets/js/app.js"></script>
</body>
</html>
