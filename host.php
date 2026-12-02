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
    <link rel="manifest" href="manifest.json">
    <link rel="icon" href="assets/icons/icon.svg" type="image/svg+xml">
    <title>Host Panel — <?= htmlspecialchars($partyTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body data-page="host" data-theme="<?= htmlspecialchars($activeTheme, ENT_QUOTES, 'UTF-8') ?>">
    <div class="bg-glow bg-glow-1" aria-hidden="true"></div>
    <div class="bg-glow bg-glow-2" aria-hidden="true"></div>

    <header class="topbar">
        <div class="container topbar-inner">
            <a href="index.php<?= htmlspecialchars($roomQuery, ENT_QUOTES, 'UTF-8') ?>" class="brand">
                <span class="brand-icon" aria-hidden="true">🎛️</span>
                <div>
                    <div class="brand-title">Host / KJ Control Deck <span class="badge badge-cyan" style="vertical-align:middle;">Room: <?= htmlspecialchars($roomCode, ENT_QUOTES, 'UTF-8') ?></span></div>
                    <div class="brand-sub" id="partyTitle"><?= htmlspecialchars($partyTitle, ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            </a>

            <nav class="nav-links">
                <a href="index.php<?= htmlspecialchars($roomQuery, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-ghost btn-sm">🎤 Guest Page</a>
                <a href="tv.php<?= htmlspecialchars($roomQuery, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-ghost btn-sm" target="_blank" rel="noopener">📺 TV View</a>
                <button type="button" id="hostLogoutBtn" class="btn btn-outline btn-sm <?= $isHost ? '' : 'hidden' ?>">Sign Out</button>
            </nav>
        </div>
    </header>

    <main class="container main-content">
        <!-- Login View -->
        <section id="hostLoginView" class="login-shell <?= $isHost ? 'hidden' : '' ?>">
            <div class="panel login-card">
                <div class="login-icon">🔐</div>
                <h1>Host Sign In</h1>
                <p class="muted">Enter the KJ PIN to manage the stage, reorder singers, and update party settings.</p>
                <form id="hostLoginForm" class="form-stack">
                    <div class="form-group">
                        <label for="hostPinInput">Host PIN</label>
                        <input type="password" id="hostPinInput" name="pin" inputmode="numeric" placeholder="Enter PIN" required autofocus>
                    </div>
                    <button type="submit" class="btn btn-primary btn-block">Unlock Host Panel</button>
                </form>
                <p class="hint-box">Default PIN in <code>config.php</code> is <strong>1234</strong>.</p>
            </div>
        </section>

        <!-- Authenticated Host Dashboard -->
        <div id="hostDashboard" class="<?= $isHost ? '' : 'hidden' ?>">
            <!-- Stage Control Panel -->
            <section class="stage-card host-stage" id="hostStageSection"></section>

            <div class="content-grid host-grid">
                <!-- Left/Main: Manage Queue -->
                <div class="right-col">
                    <section class="panel">
                        <div class="panel-header queue-header">
                            <div class="tab-group" role="tablist">
                                <button type="button" class="tab-btn active" data-tab="upcoming">
                                    Active Queue <span class="tab-count" id="upcomingTabCount">0</span>
                                </button>
                                <button type="button" class="tab-btn" data-tab="history">
                                    History <span class="tab-count" id="historyTabCount">0</span>
                                </button>
                            </div>
                            <div class="host-inline-actions" style="display:flex; gap:8px; flex-wrap:wrap;">
                                <button type="button" id="toggleLockBtn" class="btn btn-sm btn-outline">🔓 Guest Remote Open</button>
                                <button type="button" id="togglePauseBtn" class="btn btn-sm btn-outline">⏸️ Pause Queue</button>
                            </div>
                        </div>

                        <div class="muted small" style="margin: -6px 0 12px;">💡 Tip: Drag the <strong>⋮⋮</strong> handle on any song card to reorder the queue.</div>
                        <div id="hostUpcomingList" class="queue-list"></div>
                        <div id="hostHistoryList" class="queue-list hidden"></div>
                    </section>
                </div>

                <!-- Right Sidebar: Quick Add + Settings + Tools -->
                <div class="left-col">
                    <section class="panel">
                        <div class="panel-header">
                            <h2>➕ Host Quick Add</h2>
                            <span class="badge badge-subtle">Bypasses limits</span>
                        </div>
                        <form id="hostAddForm" class="form-stack" autocomplete="off">
                            <div class="form-group">
                                <label for="hostSingerInput">Singer *</label>
                                <input type="text" id="hostSingerInput" name="singer" maxlength="60" placeholder="Singer name" required>
                            </div>
                            <div class="form-row">
                                <div class="form-group">
                                    <label for="hostTitleInput">Song Title *</label>
                                    <input type="text" id="hostTitleInput" name="title" maxlength="100" placeholder="Song title" required>
                                </div>
                                <div class="form-group">
                                    <label for="hostArtistInput">Artist</label>
                                    <input type="text" id="hostArtistInput" name="artist" maxlength="80" placeholder="Artist">
                                </div>
                            </div>
                            <div class="form-row">
                                <div class="form-group">
                                    <label for="hostKeyInput">Key / Note</label>
                                    <input type="text" id="hostKeyInput" name="key_note" maxlength="40" value="Original Key">
                                </div>
                                <div class="form-group">
                                    <label for="hostYoutubeInput">YouTube URL</label>
                                    <input type="url" id="hostYoutubeInput" name="youtube_url" placeholder="Optional">
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary btn-block">Add to Queue</button>
                        </form>
                    </section>

                    <section class="panel">
                        <div class="panel-header">
                            <h2>📣 Flash TV Announcement</h2>
                            <span class="badge badge-cyan">Live Pop-Up</span>
                        </div>
                        <form id="broadcastForm" class="form-stack" autocomplete="off">
                            <div class="broadcast-presets">
                                <button type="button" class="btn btn-outline btn-xs" data-bc-preset="🎂 Happy Birthday!! 🎉">🎂 Birthday</button>
                                <button type="button" class="btn btn-outline btn-xs" data-bc-preset="🍕 Food &amp; drinks are ready!">🍕 Food Ready</button>
                                <button type="button" class="btn btn-outline btn-xs" data-bc-preset="🍻 Cheers everyone!!">🍻 Cheers!</button>
                                <button type="button" class="btn btn-outline btn-xs" data-bc-preset="⏰ Last 3 songs of the night!">⏰ Last Call</button>
                            </div>
                            <div class="yt-search-row">
                                <input type="text" id="broadcastInput" maxlength="120" placeholder="Type a flash message for the TV screen..." required>
                                <button type="submit" class="btn btn-primary btn-sm">📣 Flash</button>
                            </div>
                        </form>
                    </section>

                    <section class="panel">
                        <div class="panel-header">
                            <h2>⚙️ Room Settings</h2>
                        </div>
                        <form id="settingsForm" class="form-stack">
                            <div class="form-group">
                                <label for="settingTitle">Event / Party Title</label>
                                <input type="text" id="settingTitle" name="party_title" maxlength="60" required>
                            </div>
                            <div class="form-group">
                                <label for="settingAnnouncement">Banner / TV Announcement</label>
                                <input type="text" id="settingAnnouncement" name="announcement" maxlength="160">
                            </div>
                            <div class="form-row">
                                <div class="form-group">
                                    <label for="settingMaxPerSinger">Max Songs / Singer (0 = unlimited)</label>
                                    <input type="number" id="settingMaxPerSinger" name="max_per_singer" min="0" max="20">
                                </div>
                                <div class="form-group">
                                    <label for="settingAvgMin">Avg Minutes / Song</label>
                                    <input type="number" id="settingAvgMin" name="avg_song_minutes" min="1" max="15">
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="settingSkipThreshold">🗳️ Crowd Skip Votes Needed (0 = disabled)</label>
                                <input type="number" id="settingSkipThreshold" name="skip_vote_threshold" min="0" max="10" value="3">
                            </div>
                            <label class="checkbox-inline">
                                <input type="checkbox" id="settingFairRotation" name="fair_rotation" checked>
                                <span><strong>Fair-Play Round-Robin</strong> (rotate singers so newcomers don't wait behind back-to-back songs)</span>
                            </label>
                            <label class="checkbox-inline">
                                <input type="checkbox" id="settingLockGuestControls" name="lock_guest_controls">
                                <span><strong>🔒 Lock TV Remote &amp; Skip</strong> (only Host or the current singer can pause/skip/restart the TV)</span>
                            </label>
                            <div class="form-group">
                                <label>🎨 Live Party Theme (Updates TV &amp; All Phones)</label>
                                <div class="theme-picker" id="themePicker">
                                    <button type="button" class="theme-swatch" data-set-theme="neon"><span class="swatch-dot swatch-neon"></span> Neon Club</button>
                                    <button type="button" class="theme-swatch" data-set-theme="gold"><span class="swatch-dot swatch-gold"></span> KTV Gold</button>
                                    <button type="button" class="theme-swatch" data-set-theme="sunset"><span class="swatch-dot swatch-sunset"></span> Sunset</button>
                                    <button type="button" class="theme-swatch" data-set-theme="cyber"><span class="swatch-dot swatch-cyber"></span> Cyber Cyan</button>
                                    <button type="button" class="theme-swatch" data-set-theme="rose"><span class="swatch-dot swatch-rose"></span> Midnight Rose</button>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-secondary btn-block">Save Settings</button>
                        </form>
                    </section>

                    <section class="panel">
                        <div class="panel-header">
                            <h2>🧹 Queue Tools</h2>
                        </div>
                        <div class="tool-buttons">
                            <button type="button" id="openRecapBtn" class="btn btn-secondary btn-sm">🏆 Party Recap</button>
                            <button type="button" id="clearHistoryBtn" class="btn btn-outline btn-sm">Clear Sung History</button>
                            <button type="button" id="resetQueueBtn" class="btn btn-danger btn-sm">Reset Entire Queue</button>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </main>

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

    <!-- Edit Song Modal -->
    <div id="editModal" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
        <div class="modal-backdrop" data-close-modal></div>
        <div class="modal-card">
            <div class="modal-header">
                <h3 id="editModalTitle">Edit Queue Entry</h3>
                <button type="button" class="icon-btn" data-close-modal aria-label="Close">✕</button>
            </div>
            <form id="editSongForm" class="form-stack">
                <input type="hidden" id="editId" name="id">
                <div class="form-group">
                    <label for="editSinger">Singer *</label>
                    <input type="text" id="editSinger" name="singer" maxlength="60" required>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label for="editTitle">Song Title *</label>
                        <input type="text" id="editTitle" name="title" maxlength="100" required>
                    </div>
                    <div class="form-group">
                        <label for="editArtist">Artist</label>
                        <input type="text" id="editArtist" name="artist" maxlength="80">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label for="editKey">Key / Note</label>
                        <input type="text" id="editKey" name="key_note" maxlength="40">
                    </div>
                    <div class="form-group">
                        <label for="editYoutube">YouTube URL</label>
                        <input type="url" id="editYoutube" name="youtube_url">
                    </div>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-ghost" data-close-modal>Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                </div>
            </form>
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
