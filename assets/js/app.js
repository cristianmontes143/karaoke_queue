(() => {
    'use strict';

    const page = document.body.dataset.page || 'guest';
    const initial = window.__INITIAL_KARAOKE__ || {};
    const roomCode = initial.room || 'MAIN';
    let appState = initial.state || null;
    let isHost = Boolean(initial.is_host);
    let activeTab = 'upcoming';
    let requestMode = 'youtube';
    let lastUpdatedAt = appState ? appState.updated_at : 0;
    let autoNextEnabled = true;
    let ytSearchResults = [];

    // Helpers
    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function getClientToken() {
        try {
            let tok = localStorage.getItem('karaoke_client_token');
            if (!tok) {
                tok = 'cli_' + Math.random().toString(36).slice(2) + Date.now().toString(36);
                localStorage.setItem('karaoke_client_token', tok);
            }
            return tok;
        } catch {
            return '';
        }
    }

    const clientToken = getClientToken();

    function getSavedSinger() {
        try {
            return (localStorage.getItem('karaoke_singer_name') || '').trim();
        } catch {
            return '';
        }
    }

    function saveSinger(name) {
        try {
            if (name && name.trim()) {
                localStorage.setItem('karaoke_singer_name', name.trim());
            }
        } catch {
            // ignore storage restrictions
        }
    }

    function showToast(message, isError = false) {
        const container = document.getElementById('toastContainer');
        if (!container) return;
        const el = document.createElement('div');
        el.className = 'toast' + (isError ? ' toast-error' : '');
        el.textContent = message;
        container.appendChild(el);
        setTimeout(() => {
            el.style.opacity = '0';
            el.style.transition = 'opacity 0.25s ease';
            setTimeout(() => el.remove(), 260);
        }, 3400);
    }

    async function apiPost(payload) {
        const res = await fetch(`api.php?room=${encodeURIComponent(roomCode)}`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Client-Token': clientToken,
                'X-Room-Code': roomCode,
            },
            body: JSON.stringify({ ...payload, client_token: clientToken, room: roomCode }),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            throw new Error(data.error || 'Request failed');
        }
        if (typeof data.is_host === 'boolean') {
            isHost = data.is_host;
        }
        if (data.state) {
            appState = data.state;
            lastUpdatedAt = appState.updated_at || Date.now();
            renderAll();
        }
        return data;
    }

    async function pollState(forceRender = false) {
        try {
            const res = await fetch(`api.php?action=state&room=${encodeURIComponent(roomCode)}&client_token=${encodeURIComponent(clientToken)}`, {
                cache: 'no-store',
                headers: {
                    'X-Client-Token': clientToken,
                    'X-Room-Code': roomCode,
                },
            });
            if (!res.ok) return;
            const data = await res.json();
            if (!data.ok || !data.state) return;

            const hostChanged = typeof data.is_host === 'boolean' && data.is_host !== isHost;
            if (typeof data.is_host === 'boolean') {
                isHost = data.is_host;
            }

            if (forceRender || hostChanged || data.state.updated_at !== lastUpdatedAt) {
                appState = data.state;
                lastUpdatedAt = data.state.updated_at;
                renderAll();
            }
        } catch {
            // Silent retry on next interval
        }
    }

    function formatTimeAgo(unixSec) {
        if (!unixSec) return '';
        const diff = Math.max(0, Math.floor(Date.now() / 1000) - Number(unixSec));
        if (diff < 60) return 'just now';
        const mins = Math.floor(diff / 60);
        if (mins < 60) return `${mins}m ago`;
        const hrs = Math.floor(mins / 60);
        return `${hrs}h ago`;
    }

    // ==================== PERSISTENT YOUTUBE STAGE PLAYER ====================
    const StagePlayer = (() => {
        let apiRequested = false;
        let apiReady = false;
        let player = null;
        let playerReady = false;
        let loadedSongId = null;
        let loadedVideoId = null;
        let pendingVideoId = null;
        let countdownTimer = null;
        let countdownSongId = null;
        let advancingId = null;
        let holdingForScore = false;
        let lastRemoteCmdId = null;
        let osdTimer = null;

        function showTvOsd(text) {
            const el = document.getElementById('tvOsdToast');
            if (!el) return;
            el.textContent = text;
            el.classList.remove('hidden');
            if (osdTimer) clearTimeout(osdTimer);
            osdTimer = setTimeout(() => el.classList.add('hidden'), 2400);
        }

        function seedRemoteCmd(remoteCmd) {
            if (remoteCmd && remoteCmd.id) {
                lastRemoteCmdId = remoteCmd.id;
            }
        }

        function handleRemoteCommand(remoteCmd) {
            if (page !== 'tv' || !remoteCmd || !remoteCmd.id || remoteCmd.id === lastRemoteCmdId) {
                return;
            }
            lastRemoteCmdId = remoteCmd.id;
            if (!player || !playerReady) return;

            const who = remoteCmd.sender ? ` — ${remoteCmd.sender}` : '';
            try {
                switch (remoteCmd.cmd) {
                    case 'toggle_pause': {
                        const st = typeof player.getPlayerState === 'function' ? player.getPlayerState() : 1;
                        if (st === 1) {
                            player.pauseVideo();
                            showTvOsd(`⏸ Paused${who}`);
                        } else {
                            player.playVideo();
                            showTvOsd(`▶ Playing${who}`);
                        }
                        break;
                    }
                    case 'play':
                        player.playVideo();
                        showTvOsd(`▶ Playing${who}`);
                        break;
                    case 'pause':
                        player.pauseVideo();
                        showTvOsd(`⏸ Paused${who}`);
                        break;
                    case 'restart':
                        player.seekTo(0, true);
                        player.playVideo();
                        showTvOsd(`↺ Restarted Song${who}`);
                        break;
                    case 'vol_up': {
                        const cur = typeof player.getVolume === 'function' ? player.getVolume() : 80;
                        const nextVol = Math.min(100, cur + 15);
                        player.unMute();
                        player.setVolume(nextVol);
                        showTvOsd(`🔊 Volume ${nextVol}%${who}`);
                        break;
                    }
                    case 'vol_down': {
                        const cur = typeof player.getVolume === 'function' ? player.getVolume() : 80;
                        const nextVol = Math.max(0, cur - 15);
                        player.setVolume(nextVol);
                        showTvOsd(`🔉 Volume ${nextVol}%${who}`);
                        break;
                    }
                    case 'mute':
                        player.mute();
                        showTvOsd(`🔇 Muted${who}`);
                        break;
                    case 'unmute':
                        player.unMute();
                        showTvOsd(`🔊 Sound On${who}`);
                        break;
                }
            } catch {
                // ignore player transient state errors
            }
        }

        function setHoldForScore(holding) {
            holdingForScore = Boolean(holding);
            if (!player || !playerReady) return;
            try {
                if (holdingForScore) {
                    player.pauseVideo();
                } else if (loadedVideoId) {
                    player.playVideo();
                }
            } catch {
                // ignore
            }
        }

        function ensureYouTubeApi() {
            if (window.YT && window.YT.Player) {
                apiReady = true;
                return;
            }
            if (apiRequested) return;
            apiRequested = true;

            const prevCallback = window.onYouTubeIframeAPIReady;
            window.onYouTubeIframeAPIReady = () => {
                apiReady = true;
                if (typeof prevCallback === 'function') prevCallback();
                if (pendingVideoId) {
                    mountOrLoad(pendingVideoId);
                }
            };

            const tag = document.createElement('script');
            tag.src = 'https://www.youtube.com/iframe_api';
            document.head.appendChild(tag);
        }

        function clearCountdown() {
            if (countdownTimer) {
                clearInterval(countdownTimer);
                countdownTimer = null;
            }
            countdownSongId = null;
            const overlay = document.getElementById('autoNextOverlay');
            if (overlay) overlay.classList.add('hidden');
        }

        function hideErrorOverlay() {
            const errOverlay = document.getElementById('playerErrorOverlay');
            if (errOverlay) errOverlay.classList.add('hidden');
        }

        const failedVideosBySong = new Map();
        let findingAltForSongId = null;

        function recordFailedVideo(song) {
            if (!song || !song.id) return [];
            let set = failedVideosBySong.get(song.id);
            if (!set) {
                set = new Set();
                failedVideosBySong.set(song.id, set);
            }
            if (song.youtube_id) set.add(song.youtube_id);
            return Array.from(set);
        }

        async function tryFindAlternative(song, auto = false) {
            if (!song || !song.id || findingAltForSongId === song.id) return;
            const failedIds = recordFailedVideo(song);
            if (auto && failedIds.length > 3) {
                showErrorOverlay(song, 150, 'Could not find an embeddable version automatically. Try opening on YouTube or skipping.');
                return;
            }

            findingAltForSongId = song.id;
            showErrorOverlay(song, 150, '🔄 Embedding blocked by owner — searching YouTube for a playable karaoke version...', true);

            try {
                const res = await apiPost({
                    action: 'find_alternative',
                    id: song.id,
                    failed_ids: failedIds,
                });
                if (res.replaced) {
                    showToast('🔄 Switched to a playable karaoke version!');
                } else {
                    showErrorOverlay(song, 150);
                }
            } catch (err) {
                showErrorOverlay(song, 150, err.message || 'No other embeddable version found. Open on YouTube or skip to the next song.');
            } finally {
                findingAltForSongId = null;
            }
        }

        function showErrorOverlay(song, code, customMsg = '', isSearching = false) {
            const errOverlay = document.getElementById('playerErrorOverlay');
            if (!errOverlay) return;
            const titleEl = document.getElementById('playerErrorTitle');
            const msgEl = document.getElementById('playerErrorMsg');
            const linkEl = document.getElementById('playerOpenYtLink');
            const tryAltBtn = document.getElementById('playerTryAltBtn');

            if (titleEl) {
                if (isSearching) {
                    titleEl.textContent = 'Finding a playable karaoke track...';
                } else {
                    titleEl.textContent = (code === 101 || code === 150)
                        ? 'Embedding disabled by video owner'
                        : 'Unable to play this YouTube video';
                }
            }
            if (msgEl) {
                msgEl.textContent = customMsg || 'Click "Try Another Version" to swap automatically, open on YouTube, or skip to the next song.';
            }
            if (linkEl && song?.youtube_url) {
                linkEl.href = song.youtube_url;
            }
            if (tryAltBtn) {
                tryAltBtn.disabled = isSearching;
                tryAltBtn.textContent = isSearching ? 'Searching...' : '🔄 Try Another Version';
            }
            errOverlay.classList.remove('hidden');
        }

        async function triggerAdvance(songId, skip = false, manual = false) {
            if (!songId || advancingId === songId) return;
            advancingId = songId;
            clearCountdown();
            hideErrorOverlay();
            try {
                const res = await apiPost({ action: 'auto_next', current_id: songId, skip, manual });
                if (res.advanced && res.next_song) {
                    showToast(`🎤 Up next: ${res.next_song.singer} — ${res.next_song.title}`);
                } else if (res.advanced) {
                    showToast('✨ Song finished! Search YouTube to add the next song.');
                }
            } catch (err) {
                showToast(err.message, true);
            } finally {
                advancingId = null;
            }
        }

        function startAutoNextCountdown(songId) {
            if (!autoNextEnabled || !songId) return;
            clearCountdown();
            countdownSongId = songId;

            const nextUp = appState?.upcoming?.[0] || null;
            const overlay = document.getElementById('autoNextOverlay');
            const titleEl = document.getElementById('autoNextTitle');
            const countEl = document.getElementById('autoNextCountdown');

            if (titleEl) {
                titleEl.textContent = nextUp
                    ? `${nextUp.singer} — ${nextUp.title}`
                    : 'Queue finished — clearing stage';
            }

            let secondsLeft = 3;
            if (countEl) {
                countEl.textContent = nextUp
                    ? `Starting next song in ${secondsLeft}s...`
                    : `Clearing stage in ${secondsLeft}s...`;
            }
            if (overlay) overlay.classList.remove('hidden');

            countdownTimer = setInterval(() => {
                secondsLeft -= 1;
                if (secondsLeft <= 0) {
                    const idToAdvance = countdownSongId;
                    clearCountdown();
                    triggerAdvance(idToAdvance, false);
                    return;
                }
                if (countEl) {
                    countEl.textContent = nextUp
                        ? `Starting next song in ${secondsLeft}s...`
                        : `Clearing stage in ${secondsLeft}s...`;
                }
            }, 1000);
        }

        function mountOrLoad(videoId) {
            const mountEl = document.getElementById('stagePlayerMount');
            if (!mountEl) return;

            pendingVideoId = videoId;
            if (!apiReady || !window.YT || !window.YT.Player) {
                ensureYouTubeApi();
                return;
            }

            hideErrorOverlay();

            const isSilentGuest = page === 'guest';

            if (!player) {
                const playerVars = {
                    autoplay: 1,
                    mute: isSilentGuest ? 1 : 0,
                    rel: 0,
                    modestbranding: 1,
                    playsinline: 1,
                };
                if (window.location && /^https?:\/\//i.test(window.location.origin)) {
                    playerVars.origin = window.location.origin;
                }

                player = new window.YT.Player('stagePlayerMount', {
                    videoId,
                    playerVars,
                    events: {
                        onReady: (e) => {
                            playerReady = true;
                            if (isSilentGuest) {
                                try { e.target.mute(); } catch { /* ignore */ }
                            }
                            if (pendingVideoId && pendingVideoId !== videoId) {
                                e.target.loadVideoById(pendingVideoId);
                            } else if (!holdingForScore) {
                                e.target.playVideo();
                            } else {
                                e.target.pauseVideo();
                            }
                        },
                        onStateChange: (e) => {
                            // 0 === YT.PlayerState.ENDED
                            if (e.data === 0) {
                                const currentSong = appState?.now_singing;
                                if (currentSong && currentSong.id === loadedSongId) {
                                    startAutoNextCountdown(currentSong.id);
                                }
                            } else if (e.data === 1) {
                                if (isSilentGuest) {
                                    try { e.target.mute(); } catch { /* ignore */ }
                                }
                                clearCountdown();
                                hideErrorOverlay();
                            }
                        },
                        onError: (e) => {
                            const currentSong = appState?.now_singing;
                            // Error 100 (removed), 101 / 150 (embed disabled) -> auto-swap to another embeddable version!
                            if (currentSong && (e.data === 101 || e.data === 150 || e.data === 100)) {
                                tryFindAlternative(currentSong, true);
                            } else {
                                showErrorOverlay(currentSong, e.data);
                            }
                        },
                    },
                });
            } else if (playerReady && typeof player.loadVideoById === 'function') {
                if (isSilentGuest) {
                    try { player.mute(); } catch { /* ignore */ }
                }
                if (holdingForScore && typeof player.cueVideoById === 'function') {
                    player.cueVideoById(videoId);
                } else {
                    player.loadVideoById(videoId);
                }
            }
        }

        function sync(nowSinging) {
            const col = document.getElementById('stagePlayerCol');
            if (!col) return;

            const layout = col.closest('.stage-layout');
            const hasVideo = Boolean(nowSinging && nowSinging.youtube_id);

            col.classList.toggle('hidden', !hasVideo);
            if (layout) layout.classList.toggle('has-player', hasVideo);

            if (!hasVideo) {
                clearCountdown();
                hideErrorOverlay();
                if (player && playerReady && typeof player.stopVideo === 'function') {
                    try { player.stopVideo(); } catch { /* ignore */ }
                }
                loadedSongId = null;
                loadedVideoId = null;
                pendingVideoId = null;
                return;
            }

            // Same song & same video -> DO NOT touch player so playback continues smoothly!
            if (loadedSongId === nowSinging.id && loadedVideoId === nowSinging.youtube_id) {
                return;
            }

            clearCountdown();
            hideErrorOverlay();
            loadedSongId = nowSinging.id;
            loadedVideoId = nowSinging.youtube_id;
            mountOrLoad(nowSinging.youtube_id);
        }

        function bindOverlayButtons() {
            const playNowBtn = document.getElementById('autoNextNowBtn');
            const cancelBtn = document.getElementById('autoNextCancelBtn');
            const skipErrBtn = document.getElementById('playerSkipErrBtn');
            const tryAltBtn = document.getElementById('playerTryAltBtn');

            if (playNowBtn) {
                playNowBtn.addEventListener('click', () => {
                    const id = countdownSongId || appState?.now_singing?.id;
                    if (id) triggerAdvance(id, false);
                });
            }
            if (cancelBtn) {
                cancelBtn.addEventListener('click', () => {
                    clearCountdown();
                    showToast('Auto-advance cancelled for this song.');
                });
            }
            if (tryAltBtn) {
                tryAltBtn.addEventListener('click', () => {
                    const song = appState?.now_singing;
                    if (song) tryFindAlternative(song, false);
                });
            }
            if (skipErrBtn) {
                skipErrBtn.addEventListener('click', () => {
                    const id = appState?.now_singing?.id;
                    if (id) triggerAdvance(id, true);
                });
            }
        }

        return {
            sync,
            triggerAdvance,
            clearCountdown,
            bindOverlayButtons,
            seedRemoteCmd,
            handleRemoteCommand,
            setHoldForScore,
        };
    })();

    // ==================== CLASSIC VIDEOKE SCORE CELEBRATION ====================
    const ScoreCelebration = (() => {
        let lastScoreId = null;
        let dismissTimer = null;
        let rollTimer = null;

        function seed(scoreEvent) {
            if (scoreEvent && scoreEvent.id) {
                lastScoreId = scoreEvent.id;
            }
        }

        function playFanfare() {
            try {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (!AudioCtx) return;
                const ctx = new AudioCtx();
                const now = ctx.currentTime;
                // Classic upbeat videoke fanfare arpeggio (C5 - E5 - G5 - C6)
                const notes = [523.25, 659.25, 783.99, 1046.5];
                notes.forEach((freq, i) => {
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = i === notes.length - 1 ? 'triangle' : 'sine';
                    osc.frequency.setValueAtTime(freq, now + i * 0.11);
                    gain.gain.setValueAtTime(0.001, now + i * 0.11);
                    gain.gain.exponentialRampToValueAtTime(0.18, now + i * 0.11 + 0.03);
                    gain.gain.exponentialRampToValueAtTime(0.001, now + i * 0.11 + (i === notes.length - 1 ? 0.85 : 0.32));
                    osc.connect(gain);
                    gain.connect(ctx.destination);
                    osc.start(now + i * 0.11);
                    osc.stop(now + i * 0.11 + 0.9);
                });
                setTimeout(() => ctx.close().catch(() => {}), 1800);
            } catch {
                // ignore browser autoplay restrictions
            }
        }

        function hide() {
            if (dismissTimer) { clearTimeout(dismissTimer); dismissTimer = null; }
            if (rollTimer) { clearInterval(rollTimer); rollTimer = null; }
            const overlay = document.getElementById('scoreCelebrationOverlay');
            if (overlay) overlay.classList.add('hidden');
            StagePlayer.setHoldForScore(false);
        }

        function sync(scoreEvent) {
            if (!scoreEvent || !scoreEvent.id || scoreEvent.id === lastScoreId) {
                return;
            }
            lastScoreId = scoreEvent.id;

            if (page !== 'tv') {
                showToast(`🏆 ${scoreEvent.singer} scored ${scoreEvent.score}/100 — ${scoreEvent.label}`);
                return;
            }

            const overlay = document.getElementById('scoreCelebrationOverlay');
            if (!overlay) return;

            StagePlayer.setHoldForScore(true);
            playFanfare();

            const singerEl = document.getElementById('scoreSingerName');
            const songEl = document.getElementById('scoreSongTitle');
            const numEl = document.getElementById('scoreNumber');
            const labelEl = document.getElementById('scoreLabel');
            const rxEl = document.getElementById('scoreReactionsLine');

            if (singerEl) singerEl.textContent = scoreEvent.singer || 'Singer';
            if (songEl) songEl.textContent = scoreEvent.title || '';
            if (labelEl) labelEl.textContent = scoreEvent.label || 'GREAT PERFORMANCE!';
            if (rxEl) rxEl.textContent = `🔥 ${Number(scoreEvent.cheers || 0)} Crowd Reactions`;

            const targetScore = Number(scoreEvent.score || 90);
            let current = Math.max(50, targetScore - 28);
            if (numEl) numEl.textContent = String(current);
            overlay.classList.remove('hidden');

            if (rollTimer) clearInterval(rollTimer);
            rollTimer = setInterval(() => {
                current += 2;
                if (current >= targetScore) {
                    current = targetScore;
                    clearInterval(rollTimer);
                    rollTimer = null;
                }
                if (numEl) numEl.textContent = String(current);
            }, 35);

            if (dismissTimer) clearTimeout(dismissTimer);
            dismissTimer = setTimeout(hide, 4800);
        }

        function bindDismiss() {
            const btn = document.getElementById('scoreDismissBtn');
            if (btn) btn.addEventListener('click', hide);
        }

        return { seed, sync, hide, bindDismiss };
    })();

    // ==================== LIVE FLOATING CROWD REACTIONS ====================
    const LiveReactions = (() => {
        const seenIds = new Set();
        let seeded = false;

        function seedInitial(reactions) {
            if (seeded) return;
            seeded = true;
            if (Array.isArray(reactions)) {
                reactions.forEach((r) => {
                    if (r && r.id) seenIds.add(r.id);
                });
            }
        }

        function spawn(rx) {
            const layer = document.getElementById('reactionLayer');
            if (!layer || !rx) return;

            const bubble = document.createElement('div');
            bubble.className = 'floating-rx';

            const leftPct = 8 + Math.random() * 72;
            const driftX = Math.round((Math.random() - 0.5) * 70);
            bubble.style.left = `${leftPct}%`;
            bubble.style.setProperty('--drift-x', `${driftX}px`);

            const emojiSpan = document.createElement('span');
            emojiSpan.className = 'floating-rx-emoji';
            emojiSpan.textContent = rx.emoji || '🔥';
            bubble.appendChild(emojiSpan);

            const hasSender = Boolean(rx.sender && String(rx.sender).trim());
            const hasMsg = Boolean(rx.message && String(rx.message).trim());
            if (hasSender || hasMsg) {
                const textSpan = document.createElement('span');
                textSpan.className = 'floating-rx-text';
                if (hasSender) {
                    const sEl = document.createElement('span');
                    sEl.className = 'floating-rx-sender';
                    sEl.textContent = hasMsg ? `${rx.sender}:` : rx.sender;
                    textSpan.appendChild(sEl);
                }
                if (hasMsg) {
                    textSpan.appendChild(document.createTextNode(rx.message));
                }
                bubble.appendChild(textSpan);
            }

            layer.appendChild(bubble);
            const ttl = page === 'tv' ? 4500 : 3700;
            setTimeout(() => bubble.remove(), ttl);
        }

        function sync(reactions) {
            if (!seeded) {
                seedInitial(reactions);
                return;
            }
            if (!Array.isArray(reactions)) return;
            reactions.forEach((rx) => {
                if (!rx || !rx.id || seenIds.has(rx.id)) return;
                seenIds.add(rx.id);
                spawn(rx);
            });
            // Prevent unbounded memory growth over long karaoke nights
            if (seenIds.size > 400) {
                const keep = new Set(reactions.map((r) => r.id));
                seenIds.clear();
                keep.forEach((id) => seenIds.add(id));
            }
        }

        async function send(type, message = '') {
            const singerInput = document.getElementById('singerInput');
            const sender = (singerInput?.value || getSavedSinger() || '').trim();
            const res = await apiPost({
                action: 'react',
                type,
                sender,
                message,
            });
            if (res.reaction && res.reaction.id && !seenIds.has(res.reaction.id)) {
                seenIds.add(res.reaction.id);
                spawn(res.reaction);
            }
        }

        return { seedInitial, sync, send };
    })();

    // ==================== LIVE PARTY SOUNDBOARD (WEB AUDIO ON TV) ====================
    const PartySoundboard = (() => {
        const seenSfxIds = new Set();
        let seeded = false;

        function seed(sfxList) {
            if (seeded) return;
            seeded = true;
            if (Array.isArray(sfxList)) {
                sfxList.forEach((s) => { if (s && s.id) seenSfxIds.add(s.id); });
            }
        }

        function createNoiseBuffer(ctx, durationSec) {
            const length = Math.floor(ctx.sampleRate * durationSec);
            const buffer = ctx.createBuffer(1, length, ctx.sampleRate);
            const data = buffer.getChannelData(0);
            for (let i = 0; i < length; i++) {
                data[i] = Math.random() * 2 - 1;
            }
            return buffer;
        }

        function playSynth(sfx) {
            try {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (!AudioCtx) return;
                const ctx = new AudioCtx();
                const now = ctx.currentTime;

                if (sfx === 'applause') {
                    // Layered bandpass-filtered noise bursts simulating crowd claps
                    const noise = createNoiseBuffer(ctx, 0.14);
                    for (let i = 0; i < 24; i++) {
                        const t = now + (i * 0.065) + Math.random() * 0.03;
                        const src = ctx.createBufferSource();
                        src.buffer = noise;
                        const filter = ctx.createBiquadFilter();
                        filter.type = 'bandpass';
                        filter.frequency.value = 950 + Math.random() * 1400;
                        filter.Q.value = 1.6;
                        const gain = ctx.createGain();
                        gain.gain.setValueAtTime(0.001, t);
                        gain.gain.exponentialRampToValueAtTime(0.14, t + 0.012);
                        gain.gain.exponentialRampToValueAtTime(0.001, t + 0.12);
                        src.connect(filter).connect(gain).connect(ctx.destination);
                        src.start(t);
                        src.stop(t + 0.13);
                    }
                    setTimeout(() => ctx.close().catch(() => {}), 2200);
                } else if (sfx === 'airhorn') {
                    // Classic 3-blast party airhorn
                    const blasts = [[0, 0.14], [0.18, 0.14], [0.36, 0.55]];
                    const freqs = [392, 493.88, 587.33];
                    blasts.forEach(([offset, dur]) => {
                        freqs.forEach((f) => {
                            const osc = ctx.createOscillator();
                            const gain = ctx.createGain();
                            osc.type = 'sawtooth';
                            osc.frequency.setValueAtTime(f * 0.96, now + offset);
                            osc.frequency.exponentialRampToValueAtTime(f, now + offset + 0.03);
                            gain.gain.setValueAtTime(0.001, now + offset);
                            gain.gain.linearRampToValueAtTime(0.11, now + offset + 0.02);
                            gain.gain.exponentialRampToValueAtTime(0.001, now + offset + dur);
                            osc.connect(gain).connect(ctx.destination);
                            osc.start(now + offset);
                            osc.stop(now + offset + dur + 0.02);
                        });
                    });
                    setTimeout(() => ctx.close().catch(() => {}), 1400);
                } else if (sfx === 'drumroll') {
                    // Accelerating snare roll + bright cymbal crash
                    const hitBuf = createNoiseBuffer(ctx, 0.08);
                    for (let i = 0; i < 18; i++) {
                        const t = now + i * 0.065;
                        const src = ctx.createBufferSource();
                        src.buffer = hitBuf;
                        const hp = ctx.createBiquadFilter();
                        hp.type = 'highpass';
                        hp.frequency.value = 1200;
                        const g = ctx.createGain();
                        const vol = 0.05 + (i / 18) * 0.14;
                        g.gain.setValueAtTime(vol, t);
                        g.gain.exponentialRampToValueAtTime(0.001, t + 0.055);
                        src.connect(hp).connect(g).connect(ctx.destination);
                        src.start(t);
                        src.stop(t + 0.06);
                    }
                    const crash = ctx.createBufferSource();
                    crash.buffer = createNoiseBuffer(ctx, 0.7);
                    const chp = ctx.createBiquadFilter();
                    chp.type = 'highpass';
                    chp.frequency.value = 3500;
                    const cg = ctx.createGain();
                    cg.gain.setValueAtTime(0.22, now + 1.2);
                    cg.gain.exponentialRampToValueAtTime(0.001, now + 1.85);
                    crash.connect(chp).connect(cg).connect(ctx.destination);
                    crash.start(now + 1.2);
                    crash.stop(now + 1.9);
                    setTimeout(() => ctx.close().catch(() => {}), 2200);
                } else if (sfx === 'rimshot') {
                    // Ba-Dum-Tss!
                    const kick = (t, startF, endF) => {
                        const o = ctx.createOscillator();
                        const g = ctx.createGain();
                        o.frequency.setValueAtTime(startF, t);
                        o.frequency.exponentialRampToValueAtTime(endF, t + 0.12);
                        g.gain.setValueAtTime(0.28, t);
                        g.gain.exponentialRampToValueAtTime(0.001, t + 0.15);
                        o.connect(g).connect(ctx.destination);
                        o.start(t);
                        o.stop(t + 0.16);
                    };
                    kick(now, 180, 70);
                    kick(now + 0.18, 240, 110);
                    const tss = ctx.createBufferSource();
                    tss.buffer = createNoiseBuffer(ctx, 0.55);
                    const hp = ctx.createBiquadFilter();
                    hp.type = 'highpass';
                    hp.frequency.value = 4500;
                    const tg = ctx.createGain();
                    tg.gain.setValueAtTime(0.2, now + 0.36);
                    tg.gain.exponentialRampToValueAtTime(0.001, now + 0.88);
                    tss.connect(hp).connect(tg).connect(ctx.destination);
                    tss.start(now + 0.36);
                    tss.stop(now + 0.9);
                    setTimeout(() => ctx.close().catch(() => {}), 1300);
                } else {
                    // Party Cheer bright ascending chord
                    [523.25, 659.25, 783.99, 987.77, 1046.5].forEach((freq, i) => {
                        const osc = ctx.createOscillator();
                        const gain = ctx.createGain();
                        osc.type = 'triangle';
                        osc.frequency.setValueAtTime(freq, now + i * 0.06);
                        gain.gain.setValueAtTime(0.001, now + i * 0.06);
                        gain.gain.linearRampToValueAtTime(0.16, now + i * 0.06 + 0.02);
                        gain.gain.exponentialRampToValueAtTime(0.001, now + i * 0.06 + 0.45);
                        osc.connect(gain).connect(ctx.destination);
                        osc.start(now + i * 0.06);
                        osc.stop(now + i * 0.06 + 0.5);
                    });
                    setTimeout(() => ctx.close().catch(() => {}), 1200);
                }
            } catch {
                // ignore audio restrictions
            }
        }

        function sync(sfxList) {
            if (!seeded) {
                seed(sfxList);
                return;
            }
            if (!Array.isArray(sfxList)) return;
            sfxList.forEach((ev) => {
                if (!ev || !ev.id || seenSfxIds.has(ev.id)) return;
                seenSfxIds.add(ev.id);
                if (page === 'tv') {
                    playSynth(ev.sfx);
                    const osd = document.getElementById('tvOsdToast');
                    if (osd) {
                        const who = ev.sender ? ` — ${ev.sender}` : '';
                        osd.textContent = `${ev.emoji || '🔊'} ${ev.label || 'Sound FX'}${who}`;
                        osd.classList.remove('hidden');
                        setTimeout(() => osd.classList.add('hidden'), 2200);
                    }
                }
            });
        }

        return { seed, sync };
    })();

    // ==================== PERSONAL FAVORITES (SAVED ON PHONE) ====================
    const FavoritesStore = (() => {
        const KEY = 'karaoke_favorites_v1';

        function load() {
            try {
                const raw = localStorage.getItem(KEY);
                const parsed = raw ? JSON.parse(raw) : [];
                return Array.isArray(parsed) ? parsed : [];
            } catch {
                return [];
            }
        }

        function save(list) {
            try {
                localStorage.setItem(KEY, JSON.stringify(list.slice(0, 60)));
            } catch {
                // ignore quota errors
            }
        }

        function has(videoId) {
            if (!videoId) return false;
            return load().some((f) => f.video_id === videoId);
        }

        function toggle(item) {
            if (!item || !item.video_id) return false;
            const list = load();
            const idx = list.findIndex((f) => f.video_id === item.video_id);
            if (idx >= 0) {
                list.splice(idx, 1);
                save(list);
                return false;
            }
            list.unshift({
                video_id: item.video_id,
                title: item.title || 'Karaoke Track',
                channel: item.channel || item.artist || 'YouTube Karaoke',
                duration: item.duration || '',
                thumbnail: item.thumbnail || `https://i.ytimg.com/vi/${item.video_id}/mqdefault.jpg`,
                url: item.url || `https://www.youtube.com/watch?v=${item.video_id}`,
            });
            save(list);
            return true;
        }

        return { load, has, toggle };
    })();

    function renderFavoritesList() {
        const listEl = document.getElementById('favoritesList');
        const countEl = document.getElementById('favTabCount');
        const favs = FavoritesStore.load();
        if (countEl) countEl.textContent = String(favs.length);
        if (!listEl) return;

        if (favs.length === 0) {
            listEl.innerHTML = `
                <div class="empty-state" style="padding: 26px 14px;">
                    <div class="empty-icon">⭐</div>
                    <strong>No saved favorites yet</strong>
                    <p class="small">Tap the ☆ star on any YouTube search result or queued song to save it here for 1-tap re-queueing.</p>
                </div>
            `;
            return;
        }

        const stageIsEmpty = !appState?.now_singing;
        const pausedForGuest = Boolean(appState?.settings?.is_paused && !isHost);

        listEl.innerHTML = favs.map((vid, idx) => `
            <div class="yt-result-card">
                <div class="yt-thumb-wrap" data-fav-queue-idx="${idx}" title="Queue from Favorites">
                    <img src="${escapeHtml(vid.thumbnail)}" alt="" loading="lazy">
                    ${vid.duration ? `<span class="yt-duration">${escapeHtml(vid.duration)}</span>` : ''}
                </div>
                <div class="yt-result-body">
                    <div class="yt-result-title" title="${escapeHtml(vid.title)}">${escapeHtml(vid.title)}</div>
                    <div class="yt-result-channel">${escapeHtml(vid.channel)}</div>
                    <div class="yt-result-actions">
                        <button type="button" class="btn btn-primary btn-xs" data-fav-queue-idx="${idx}" ${pausedForGuest ? 'disabled' : ''}>
                            ${stageIsEmpty ? '🎤 Play Now' : '➕ Queue'}
                        </button>
                        <button type="button" class="btn btn-outline btn-xs" data-fav-remove="${escapeHtml(vid.video_id)}" title="Remove from Favorites">★ Saved</button>
                    </div>
                </div>
            </div>
        `).join('');
    }

    // Video Modal (used for host preview or non-stage video checks)
    function openVideoModal(youtubeId, title) {
        const modal = document.getElementById('videoModal');
        const titleEl = document.getElementById('videoModalTitle');
        const wrap = document.getElementById('videoFrameWrap');
        if (!modal || !wrap) return;

        titleEl.textContent = title || 'Karaoke Video';
        wrap.innerHTML = `<iframe src="https://www.youtube.com/embed/${encodeURIComponent(youtubeId)}?autoplay=1&rel=0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>`;
        modal.classList.remove('hidden');
    }

    function closeAllModals() {
        document.querySelectorAll('.modal').forEach((m) => m.classList.add('hidden'));
        const wrap = document.getElementById('videoFrameWrap');
        if (wrap) wrap.innerHTML = '';
    }

    // ==================== YOUTUBE SEARCH ====================
    async function runYouTubeSearch(rawQuery) {
        const query = rawQuery.trim();
        const statusEl = document.getElementById('ytSearchStatus');
        const listEl = document.getElementById('ytResultsList');
        const btn = document.getElementById('ytSearchBtn');
        const autoKaraoke = document.getElementById('ytAutoKaraoke')?.checked ?? true;

        if (!query) {
            showToast('Type a song or artist to search YouTube.', true);
            return;
        }

        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Searching...';
        }
        if (statusEl) statusEl.textContent = `Searching YouTube for "${query}"...`;
        if (listEl) listEl.innerHTML = '';

        try {
            const url = `api.php?action=yt_search&q=${encodeURIComponent(query)}&karaoke=${autoKaraoke ? '1' : '0'}&limit=8`;
            const res = await fetch(url, { cache: 'no-store' });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'YouTube search failed.');
            }

            ytSearchResults = Array.isArray(data.results) ? data.results : [];
            if (statusEl) {
                const cacheTag = data.cached ? ' ⚡ (instant cache)' : '';
                statusEl.textContent = ytSearchResults.length > 0
                    ? `Showing ${ytSearchResults.length} playable tracks for "${data.query}"${cacheTag}:`
                    : `No playable videos found for "${data.query}". Try a different song name.`;
            }
            renderYouTubeResults();
        } catch (err) {
            ytSearchResults = [];
            if (statusEl) {
                statusEl.innerHTML = `<span style="color:#fecdd3;">${escapeHtml(err.message)}</span> — You can also paste any YouTube URL in the <strong>Manual / Paste URL</strong> tab.`;
            }
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Search';
            }
        }
    }

    function renderYouTubeResults() {
        const listEl = document.getElementById('ytResultsList');
        if (!listEl) return;

        const stageIsEmpty = !appState?.now_singing;
        const pausedForGuest = Boolean(appState?.settings?.is_paused && !isHost);

        listEl.innerHTML = ytSearchResults.map((vid, idx) => {
            const isFav = FavoritesStore.has(vid.video_id);
            return `
            <div class="yt-result-card">
                <div class="yt-thumb-wrap" data-yt-queue-idx="${idx}" title="Click to queue this karaoke track">
                    <img src="${escapeHtml(vid.thumbnail)}" alt="" loading="lazy">
                    ${vid.duration ? `<span class="yt-duration">${escapeHtml(vid.duration)}</span>` : ''}
                </div>
                <div class="yt-result-body">
                    <div class="yt-result-title" title="${escapeHtml(vid.title)}">${escapeHtml(vid.title)}</div>
                    <div class="yt-result-channel">${escapeHtml(vid.channel)}${vid.views ? ' • ' + escapeHtml(vid.views) : ''}</div>
                    <div class="yt-result-actions">
                        <button type="button" class="btn btn-primary btn-xs" data-yt-queue-idx="${idx}" ${pausedForGuest ? 'disabled' : ''}>
                            ${stageIsEmpty ? '🎤 Play Now' : '➕ Add to Queue'}
                        </button>
                        <button type="button" class="btn btn-outline btn-xs ${isFav ? 'is-fav' : ''}" data-yt-fav-idx="${idx}" title="${isFav ? 'Remove from Favorites' : 'Save to My Favorites'}">
                            ${isFav ? '⭐' : '☆'}
                        </button>
                        <a href="${escapeHtml(vid.url)}" target="_blank" rel="noopener" class="btn btn-ghost btn-xs">YT ↗</a>
                    </div>
                </div>
            </div>
        `;
        }).join('');
    }

    async function queueVideoObject(vid, buttonEl) {
        if (!vid) return;

        const singerInput = document.getElementById('singerInput');
        let singer = (singerInput?.value || '').trim();
        if (!singer) {
            singer = getSavedSinger();
            if (singer && singerInput) singerInput.value = singer;
        }
        if (!singer) {
            showToast('Please enter your name first so we know who is singing!', true);
            singerInput?.focus();
            return;
        }

        const originalText = buttonEl ? buttonEl.textContent : '';
        try {
            if (buttonEl) {
                buttonEl.disabled = true;
                buttonEl.textContent = 'Adding...';
            }

            const openDuet = Boolean(document.getElementById('ytOpenDuet')?.checked);
            const res = await apiPost({
                action: 'add',
                singer,
                title: vid.title,
                artist: vid.channel || 'YouTube Karaoke',
                key_note: openDuet ? 'Duet' : 'YouTube Karaoke',
                duet_open: openDuet,
                youtube_url: vid.url,
                duration: vid.duration || '',
            });

            saveSinger(singer);
            if (buttonEl) {
                buttonEl.textContent = res.started_immediately ? '🎤 Playing!' : '✓ Queued!';
                setTimeout(() => {
                    buttonEl.disabled = false;
                    buttonEl.textContent = !appState?.now_singing ? '🎤 Play Now' : '➕ Add to Queue';
                }, 1600);
            }

            if (res.started_immediately) {
                showToast(`🎤 Now playing "${vid.title}" for ${singer}!`);
            } else {
                const pos = res.state?.upcoming?.length || '';
                showToast(`✅ Queued #${pos} for ${singer} — will play automatically after the current song!`);
            }
        } catch (err) {
            showToast(err.message, true);
            if (buttonEl) {
                buttonEl.disabled = false;
                buttonEl.textContent = originalText || '➕ Add to Queue';
            }
        }
    }

    async function queueYouTubeResult(index, buttonEl) {
        return queueVideoObject(ytSearchResults[index], buttonEl);
    }

    // ==================== THEME, TURN ALERT & PARTY RECAP ====================
    const THEME_COLORS = {
        neon: '#ec4899',
        gold: '#f59e0b',
        sunset: '#f97316',
        cyber: '#06b6d4',
        rose: '#e11d48',
    };

    function applyTheme(theme) {
        const valid = THEME_COLORS[theme] ? theme : 'neon';
        if (document.body.dataset.theme !== valid) {
            document.body.dataset.theme = valid;
        }
        const metaTheme = document.querySelector('meta[name="theme-color"]');
        if (metaTheme) metaTheme.setAttribute('content', THEME_COLORS[valid]);

        document.querySelectorAll('[data-set-theme]').forEach((btn) => {
            btn.classList.toggle('active', btn.dataset.setTheme === valid);
        });
    }

    const TurnAlert = (() => {
        let lastAlertKey = '';
        let dismissedKey = '';

        function singerMatchesMe(song) {
            if (!song) return false;
            if (song.can_cancel) return true;
            const me = getSavedSinger().toLowerCase();
            if (!me) return false;
            const parts = String(song.singer || '').toLowerCase().split('&').map((s) => s.trim());
            return parts.includes(me);
        }

        function check(state) {
            if (page !== 'guest' || !state) return;
            const banner = document.getElementById('turnAlertBanner');
            const iconEl = document.getElementById('turnAlertIcon');
            const titleEl = document.getElementById('turnAlertTitle');
            const msgEl = document.getElementById('turnAlertMsg');
            if (!banner) return;

            const singing = state.now_singing;
            const onDeck = state.upcoming?.[0] || null;

            let key = '';
            let mode = '';
            let song = null;

            if (singing && singerMatchesMe(singing)) {
                key = `stage:${singing.id}`;
                mode = 'stage';
                song = singing;
            } else if (onDeck && singerMatchesMe(onDeck)) {
                key = `deck:${onDeck.id}`;
                mode = 'deck';
                song = onDeck;
            }

            if (!key || key === dismissedKey) {
                banner.classList.add('hidden');
                return;
            }

            banner.classList.toggle('on-stage', mode === 'stage');
            if (iconEl) iconEl.textContent = mode === 'stage' ? '🎤' : '⚡';
            if (titleEl) {
                titleEl.textContent = mode === 'stage'
                    ? "IT'S YOUR TURN ON STAGE!"
                    : "YOU'RE UP NEXT (#1 ON DECK)!";
            }
            if (msgEl) {
                msgEl.textContent = mode === 'stage'
                    ? `Grab the mic — "${song.title}" is playing now!`
                    : `Get ready! "${song.title}" starts right after the current song.`;
            }
            banner.classList.remove('hidden');

            if (key !== lastAlertKey) {
                lastAlertKey = key;
                try {
                    if (typeof navigator.vibrate === 'function') {
                        navigator.vibrate(mode === 'stage' ? [220, 90, 220, 90, 320] : [160, 80, 160]);
                    }
                } catch {
                    // ignore vibration restrictions
                }
            }
        }

        function dismiss() {
            dismissedKey = lastAlertKey;
            const banner = document.getElementById('turnAlertBanner');
            if (banner) banner.classList.add('hidden');
        }

        return { check, dismiss };
    })();

    function buildRecapText(state) {
        const recap = state?.recap || {};
        const title = state?.settings?.party_title || 'Karaoke Night';
        const lines = [
            `🎤 ${title}${roomCode !== 'MAIN' ? ` (Room ${roomCode})` : ''} — Party Recap!`,
            `🎶 Songs Sung: ${recap.total_songs || 0} | 🧑 Singers: ${recap.unique_singers || 0} | 🔥 Reactions: ${recap.total_reactions || 0}`,
        ];
        if (Array.isArray(recap.top_singers) && recap.top_singers.length > 0) {
            lines.push('', '👑 Top Singers:');
            recap.top_singers.forEach((s, i) => {
                const medal = i === 0 ? '🥇' : (i === 1 ? '🥈' : '🥉');
                lines.push(`${medal} ${s.singer} — ${s.best_score ? `Score ${s.best_score}/100` : `${s.total_reactions} reactions`} (${s.songs_sung} song${s.songs_sung === 1 ? '' : 's'})`);
            });
        }
        if (recap.highest_score_song) {
            lines.push('', `🏆 Highest Score: ${recap.highest_score_song.singer} (${recap.highest_score_song.score}/100) — "${recap.highest_score_song.title}"`);
        }
        if (recap.most_reacted_song) {
            lines.push(`🔥 Crowd Favorite: ${recap.most_reacted_song.singer} (${recap.most_reacted_song.cheers} reactions) — "${recap.most_reacted_song.title}"`);
        }
        return lines.join('\n');
    }

    function renderRecapModal() {
        const container = document.getElementById('recapContent');
        if (!container || !appState) return;
        const recap = appState.recap || {};
        const top3 = Array.isArray(recap.top_singers) ? recap.top_singers : [];

        container.innerHTML = `
            <div class="recap-stats-grid">
                <div class="recap-stat">
                    <strong>${Number(recap.total_songs || 0)}</strong>
                    <span>Songs Sung</span>
                </div>
                <div class="recap-stat">
                    <strong>${Number(recap.unique_singers || 0)}</strong>
                    <span>Singers</span>
                </div>
                <div class="recap-stat">
                    <strong>${Number(recap.total_reactions || 0)}</strong>
                    <span>Crowd Reactions</span>
                </div>
            </div>
            ${top3.length > 0 ? `
                <div class="recap-section-title">👑 Top Singers Tonight</div>
                <div class="recap-awards">
                    ${top3.map((s, i) => `
                        <div class="recap-award">
                            <div>
                                <strong>${i === 0 ? '🥇' : (i === 1 ? '🥈' : '🥉')} ${escapeHtml(s.singer)}</strong>
                                <div class="muted small">${s.songs_sung} song${s.songs_sung === 1 ? '' : 's'} • 🔥 ${s.total_reactions} reactions</div>
                            </div>
                            ${s.best_score ? `<span class="score-pill">🏆 ${s.best_score}</span>` : ''}
                        </div>
                    `).join('')}
                </div>
            ` : `<div class="empty-state" style="padding:20px;"><strong>No finished songs yet tonight!</strong><p class="small">Complete a song to generate awards and scores.</p></div>`}
            ${(recap.highest_score_song || recap.most_reacted_song) ? `
                <div class="recap-section-title">🌟 Night Awards</div>
                <div class="recap-awards">
                    ${recap.highest_score_song ? `
                        <div class="recap-award">
                            <div>
                                <strong>🏆 Highest Videoke Score</strong>
                                <div class="muted small">${escapeHtml(recap.highest_score_song.singer)} — ${escapeHtml(recap.highest_score_song.title)}</div>
                            </div>
                            <span class="score-pill">${recap.highest_score_song.score}/100</span>
                        </div>
                    ` : ''}
                    ${recap.most_reacted_song ? `
                        <div class="recap-award">
                            <div>
                                <strong>🔥 Most-Reacted Performance</strong>
                                <div class="muted small">${escapeHtml(recap.most_reacted_song.singer)} — ${escapeHtml(recap.most_reacted_song.title)}</div>
                            </div>
                            <span class="badge badge-accent">🔥 ${recap.most_reacted_song.cheers}</span>
                        </div>
                    ` : ''}
                </div>
            ` : ''}
        `;
    }

    // ==================== CONFETTI EXPLOSION, HYPE METER & FLASH BROADCAST ====================
    const ConfettiBurst = (() => {
        let particles = [];
        let animId = null;

        function fire(count = 130) {
            const canvas = document.getElementById('confettiCanvas');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');
            if (!ctx) return;

            canvas.width = window.innerWidth;
            canvas.height = window.innerHeight;

            const colors = ['#ec4899', '#22d3ee', '#fde047', '#a855f7', '#34d399', '#fb923c', '#ffffff'];
            for (let i = 0; i < count; i++) {
                const fromLeft = i % 2 === 0;
                particles.push({
                    x: fromLeft ? canvas.width * 0.15 : canvas.width * 0.85,
                    y: canvas.height * 0.72,
                    vx: (fromLeft ? 1 : -1) * (3 + Math.random() * 11) + (Math.random() - 0.5) * 6,
                    vy: -(9 + Math.random() * 13),
                    size: 6 + Math.random() * 7,
                    color: colors[Math.floor(Math.random() * colors.length)],
                    rot: Math.random() * Math.PI * 2,
                    vrot: (Math.random() - 0.5) * 0.28,
                    alpha: 1,
                });
            }

            if (animId) return;
            const step = () => {
                ctx.clearRect(0, 0, canvas.width, canvas.height);
                particles = particles.filter((p) => p.alpha > 0.02 && p.y < canvas.height + 40);
                for (const p of particles) {
                    p.x += p.vx;
                    p.y += p.vy;
                    p.vy += 0.34;
                    p.vx *= 0.99;
                    p.rot += p.vrot;
                    if (p.y > canvas.height * 0.78) p.alpha -= 0.02;

                    ctx.save();
                    ctx.globalAlpha = Math.max(0, p.alpha);
                    ctx.translate(p.x, p.y);
                    ctx.rotate(p.rot);
                    ctx.fillStyle = p.color;
                    ctx.fillRect(-p.size / 2, -p.size / 3, p.size, p.size * 0.65);
                    ctx.restore();
                }
                if (particles.length > 0) {
                    animId = requestAnimationFrame(step);
                } else {
                    ctx.clearRect(0, 0, canvas.width, canvas.height);
                    animId = null;
                }
            };
            animId = requestAnimationFrame(step);
        }

        return { fire };
    })();

    const HypeTracker = (() => {
        const HYPE_GOAL = 15;
        let lastSongId = null;
        let lastMilestone = 0;
        let seeded = false;

        function seed(nowSinging) {
            seeded = true;
            if (nowSinging && nowSinging.id) {
                lastSongId = nowSinging.id;
                lastMilestone = Math.floor(Number(nowSinging.cheers || 0) / HYPE_GOAL);
            }
        }

        function check(nowSinging) {
            if (page !== 'tv') return;
            if (!nowSinging || !nowSinging.id) {
                lastSongId = null;
                lastMilestone = 0;
                return;
            }
            const cheers = Number(nowSinging.cheers || 0);
            const milestone = Math.floor(cheers / HYPE_GOAL);
            if (!seeded) {
                seed(nowSinging);
                return;
            }
            if (nowSinging.id !== lastSongId) {
                lastSongId = nowSinging.id;
                lastMilestone = milestone;
                return;
            }
            if (milestone > lastMilestone) {
                lastMilestone = milestone;
                ConfettiBurst.fire(150);
                const osd = document.getElementById('tvOsdToast');
                if (osd) {
                    osd.textContent = `🔥🔥🔥 ${nowSinging.singer} IS ON FIRE!! (${cheers} reactions!)`;
                    osd.classList.remove('hidden');
                    setTimeout(() => osd.classList.add('hidden'), 3200);
                }
            }
        }

        return { seed, check, HYPE_GOAL };
    })();

    const FlashBroadcast = (() => {
        let lastBcId = null;
        let hideTimer = null;

        function seed(bc) {
            if (bc && bc.id) lastBcId = bc.id;
        }

        function playAttentionChime() {
            try {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (!AudioCtx) return;
                const ctx = new AudioCtx();
                const now = ctx.currentTime;
                [659.25, 880].forEach((freq, i) => {
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = 'sine';
                    osc.frequency.setValueAtTime(freq, now + i * 0.14);
                    gain.gain.setValueAtTime(0.001, now + i * 0.14);
                    gain.gain.linearRampToValueAtTime(0.18, now + i * 0.14 + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.001, now + i * 0.14 + 0.45);
                    osc.connect(gain).connect(ctx.destination);
                    osc.start(now + i * 0.14);
                    osc.stop(now + i * 0.14 + 0.5);
                });
                setTimeout(() => ctx.close().catch(() => {}), 1100);
            } catch {
                // ignore
            }
        }

        function sync(bc) {
            if (page !== 'tv' || !bc || !bc.id || bc.id === lastBcId) return;
            lastBcId = bc.id;

            const banner = document.getElementById('tvBroadcastBanner');
            const emojiEl = document.getElementById('tvBcEmoji');
            const msgEl = document.getElementById('tvBcMsg');
            if (!banner) return;

            if (emojiEl) emojiEl.textContent = bc.emoji || '📣';
            if (msgEl) msgEl.textContent = bc.message || '';
            banner.classList.remove('hidden');
            playAttentionChime();

            if (hideTimer) clearTimeout(hideTimer);
            hideTimer = setTimeout(() => banner.classList.add('hidden'), 8500);
        }

        return { seed, sync };
    })();

    // ==================== INTERACTIVE SPIN-THE-KARAOKE-WHEEL ====================
    const KaraokeWheel = (() => {
        const VIBES = [
            { label: 'OPM Hugot', query: 'OPM hugot karaoke', color: '#ec4899' },
            { label: '90s Pop', query: '90s pop hits karaoke', color: '#8b5cf6' },
            { label: 'Rock Anthems', query: 'classic rock anthem karaoke', color: '#06b6d4' },
            { label: 'Power Ballads', query: 'power ballad karaoke', color: '#f59e0b' },
            { label: 'Pinoy Rock', query: 'OPM rock classics karaoke', color: '#10b981' },
            { label: '2000s Hits', query: '2000s throwbacks karaoke', color: '#f97316' },
            { label: 'Love Duets', query: 'best karaoke duets', color: '#e11d48' },
            { label: 'Rap / Hip-Hop', query: 'classic hip hop rap karaoke', color: '#6366f1' },
        ];

        const DARES = [
            { label: 'Pick a Duet!', text: '🎭 Dare: Pick a random Duet Partner!', color: '#ec4899' },
            { label: 'Crowd Picks!', text: '🎭 Dare: Let the crowd pick your next song!', color: '#8b5cf6' },
            { label: 'Funny Accent', text: '🎭 Dare: Sing the first verse in a dramatic voice!', color: '#06b6d4' },
            { label: 'High-Five All', text: '🎭 Dare: High-five everyone before starting!', color: '#f59e0b' },
            { label: 'Stand Up!', text: '🎭 Dare: Stand up & perform like a concert!', color: '#10b981' },
            { label: 'Dedicate Song', text: '🎭 Dare: Dedicate this song to someone here!', color: '#f97316' },
            { label: 'Eyes Closed', text: '🎭 Dare: Sing the chorus with your eyes closed!', color: '#e11d48' },
            { label: 'Free Pass!', text: '🎭 Dare: Free Pass — Singer\'s Choice! 👑', color: '#6366f1' },
        ];

        let mode = 'vibe';
        let angle = 0;
        let spinning = false;
        let lastWinner = null;

        function getItems() {
            return mode === 'dare' ? DARES : VIBES;
        }

        function playTick(pitch = 680) {
            try {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (!AudioCtx) return;
                const ctx = new AudioCtx();
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'triangle';
                osc.frequency.value = pitch;
                gain.gain.setValueAtTime(0.08, ctx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.045);
                osc.connect(gain).connect(ctx.destination);
                osc.start();
                osc.stop(ctx.currentTime + 0.05);
                setTimeout(() => ctx.close().catch(() => {}), 120);
            } catch {
                // ignore
            }
        }

        function draw() {
            const canvas = document.getElementById('wheelCanvas');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');
            if (!ctx) return;

            const items = getItems();
            const n = items.length;
            const cx = canvas.width / 2;
            const cy = canvas.height / 2;
            const r = cx - 8;
            const slice = (Math.PI * 2) / n;

            ctx.clearRect(0, 0, canvas.width, canvas.height);

            items.forEach((item, i) => {
                const start = angle + i * slice;
                const end = start + slice;

                ctx.beginPath();
                ctx.moveTo(cx, cy);
                ctx.arc(cx, cy, r, start, end);
                ctx.closePath();
                ctx.fillStyle = item.color;
                ctx.fill();
                ctx.lineWidth = 2;
                ctx.strokeStyle = 'rgba(9, 8, 20, 0.7)';
                ctx.stroke();

                ctx.save();
                ctx.translate(cx, cy);
                ctx.rotate(start + slice / 2);
                ctx.textAlign = 'right';
                ctx.fillStyle = '#ffffff';
                ctx.font = 'bold 13px "Segoe UI", system-ui, sans-serif';
                ctx.shadowColor = 'rgba(0,0,0,0.6)';
                ctx.shadowBlur = 4;
                ctx.fillText(item.label, r - 14, 5);
                ctx.restore();
            });

            // Center cap
            ctx.beginPath();
            ctx.arc(cx, cy, 24, 0, Math.PI * 2);
            ctx.fillStyle = '#120e29';
            ctx.fill();
            ctx.lineWidth = 3;
            ctx.strokeStyle = '#fde047';
            ctx.stroke();

            ctx.fillStyle = '#ffffff';
            ctx.font = '18px sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText('🎤', cx, cy + 1);
        }

        function spin() {
            if (spinning) return;
            spinning = true;
            lastWinner = null;

            const spinBtn = document.getElementById('spinWheelBtn');
            const resBox = document.getElementById('wheelResultBox');
            if (spinBtn) { spinBtn.disabled = true; spinBtn.textContent = 'Spinning...'; }
            if (resBox) resBox.classList.add('hidden');

            const items = getItems();
            const slice = (Math.PI * 2) / items.length;
            const startAngle = angle;
            const extraSpins = (5 + Math.random() * 2.5) * Math.PI * 2;
            const duration = 3600;
            const startTime = performance.now();
            let lastSliceIndex = -1;

            const animate = (now) => {
                const t = Math.min(1, (now - startTime) / duration);
                const eased = 1 - Math.pow(1 - t, 3);
                angle = startAngle + extraSpins * eased;
                draw();

                // Pointer sits at top (-PI/2)
                const norm = (((-Math.PI / 2 - angle) % (Math.PI * 2)) + Math.PI * 2) % (Math.PI * 2);
                const curSlice = Math.floor(norm / slice) % items.length;
                if (curSlice !== lastSliceIndex) {
                    lastSliceIndex = curSlice;
                    if (t < 0.96) playTick(520 + (1 - t) * 260);
                }

                if (t < 1) {
                    requestAnimationFrame(animate);
                } else {
                    spinning = false;
                    lastWinner = items[curSlice];
                    playTick(980);
                    if (spinBtn) { spinBtn.disabled = false; spinBtn.textContent = '🎰 Spin Again!'; }
                    const labelEl = document.getElementById('wheelResultLabel');
                    const actBtn = document.getElementById('wheelActionBtn');
                    if (labelEl) {
                        labelEl.textContent = mode === 'vibe'
                            ? `🎶 Vibe: ${lastWinner.label}`
                            : lastWinner.text;
                    }
                    if (actBtn) {
                        actBtn.textContent = mode === 'vibe'
                            ? '🔎 Search This Vibe on YouTube'
                            : '📣 Post Dare to TV Screen';
                    }
                    if (resBox) resBox.classList.remove('hidden');
                }
            };
            requestAnimationFrame(animate);
        }

        function setMode(nextMode) {
            if (spinning) return;
            mode = nextMode === 'dare' ? 'dare' : 'vibe';
            lastWinner = null;
            document.querySelectorAll('[data-wheel-mode]').forEach((b) => {
                b.classList.toggle('active', b.dataset.wheelMode === mode);
            });
            const resBox = document.getElementById('wheelResultBox');
            if (resBox) resBox.classList.add('hidden');
            draw();
        }

        async function runWinnerAction() {
            if (!lastWinner) return;
            if (mode === 'vibe') {
                closeAllModals();
                setRequestMode('youtube');
                const input = document.getElementById('ytQueryInput');
                if (input) {
                    input.value = lastWinner.query;
                    input.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                runYouTubeSearch(lastWinner.query);
            } else {
                try {
                    await LiveReactions.send('star', lastWinner.text.slice(0, 60));
                    closeAllModals();
                    showToast('📣 Dare posted to the TV screen!');
                } catch (err) {
                    showToast(err.message, true);
                }
            }
        }

        function bind() {
            const openBtn = document.getElementById('openWheelBtn');
            const modal = document.getElementById('wheelModal');
            if (openBtn && modal) {
                openBtn.addEventListener('click', () => {
                    modal.classList.remove('hidden');
                    draw();
                });
            }
            document.querySelectorAll('[data-wheel-mode]').forEach((btn) => {
                btn.addEventListener('click', () => setMode(btn.dataset.wheelMode));
            });
            const spinBtn = document.getElementById('spinWheelBtn');
            if (spinBtn) spinBtn.addEventListener('click', spin);
            const actBtn = document.getElementById('wheelActionBtn');
            if (actBtn) actBtn.addEventListener('click', runWinnerAction);
        }

        return { bind, draw };
    })();

    // ==================== GUEST PAGE RENDER ====================
    function renderGuestPage() {
        if (!appState) return;
        const { settings, now_singing, upcoming, history, stats } = appState;

        const titleEl = document.getElementById('partyTitle');
        const annEl = document.getElementById('partyAnnouncement');
        if (titleEl) titleEl.textContent = settings.party_title || 'Karaoke Queue';
        if (annEl) annEl.textContent = settings.announcement || '';
        document.title = `${settings.party_title || 'Karaoke Queue'} — Karaoke Queue`;

        const pill = document.getElementById('queueStatusPill');
        if (pill) {
            pill.textContent = settings.is_paused ? 'Queue Paused' : 'Queue Open';
            pill.className = 'status-pill ' + (settings.is_paused ? 'status-paused' : 'status-open');
        }

        const pausedBanner = document.getElementById('pausedBanner');
        const submitBtn = document.getElementById('submitSongBtn');
        if (pausedBanner) pausedBanner.classList.toggle('hidden', !settings.is_paused || isHost);
        if (submitBtn) submitBtn.disabled = Boolean(settings.is_paused && !isHost);

        const limitHint = document.getElementById('limitHint');
        if (limitHint) {
            limitHint.textContent = settings.max_per_singer > 0
                ? `Max ${settings.max_per_singer} / singer`
                : 'Unlimited requests';
        }

        const statQueued = document.getElementById('statQueued');
        const statWait = document.getElementById('statWait');
        const statCompleted = document.getElementById('statCompleted');
        if (statQueued) statQueued.textContent = String(stats.queued_count);
        if (statWait) statWait.textContent = stats.queued_count === 0 && !now_singing ? 'Up next!' : `~${stats.est_total_wait_min} min`;
        if (statCompleted) statCompleted.textContent = String(stats.completed_count);

        // Sync persistent YouTube player (never restarts current video when new songs are queued!)
        StagePlayer.sync(now_singing);

        // Update Stage Info column
        const canControlStage = appState.can_control_stage !== false;
        const metaEl = document.getElementById('stageMetaMount');
        if (metaEl) {
            const nextSong = upcoming[0] || null;
            if (now_singing) {
                const isStageFav = now_singing.youtube_id ? FavoritesStore.has(now_singing.youtube_id) : false;
                metaEl.innerHTML = `
                    <div class="stage-eyebrow">
                        <span class="eq-bars" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
                        Now Singing On Stage
                    </div>
                    <h1 class="stage-singer">${escapeHtml(now_singing.singer)}</h1>
                    <div class="stage-song">
                        <strong>${escapeHtml(now_singing.title)}</strong>
                        <span>— ${escapeHtml(now_singing.artist)}</span>
                    </div>
                    <div class="stage-meta" style="margin-bottom: 12px;">
                        <span class="badge badge-cyan">🎵 ${escapeHtml(now_singing.key_note)}</span>
                        <span class="badge badge-accent">🔥 ${Number(now_singing.cheers || 0)} reactions</span>
                        <span class="badge badge-subtle">Started ${escapeHtml(formatTimeAgo(now_singing.started_at))}</span>
                        <label class="auto-next-toggle" title="Automatically play the next queued song when this video finishes">
                            <input type="checkbox" data-toggle-autonext ${autoNextEnabled ? 'checked' : ''}>
                            Auto-play next
                        </label>
                    </div>
                    <div class="stage-actions">
                        ${canControlStage ? `<button type="button" class="btn btn-primary btn-sm" data-stage-next="${escapeHtml(now_singing.id)}">⏭ ${nextSong ? 'Next Song' : 'Finish Song'}</button>` : ''}
                        ${Number(settings.skip_vote_threshold || 0) > 0 ? `<button type="button" class="btn btn-outline btn-sm" data-vote-skip="${escapeHtml(now_singing.id)}" ${now_singing.has_voted_skip ? 'disabled' : ''} title="Crowd Vote to Skip this track">${now_singing.has_voted_skip ? '✓ Voted Skip' : '🗳️ Vote Skip'} (${Number(now_singing.skip_votes_count || 0)}/${Number(settings.skip_vote_threshold)})</button>` : ''}
                        ${now_singing.youtube_id ? `<button type="button" class="btn btn-outline btn-sm ${isStageFav ? 'is-fav' : ''}" data-song-fav="${escapeHtml(now_singing.youtube_id)}" data-fav-title="${escapeHtml(now_singing.title)}" data-fav-artist="${escapeHtml(now_singing.artist)}" data-fav-duration="${escapeHtml(now_singing.duration || '')}">${isStageFav ? '⭐ Saved' : '☆ Favorite'}</button>` : ''}
                        ${!now_singing.youtube_id ? `<button type="button" class="btn btn-secondary btn-sm" data-find-yt="${escapeHtml(now_singing.title + ' ' + now_singing.artist)}">🔎 Search on YouTube</button>` : ''}
                    </div>
                    <div class="stage-next-preview">
                        ${nextSong
                            ? `<span><strong>Up Next (#1):</strong> ${escapeHtml(nextSong.singer)} — ${escapeHtml(nextSong.title)}</span><span class="badge badge-accent">Auto-queues next</span>`
                            : `<span class="muted">No song queued next yet — search YouTube below while singing!</span>`
                        }
                    </div>
                `;
            } else {
                metaEl.innerHTML = `
                    <div class="stage-eyebrow">🎤 Stage Ready</div>
                    <h1 class="stage-singer">The Mic Is Open!</h1>
                    <div class="stage-song"><span>Search YouTube below to start singing right away, then queue more songs while you sing.</span></div>
                `;
            }
        }

        // Update persistent reaction bar visibility, live counts & TV remote lock state
        const rxBox = document.getElementById('stageReactionBox');
        if (rxBox) {
            rxBox.classList.toggle('hidden', !now_singing);
            if (now_singing) {
                const counts = now_singing.reaction_counts || {};
                rxBox.querySelectorAll('[data-rx-count]').forEach((el) => {
                    const key = el.dataset.rxCount;
                    el.textContent = String(Number(counts[key] || 0));
                });
                const remoteBar = document.getElementById('tvRemoteBar');
                const lockedNote = document.getElementById('tvRemoteLockedNote');
                if (remoteBar) remoteBar.classList.toggle('hidden', !canControlStage);
                if (lockedNote) lockedNote.classList.toggle('hidden', canControlStage);
            }
        }

        // Refresh button labels on current YouTube search results & favorites
        if (ytSearchResults.length > 0) {
            renderYouTubeResults();
        }
        renderFavoritesList();

        // Tabs count
        const leaderboard = Array.isArray(appState.leaderboard) ? appState.leaderboard : [];
        const upCount = document.getElementById('upcomingTabCount');
        const histCount = document.getElementById('historyTabCount');
        const leaderCount = document.getElementById('leaderTabCount');
        if (upCount) upCount.textContent = String(upcoming.length);
        if (histCount) histCount.textContent = String(history.length);
        if (leaderCount) leaderCount.textContent = String(leaderboard.length);

        // Upcoming List
        const savedSinger = getSavedSinger().toLowerCase();
        const upcomingEl = document.getElementById('upcomingPanel');
        if (upcomingEl) {
            if (upcoming.length === 0) {
                upcomingEl.innerHTML = `
                    <div class="empty-state">
                        <div class="empty-icon">🎶</div>
                        <strong>No songs waiting yet!</strong>
                        <p class="small">Search YouTube on the left to queue the next song — it will start automatically after the current song ends.</p>
                    </div>
                `;
            } else {
                upcomingEl.innerHTML = upcoming.map((item) => {
                    const isMine = Boolean(item.can_cancel) || (savedSinger !== '' && item.singer.trim().toLowerCase() === savedSinger);
                    return `
                        <article class="queue-card ${isMine ? 'is-mine' : ''}">
                            <div class="pos-badge">#${item.position}</div>
                            <div class="queue-info">
                                <div class="queue-song-line">
                                    ${escapeHtml(item.title)} <span class="queue-artist">— ${escapeHtml(item.artist)}</span>
                                </div>
                                <div class="queue-meta">
                                    <span class="singer-name">🎤 ${escapeHtml(item.singer)}</span>
                                    ${isMine ? '<span class="badge badge-mine">Your Song</span>' : ''}
                                    ${item.youtube_id ? '<span class="badge badge-cyan">▶ Video Ready</span>' : ''}
                                    <span class="badge badge-subtle">${escapeHtml(item.key_note)}</span>
                                    <span>⏱ ~${item.est_wait_min} min</span>
                                </div>
                            </div>
                            <div class="queue-actions">
                                ${item.duet_open && !isMine ? `<button type="button" class="btn btn-outline btn-xs duet-btn" data-join-duet="${escapeHtml(item.id)}" title="Join as duet partner!">🤝 Join Duet</button>` : ''}
                                ${item.can_cancel ? `<button type="button" class="btn btn-danger btn-xs" data-cancel-mine="${escapeHtml(item.id)}" title="Cancel my queued song">✕ Cancel</button>` : ''}
                                <button type="button" class="cheer-btn" data-cheer="${escapeHtml(item.id)}" title="Hype this song!">
                                    👏 <span>${Number(item.cheers || 0)}</span>
                                </button>
                            </div>
                        </article>
                    `;
                }).join('');
            }
        }

        // History List
        const historyEl = document.getElementById('historyPanel');
        if (historyEl) {
            if (history.length === 0) {
                historyEl.innerHTML = `
                    <div class="empty-state">
                        <div class="empty-icon">✨</div>
                        <strong>No completed songs yet tonight.</strong>
                    </div>
                `;
            } else {
                historyEl.innerHTML = history.map((item) => `
                    <article class="queue-card">
                        <div class="pos-badge">${item.status === 'skipped' ? '⏭' : '✓'}</div>
                        <div class="queue-info">
                            <div class="queue-song-line">
                                ${escapeHtml(item.title)} <span class="queue-artist">— ${escapeHtml(item.artist)}</span>
                            </div>
                            <div class="queue-meta">
                                <span class="singer-name">🎤 ${escapeHtml(item.singer)}</span>
                                <span class="badge badge-subtle">${item.status === 'skipped' ? 'Skipped' : 'Completed'}</span>
                                <span>${escapeHtml(formatTimeAgo(item.finished_at))}</span>
                            </div>
                        </div>
                        <div class="queue-actions">
                            ${item.score ? `<span class="score-pill">🏆 ${Number(item.score)}</span>` : ''}
                            <span class="badge badge-accent">🔥 ${Number(item.cheers || 0)}</span>
                        </div>
                    </article>
                `).join('');
            }
        }

        // Top Singers Leaderboard
        const leaderEl = document.getElementById('leaderboardPanel');
        if (leaderEl) {
            if (leaderboard.length === 0) {
                leaderEl.innerHTML = `
                    <div class="empty-state">
                        <div class="empty-icon">👑</div>
                        <strong>No scores yet tonight!</strong>
                        <p class="small">Finish a song to earn a Videoke Score and claim the #1 crown.</p>
                    </div>
                `;
            } else {
                leaderEl.innerHTML = leaderboard.map((entry, idx) => {
                    const rank = idx + 1;
                    const medal = rank === 1 ? '🥇' : (rank === 2 ? '🥈' : (rank === 3 ? '🥉' : `#${rank}`));
                    return `
                        <article class="queue-card">
                            <div class="leader-medal ${rank <= 3 ? `rank-${rank}` : ''}">${medal}</div>
                            <div class="queue-info">
                                <div class="queue-song-line">${escapeHtml(entry.singer)}</div>
                                <div class="queue-meta">
                                    <span>🎤 ${entry.songs_sung} song${entry.songs_sung === 1 ? '' : 's'}</span>
                                    <span>🔥 ${entry.total_reactions} reactions</span>
                                    ${entry.avg_score ? `<span>Avg: ${entry.avg_score}</span>` : ''}
                                </div>
                            </div>
                            <div class="queue-actions">
                                ${entry.best_score ? `<span class="score-pill">🏆 ${entry.best_score}</span>` : `<span class="badge badge-accent">🔥 ${entry.total_reactions}</span>`}
                            </div>
                        </article>
                    `;
                }).join('');
            }
        }
    }

    // ==================== HOST PAGE RENDER ====================
    function renderHostPage() {
        const loginView = document.getElementById('hostLoginView');
        const dashboard = document.getElementById('hostDashboard');
        const logoutBtn = document.getElementById('hostLogoutBtn');
        if (loginView) loginView.classList.toggle('hidden', isHost);
        if (dashboard) dashboard.classList.toggle('hidden', !isHost);
        if (logoutBtn) logoutBtn.classList.toggle('hidden', !isHost);

        if (!isHost || !appState) return;
        const { settings, now_singing, upcoming, history } = appState;

        const titleEl = document.getElementById('partyTitle');
        if (titleEl) titleEl.textContent = settings.party_title || 'Karaoke Queue';

        const pauseBtn = document.getElementById('togglePauseBtn');
        if (pauseBtn) {
            pauseBtn.textContent = settings.is_paused ? '▶️ Resume Guest Queue' : '⏸️ Pause Guest Queue';
            pauseBtn.className = 'btn btn-sm ' + (settings.is_paused ? 'btn-primary' : 'btn-outline');
        }

        const lockBtn = document.getElementById('toggleLockBtn');
        if (lockBtn) {
            const locked = Boolean(settings.lock_guest_controls);
            lockBtn.textContent = locked ? '🔒 Guest Remote Locked' : '🔓 Guest Remote Open';
            lockBtn.className = 'btn btn-sm ' + (locked ? 'btn-secondary' : 'btn-outline');
        }

        const activeEl = document.activeElement;
        const sTitle = document.getElementById('settingTitle');
        const sAnn = document.getElementById('settingAnnouncement');
        const sMax = document.getElementById('settingMaxPerSinger');
        const sAvg = document.getElementById('settingAvgMin');
        const sSkip = document.getElementById('settingSkipThreshold');
        const sFair = document.getElementById('settingFairRotation');
        const sLock = document.getElementById('settingLockGuestControls');
        if (sTitle && activeEl !== sTitle) sTitle.value = settings.party_title || '';
        if (sAnn && activeEl !== sAnn) sAnn.value = settings.announcement || '';
        if (sMax && activeEl !== sMax) sMax.value = String(settings.max_per_singer ?? 5);
        if (sAvg && activeEl !== sAvg) sAvg.value = String(settings.avg_song_minutes ?? 4);
        if (sSkip && activeEl !== sSkip) sSkip.value = String(settings.skip_vote_threshold ?? 3);
        if (sFair && activeEl !== sFair) sFair.checked = settings.fair_rotation !== false;
        if (sLock && activeEl !== sLock) sLock.checked = Boolean(settings.lock_guest_controls);

        const stageEl = document.getElementById('hostStageSection');
        if (stageEl) {
            if (now_singing) {
                stageEl.innerHTML = `
                    <div class="stage-inner">
                        <div>
                            <div class="stage-eyebrow">
                                <span class="eq-bars" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
                                Currently On Stage
                            </div>
                            <h1 class="stage-singer">${escapeHtml(now_singing.singer)}</h1>
                            <div class="stage-song">
                                <strong>${escapeHtml(now_singing.title)}</strong>
                                <span>— ${escapeHtml(now_singing.artist)}</span>
                            </div>
                            <div class="stage-meta">
                                <span class="badge badge-cyan">🎵 ${escapeHtml(now_singing.key_note)}</span>
                                <span class="badge badge-accent">🔥 ${Number(now_singing.cheers || 0)} cheers</span>
                            </div>
                        </div>
                        <div class="stage-actions">
                            ${now_singing.youtube_id ? `<button type="button" class="btn btn-secondary btn-sm" data-play-video="${escapeHtml(now_singing.youtube_id)}" data-video-title="${escapeHtml(now_singing.title)}">▶ Preview</button>` : ''}
                            <button type="button" class="btn btn-outline btn-sm" data-tv-cmd="toggle_pause">⏯ TV Play/Pause</button>
                            <button type="button" class="btn btn-outline btn-sm" data-tv-cmd="restart">↺ Restart</button>
                            <button type="button" class="btn btn-outline btn-sm" data-tv-cmd="vol_down">🔉</button>
                            <button type="button" class="btn btn-outline btn-sm" data-tv-cmd="vol_up">🔊</button>
                            <button type="button" class="btn btn-primary btn-sm" data-host-action="next">⏭ Complete &amp; Next</button>
                            <button type="button" class="btn btn-outline btn-sm" data-host-action="skip_next">Skip → Next</button>
                            <button type="button" class="btn btn-ghost btn-sm" data-host-action="finish_current">Clear Stage</button>
                        </div>
                    </div>
                `;
            } else {
                stageEl.innerHTML = `
                    <div class="stage-inner">
                        <div>
                            <div class="stage-eyebrow">🎤 Stage Idle</div>
                            <h1 class="stage-singer">No Singer On Stage</h1>
                            <div class="stage-song"><span>${upcoming.length > 0 ? `Next up: ${escapeHtml(upcoming[0].singer)} — ${escapeHtml(upcoming[0].title)}` : 'Queue is currently empty.'}</span></div>
                        </div>
                        <div class="stage-actions">
                            <button type="button" class="btn btn-primary" data-host-action="next" ${upcoming.length === 0 ? 'disabled' : ''}>▶️ Start First Singer</button>
                        </div>
                    </div>
                `;
            }
        }

        const upCount = document.getElementById('upcomingTabCount');
        const histCount = document.getElementById('historyTabCount');
        if (upCount) upCount.textContent = String(upcoming.length);
        if (histCount) histCount.textContent = String(history.length);

        const upEl = document.getElementById('hostUpcomingList');
        if (upEl) {
            if (upcoming.length === 0) {
                upEl.innerHTML = `
                    <div class="empty-state">
                        <div class="empty-icon">📭</div>
                        <strong>Queue is empty</strong>
                        <p class="small">Waiting for guests to submit requests, or use Host Quick Add.</p>
                    </div>
                `;
            } else {
                upEl.innerHTML = upcoming.map((item, idx) => `
                    <article class="queue-card" draggable="true" data-drag-id="${escapeHtml(item.id)}">
                        <span class="drag-handle" title="Drag to reorder">⋮⋮</span>
                        <div class="pos-badge">#${item.position}</div>
                        <div class="queue-info">
                            <div class="queue-song-line">
                                ${escapeHtml(item.title)} <span class="queue-artist">— ${escapeHtml(item.artist)}</span>
                            </div>
                            <div class="queue-meta">
                                <span class="singer-name">🎤 ${escapeHtml(item.singer)}</span>
                                ${item.youtube_id ? '<span class="badge badge-cyan">▶ YT</span>' : ''}
                                <span class="badge badge-subtle">${escapeHtml(item.key_note)}</span>
                                ${item.singer_active_count > 1 ? `<span class="badge badge-warn">${item.singer_active_count} in queue</span>` : ''}
                                <span>🔥 ${Number(item.cheers || 0)}</span>
                            </div>
                        </div>
                        <div class="queue-actions">
                            <button type="button" class="btn btn-primary btn-xs" data-host-start="${escapeHtml(item.id)}" title="Put on stage now">🎤 Stage</button>
                            ${idx > 0 ? `<button type="button" class="btn btn-outline btn-xs" data-host-move="top" data-id="${escapeHtml(item.id)}" title="Move to #1">⤒</button>` : ''}
                            <button type="button" class="btn btn-outline btn-xs" data-host-move="up" data-id="${escapeHtml(item.id)}" ${idx === 0 ? 'disabled' : ''} title="Move Up">↑</button>
                            <button type="button" class="btn btn-outline btn-xs" data-host-move="down" data-id="${escapeHtml(item.id)}" ${idx === upcoming.length - 1 ? 'disabled' : ''} title="Move Down">↓</button>
                            <button type="button" class="btn btn-outline btn-xs" data-host-edit="${escapeHtml(item.id)}" title="Edit">✏️</button>
                            <button type="button" class="btn btn-danger btn-xs" data-host-delete="${escapeHtml(item.id)}" title="Remove">🗑</button>
                        </div>
                    </article>
                `).join('');
            }
        }

        const histEl = document.getElementById('hostHistoryList');
        if (histEl) {
            if (history.length === 0) {
                histEl.innerHTML = `<div class="empty-state"><div class="empty-icon">🕘</div><strong>No history yet</strong></div>`;
            } else {
                histEl.innerHTML = history.map((item) => `
                    <article class="queue-card">
                        <div class="pos-badge">${item.status === 'skipped' ? '⏭' : '✓'}</div>
                        <div class="queue-info">
                            <div class="queue-song-line">
                                ${escapeHtml(item.title)} <span class="queue-artist">— ${escapeHtml(item.artist)}</span>
                            </div>
                            <div class="queue-meta">
                                <span class="singer-name">🎤 ${escapeHtml(item.singer)}</span>
                                <span class="badge badge-subtle">${item.status === 'skipped' ? 'Skipped' : 'Completed'}</span>
                                <span>${escapeHtml(formatTimeAgo(item.finished_at))}</span>
                            </div>
                        </div>
                        <div class="queue-actions">
                            <button type="button" class="btn btn-outline btn-xs" data-host-requeue="${escapeHtml(item.id)}">↺ Re-queue</button>
                            <button type="button" class="btn btn-danger btn-xs" data-host-delete="${escapeHtml(item.id)}">🗑</button>
                        </div>
                    </article>
                `).join('');
            }
        }
    }

    // ==================== TV DISPLAY RENDER ====================
    function renderTvPage() {
        if (!appState) return;
        const { settings, now_singing, upcoming } = appState;

        const titleEl = document.getElementById('tvPartyTitle');
        const annEl = document.getElementById('tvAnnouncement');
        if (titleEl) titleEl.textContent = settings.party_title || 'Karaoke Night';
        if (annEl) annEl.textContent = settings.announcement || '';

        const countEl = document.getElementById('tvQueueCount');
        if (countEl) countEl.textContent = `${upcoming.length} waiting`;

        // Top Singer Crown Banner on TV Sidebar
        const topBanner = document.getElementById('tvTopSingerBanner');
        const leader = Array.isArray(appState.leaderboard) && appState.leaderboard.length > 0 ? appState.leaderboard[0] : null;
        if (topBanner) {
            if (leader) {
                topBanner.classList.remove('hidden');
                topBanner.innerHTML = `
                    <div>
                        <div class="small muted" style="font-weight:700;">👑 TOP SINGER TONIGHT</div>
                        <strong style="font-size:1.08rem;">${escapeHtml(leader.singer)}</strong>
                    </div>
                    <span class="score-pill">${leader.best_score ? `🏆 ${leader.best_score}` : `🔥 ${leader.total_reactions}`}</span>
                `;
            } else {
                topBanner.classList.add('hidden');
            }
        }

        // Sync persistent YouTube player on TV display (auto-advances when finished!)
        StagePlayer.sync(now_singing);

        const metaEl = document.getElementById('tvStageMeta');
        if (metaEl) {
            if (now_singing) {
                const cheers = Number(now_singing.cheers || 0);
                const hypePct = Math.min(100, Math.round((cheers / HypeTracker.HYPE_GOAL) * 100));
                const isOnFire = hypePct >= 100;
                const hypeText = isOnFire
                    ? '🔥🔥🔥 ON FIRE!! 100%'
                    : (hypePct >= 66 ? `🔥 GOING WILD! ${hypePct}%` : (hypePct >= 30 ? `✨ CROWD LOVING IT! ${hypePct}%` : `🎤 CROWD HYPE ${hypePct}%`));
                const skipThresh = Number(settings.skip_vote_threshold || 0);
                const skipVotes = Number(now_singing.skip_votes_count || 0);
                const skipBadgeHtml = (skipThresh > 0 && skipVotes > 0)
                    ? `<span class="badge badge-warn">🗳️ Skip ${skipVotes}/${skipThresh}</span>`
                    : '';
                const hypeHtml = `
                    <div class="hype-meter-wrap ${isOnFire ? 'on-fire' : ''}">
                        <div class="hype-meter-header">
                            <span>${hypeText}</span>
                            <span>${cheers} / ${HypeTracker.HYPE_GOAL} to Confetti!</span>
                        </div>
                        <div class="hype-meter-track">
                            <div class="hype-meter-fill" style="width: ${hypePct}%"></div>
                        </div>
                    </div>
                `;

                if (now_singing.youtube_id) {
                    metaEl.innerHTML = `
                        <div class="tv-now-bar">
                            <div class="tv-now-left">
                                <div class="stage-eyebrow" style="margin-bottom: 3px;">
                                    <span class="eq-bars" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
                                    NOW SINGING
                                </div>
                                <div class="tv-now-headline">
                                    <h2 class="tv-now-singer">${escapeHtml(now_singing.singer)}</h2>
                                    <span class="tv-now-sep">•</span>
                                    <span class="tv-now-song">${escapeHtml(now_singing.title)} <span class="muted">— ${escapeHtml(now_singing.artist)}</span></span>
                                </div>
                            </div>
                            <div class="stage-meta tv-now-badges">
                                ${skipBadgeHtml}
                                <span class="badge badge-cyan">🎵 ${escapeHtml(now_singing.key_note)}</span>
                                <span class="badge badge-accent">🔥 ${cheers}</span>
                            </div>
                        </div>
                        ${hypeHtml}
                    `;
                } else {
                    metaEl.innerHTML = `
                        <div class="stage-eyebrow" style="font-size: 0.95rem;">
                            <span class="eq-bars" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
                            NOW SINGING
                        </div>
                        <h2 class="tv-singer-big">${escapeHtml(now_singing.singer)}</h2>
                        <p class="tv-song-big">${escapeHtml(now_singing.title)}</p>
                        <p class="tv-artist-big" style="margin:0 0 10px;">${escapeHtml(now_singing.artist)}</p>
                        <div class="stage-meta">
                            ${skipBadgeHtml}
                            <span class="badge badge-cyan">🎵 ${escapeHtml(now_singing.key_note)}</span>
                            <span class="badge badge-accent">🔥 ${cheers} Cheers</span>
                        </div>
                        ${hypeHtml}
                    `;
                }
            } else {
                const top3 = Array.isArray(appState.leaderboard) ? appState.leaderboard.slice(0, 3) : [];
                const qrUrl = initial.qr_url || '';
                const joinUrl = initial.join_url || window.location.origin;

                let podiumHtml = '';
                if (top3.length > 0) {
                    const podiumOrder = [top3[1] ? { ...top3[1], rank: 2 } : null, { ...top3[0], rank: 1 }, top3[2] ? { ...top3[2], rank: 3 } : null].filter(Boolean);
                    podiumHtml = `
                        <div class="tv-podium-wrap">
                            <div class="tv-podium-title">👑 TONIGHT'S TOP SINGERS</div>
                            <div class="tv-podium">
                                ${podiumOrder.map((p) => `
                                    <div class="podium-step podium-rank-${p.rank}">
                                        <div class="podium-medal">${p.rank === 1 ? '🥇' : (p.rank === 2 ? '🥈' : '🥉')}</div>
                                        <div class="podium-name">${escapeHtml(p.singer)}</div>
                                        <div class="podium-score">${p.best_score ? `🏆 ${p.best_score}` : `🔥 ${p.total_reactions}`}</div>
                                        <div class="podium-sub">${p.songs_sung} song${p.songs_sung === 1 ? '' : 's'}</div>
                                    </div>
                                `).join('')}
                            </div>
                        </div>
                    `;
                }

                metaEl.innerHTML = `
                    <div class="tv-idle-screen">
                        <div class="tv-idle-qr-block">
                            ${qrUrl ? `<img src="${escapeHtml(qrUrl)}" alt="Scan QR to sing" class="tv-idle-qr-img" width="200" height="200">` : ''}
                            <div>
                                <div class="stage-eyebrow" style="font-size: 1rem;">🎤 STAGE OPEN${roomCode !== 'MAIN' ? ` • ROOM ${escapeHtml(roomCode)}` : ''}</div>
                                <h2 class="tv-singer-big" style="font-size: clamp(2rem, 3.8vw, 3.2rem);">Scan to Sing!</h2>
                                <p class="tv-artist-big" style="font-size: 1.05rem;">Point your cellphone camera at the QR code to search YouTube, queue songs, and send live reactions.</p>
                                <div class="tv-idle-url">${escapeHtml(joinUrl)}</div>
                            </div>
                        </div>
                        ${podiumHtml}
                    </div>
                `;
            }
        }

        const listEl = document.getElementById('tvUpNextList');
        if (listEl) {
            if (upcoming.length === 0) {
                listEl.innerHTML = `
                    <div class="empty-state">
                        <div class="empty-icon">🎶</div>
                        <strong>Queue is wide open!</strong>
                        <p class="small">Add your song now — zero wait time.</p>
                    </div>
                `;
            } else {
                listEl.innerHTML = upcoming.slice(0, 7).map((item) => `
                    <div class="tv-queue-item">
                        <div class="tv-pos">#${item.position}</div>
                        <div style="flex:1; min-width:0;">
                            <div class="tv-item-singer">${escapeHtml(item.singer)}</div>
                            <div class="tv-item-song">${escapeHtml(item.title)} — ${escapeHtml(item.artist)}</div>
                        </div>
                        <span class="badge badge-subtle">~${item.est_wait_min}m</span>
                    </div>
                `).join('');
            }
        }
    }

    function renderAll() {
        if (appState) {
            applyTheme(appState.settings?.theme || 'neon');
            if (Array.isArray(appState.reactions)) {
                LiveReactions.sync(appState.reactions);
            }
            if (Array.isArray(appState.sfx)) {
                PartySoundboard.sync(appState.sfx);
            }
            if (appState.last_score) {
                ScoreCelebration.sync(appState.last_score);
            }
            if (appState.remote_cmd) {
                StagePlayer.handleRemoteCommand(appState.remote_cmd);
            }
            if (appState.broadcast) {
                FlashBroadcast.sync(appState.broadcast);
            }
            HypeTracker.check(appState.now_singing);
            TurnAlert.check(appState);
        }
        if (page === 'guest') renderGuestPage();
        else if (page === 'host') renderHostPage();
        else if (page === 'tv') renderTvPage();
    }

    // ==================== EVENT WIRING ====================
    function setupTabs() {
        document.querySelectorAll('.tab-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                activeTab = btn.dataset.tab || 'upcoming';
                document.querySelectorAll('.tab-btn').forEach((b) => {
                    const isActive = b.dataset.tab === activeTab;
                    b.classList.toggle('active', isActive);
                    b.setAttribute('aria-selected', String(isActive));
                });

                const upPanel = document.getElementById(page === 'host' ? 'hostUpcomingList' : 'upcomingPanel');
                const histPanel = document.getElementById(page === 'host' ? 'hostHistoryList' : 'historyPanel');
                const leaderPanel = document.getElementById('leaderboardPanel');
                if (upPanel) upPanel.classList.toggle('hidden', activeTab !== 'upcoming');
                if (histPanel) histPanel.classList.toggle('hidden', activeTab !== 'history');
                if (leaderPanel) leaderPanel.classList.toggle('hidden', activeTab !== 'leaderboard');
            });
        });
    }

    function setRequestMode(mode) {
        requestMode = mode;
        document.querySelectorAll('.mode-tab-btn').forEach((b) => {
            const isActive = b.dataset.requestMode === mode;
            b.classList.toggle('active', isActive);
            b.setAttribute('aria-selected', String(isActive));
        });
        const ytBox = document.getElementById('youtubeSearchMode');
        const favBox = document.getElementById('favoritesMode');
        const manualForm = document.getElementById('requestForm');
        if (ytBox) ytBox.classList.toggle('hidden', mode !== 'youtube');
        if (favBox) favBox.classList.toggle('hidden', mode !== 'favorites');
        if (manualForm) manualForm.classList.toggle('hidden', mode !== 'manual');
        if (mode === 'favorites') renderFavoritesList();
    }

    function setupGuestEvents() {
        StagePlayer.bindOverlayButtons();

        const singerInput = document.getElementById('singerInput');
        if (singerInput) {
            if (!singerInput.value) singerInput.value = getSavedSinger();
            singerInput.addEventListener('change', () => saveSinger(singerInput.value));
        }

        document.querySelectorAll('.mode-tab-btn').forEach((btn) => {
            btn.addEventListener('click', () => setRequestMode(btn.dataset.requestMode || 'youtube'));
        });

        const ytSearchForm = document.getElementById('ytSearchForm');
        if (ytSearchForm) {
            ytSearchForm.addEventListener('submit', (e) => {
                e.preventDefault();
                const q = document.getElementById('ytQueryInput')?.value || '';
                runYouTubeSearch(q);
            });
        }

        const requestForm = document.getElementById('requestForm');
        if (requestForm) {
            requestForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const btn = document.getElementById('submitSongBtn');
                const singer = (document.getElementById('singerInput')?.value || '').trim();
                if (!singer) {
                    showToast('Please enter your name first!', true);
                    document.getElementById('singerInput')?.focus();
                    return;
                }
                const formData = new FormData(requestForm);
                const payload = {
                    action: 'add',
                    singer,
                    title: String(formData.get('title') || '').trim(),
                    artist: String(formData.get('artist') || '').trim(),
                    key_note: String(formData.get('key_note') || 'Original Key').trim(),
                    youtube_url: String(formData.get('youtube_url') || '').trim(),
                };

                try {
                    if (btn) btn.disabled = true;
                    const res = await apiPost(payload);
                    saveSinger(singer);
                    document.getElementById('titleInput').value = '';
                    document.getElementById('artistInput').value = '';
                    document.getElementById('youtubeInput').value = '';
                    showToast(res.started_immediately
                        ? `🎤 Now playing "${payload.title}" for ${singer}!`
                        : `✅ "${payload.title}" added to the queue for ${singer}!`
                    );
                } catch (err) {
                    showToast(err.message, true);
                } finally {
                    if (btn) btn.disabled = Boolean(appState?.settings?.is_paused && !isHost);
                }
            });
        }

        const shoutoutForm = document.getElementById('shoutoutForm');
        if (shoutoutForm) {
            shoutoutForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const input = document.getElementById('shoutoutInput');
                const msg = (input?.value || '').trim();
                if (!msg) return;
                try {
                    input.value = '';
                    await LiveReactions.send('star', msg);
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        document.addEventListener('change', (e) => {
            const toggle = e.target.closest('[data-toggle-autonext]');
            if (toggle) {
                autoNextEnabled = Boolean(toggle.checked);
                if (!autoNextEnabled) StagePlayer.clearCountdown();
                showToast(autoNextEnabled ? 'Auto-play next song enabled.' : 'Auto-play next song paused.');
            }
        });

        // Room switcher modal events
        const openRoomBtn = document.getElementById('openRoomModalBtn');
        const roomModal = document.getElementById('roomModal');
        if (openRoomBtn && roomModal) {
            openRoomBtn.addEventListener('click', () => {
                roomModal.classList.remove('hidden');
                const inp = document.getElementById('roomCodeInput');
                if (inp) {
                    inp.value = roomCode === 'MAIN' ? '' : roomCode;
                    inp.focus();
                }
            });
        }

        const navigateToRoom = (code) => {
            const clean = String(code || '').toUpperCase().replace(/[^A-Z0-9-]/g, '').replace(/^-+|-+$/g, '').slice(0, 20);
            if (!clean || clean === 'MAIN' || clean.length < 2) {
                window.location.href = 'index.php';
            } else {
                window.location.href = `index.php?room=${encodeURIComponent(clean)}`;
            }
        };

        const joinRoomForm = document.getElementById('joinRoomForm');
        if (joinRoomForm) {
            joinRoomForm.addEventListener('submit', (e) => {
                e.preventDefault();
                const val = document.getElementById('roomCodeInput')?.value || '';
                if (val.trim().length < 2) {
                    showToast('Enter at least 2 letters or numbers for a room code.', true);
                    return;
                }
                navigateToRoom(val);
            });
        }

        const createRandBtn = document.getElementById('createRandomRoomBtn');
        if (createRandBtn) {
            createRandBtn.addEventListener('click', () => {
                const prefixes = ['MIC', 'SING', 'STAR', 'KTV', 'VIP'];
                const pre = prefixes[Math.floor(Math.random() * prefixes.length)];
                const num = Math.floor(100 + Math.random() * 900);
                navigateToRoom(`${pre}${num}`);
            });
        }

        const goMainBtn = document.getElementById('goMainRoomBtn');
        if (goMainBtn) {
            goMainBtn.addEventListener('click', () => navigateToRoom('MAIN'));
        }

        const copyRoomBtn = document.getElementById('copyRoomLinkBtn');
        if (copyRoomBtn) {
            copyRoomBtn.addEventListener('click', async () => {
                try {
                    await navigator.clipboard.writeText(window.location.href);
                    showToast('📋 Room invite link copied!');
                } catch {
                    showToast('Copy the URL from your browser address bar to invite friends.');
                }
            });
        }

        KaraokeWheel.bind();

        const dismissTurnBtn = document.getElementById('dismissTurnAlertBtn');
        if (dismissTurnBtn) {
            dismissTurnBtn.addEventListener('click', () => TurnAlert.dismiss());
        }

        document.addEventListener('click', async (e) => {
            const voteSkipBtn = e.target.closest('[data-vote-skip]');
            if (voteSkipBtn) {
                const songId = voteSkipBtn.dataset.voteSkip;
                voteSkipBtn.disabled = true;
                try {
                    const res = await apiPost({ action: 'vote_skip', song_id: songId });
                    showToast(res.message || 'Skip vote recorded.');
                } catch (err) {
                    showToast(err.message, true);
                    voteSkipBtn.disabled = false;
                }
                return;
            }

            const joinDuetBtn = e.target.closest('[data-join-duet]');
            if (joinDuetBtn) {
                const singerInput = document.getElementById('singerInput');
                let partner = (singerInput?.value || getSavedSinger() || '').trim();
                if (!partner) {
                    partner = (prompt('Enter your name to join this duet:') || '').trim();
                }
                if (!partner) return;
                saveSinger(partner);
                if (singerInput) singerInput.value = partner;
                try {
                    await apiPost({ action: 'join_duet', id: joinDuetBtn.dataset.joinDuet, partner });
                    showToast(`🤝 ${partner} joined the duet!`);
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const ytFavBtn = e.target.closest('[data-yt-fav-idx]');
            if (ytFavBtn) {
                const idx = Number(ytFavBtn.dataset.ytFavIdx);
                const vid = ytSearchResults[idx];
                if (vid) {
                    const added = FavoritesStore.toggle(vid);
                    renderYouTubeResults();
                    renderFavoritesList();
                    showToast(added ? '⭐ Saved to My Favorites!' : 'Removed from Favorites.');
                }
                return;
            }

            const songFavBtn = e.target.closest('[data-song-fav]');
            if (songFavBtn) {
                const videoId = songFavBtn.dataset.songFav;
                const added = FavoritesStore.toggle({
                    video_id: videoId,
                    title: songFavBtn.dataset.favTitle || 'Karaoke Track',
                    channel: songFavBtn.dataset.favArtist || 'YouTube Karaoke',
                    duration: songFavBtn.dataset.favDuration || '',
                });
                renderGuestPage();
                showToast(added ? '⭐ Saved to My Favorites!' : 'Removed from Favorites.');
                return;
            }

            const favQueueEl = e.target.closest('[data-fav-queue-idx]');
            if (favQueueEl) {
                const idx = Number(favQueueEl.dataset.favQueueIdx);
                const favs = FavoritesStore.load();
                const btn = favQueueEl.tagName === 'BUTTON'
                    ? favQueueEl
                    : favQueueEl.closest('.yt-result-card')?.querySelector('button[data-fav-queue-idx]');
                await queueVideoObject(favs[idx], btn);
                return;
            }

            const favRemBtn = e.target.closest('[data-fav-remove]');
            if (favRemBtn) {
                FavoritesStore.toggle({ video_id: favRemBtn.dataset.favRemove });
                renderFavoritesList();
                if (ytSearchResults.length > 0) renderYouTubeResults();
                showToast('Removed from Favorites.');
                return;
            }

            const sfxBtn = e.target.closest('[data-sfx]');
            if (sfxBtn) {
                const sfx = sfxBtn.dataset.sfx;
                sfxBtn.classList.add('pop');
                setTimeout(() => sfxBtn.classList.remove('pop'), 180);
                const sender = (document.getElementById('singerInput')?.value || getSavedSinger() || '').trim();
                try {
                    await apiPost({ action: 'play_sfx', sfx, sender });
                    showToast('🔊 Sound effect played on TV!');
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const ytQueueEl = e.target.closest('[data-yt-queue-idx]');
            if (ytQueueEl) {
                const idx = Number(ytQueueEl.dataset.ytQueueIdx);
                const btn = ytQueueEl.tagName === 'BUTTON'
                    ? ytQueueEl
                    : ytQueueEl.closest('.yt-result-card')?.querySelector('button[data-yt-queue-idx]');
                await queueYouTubeResult(idx, btn);
                return;
            }

            const stageNextBtn = e.target.closest('[data-stage-next]');
            if (stageNextBtn) {
                const songId = stageNextBtn.dataset.stageNext;
                stageNextBtn.disabled = true;
                await StagePlayer.triggerAdvance(songId, false, true);
                stageNextBtn.disabled = false;
                return;
            }

            const findYtBtn = e.target.closest('[data-find-yt]');
            if (findYtBtn) {
                const q = findYtBtn.dataset.findYt || '';
                setRequestMode('youtube');
                const input = document.getElementById('ytQueryInput');
                if (input) {
                    input.value = q;
                    input.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                runYouTubeSearch(q);
                return;
            }

            const cancelMineBtn = e.target.closest('[data-cancel-mine]');
            if (cancelMineBtn) {
                if (!confirm('Remove your song from the queue?')) return;
                try {
                    await apiPost({ action: 'cancel_mine', id: cancelMineBtn.dataset.cancelMine });
                    showToast('Your song was removed from the queue.');
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const reactBtn = e.target.closest('[data-react]');
            if (reactBtn) {
                const type = reactBtn.dataset.react || 'fire';
                reactBtn.classList.add('pop');
                setTimeout(() => reactBtn.classList.remove('pop'), 180);
                try {
                    await LiveReactions.send(type);
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const cheerBtn = e.target.closest('[data-cheer]');
            if (cheerBtn) {
                const id = cheerBtn.dataset.cheer;
                cheerBtn.classList.add('pop');
                setTimeout(() => cheerBtn.classList.remove('pop'), 180);
                try {
                    await apiPost({ action: 'cheer', id });
                } catch (err) {
                    showToast(err.message, true);
                }
            }
        });
    }

    function setupHostEvents() {
        const loginForm = document.getElementById('hostLoginForm');
        if (loginForm) {
            loginForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const pin = document.getElementById('hostPinInput').value.trim();
                try {
                    const data = await apiPost({ action: 'host_login', pin });
                    document.getElementById('hostPinInput').value = '';
                    showToast(data.message || 'Host unlocked!');
                    renderAll();
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        const logoutBtn = document.getElementById('hostLogoutBtn');
        if (logoutBtn) {
            logoutBtn.addEventListener('click', async () => {
                try {
                    await apiPost({ action: 'host_logout' });
                    showToast('Signed out of Host mode.');
                    renderAll();
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        const hostAddForm = document.getElementById('hostAddForm');
        if (hostAddForm) {
            hostAddForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const fd = new FormData(hostAddForm);
                try {
                    await apiPost({
                        action: 'add',
                        singer: fd.get('singer'),
                        title: fd.get('title'),
                        artist: fd.get('artist'),
                        key_note: fd.get('key_note'),
                        youtube_url: fd.get('youtube_url'),
                    });
                    hostAddForm.reset();
                    document.getElementById('hostKeyInput').value = 'Original Key';
                    showToast('Added song to queue.');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        const broadcastForm = document.getElementById('broadcastForm');
        if (broadcastForm) {
            broadcastForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const input = document.getElementById('broadcastInput');
                const message = (input?.value || '').trim();
                if (!message) return;
                try {
                    await apiPost({ action: 'broadcast', message, emoji: '📣' });
                    if (input) input.value = '';
                    showToast('📣 Flash announcement sent to TV!');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        document.querySelectorAll('[data-bc-preset]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const message = btn.dataset.bcPreset || '';
                if (!message) return;
                try {
                    await apiPost({ action: 'broadcast', message, emoji: '📣' });
                    showToast('📣 Flash announcement sent to TV!');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        });

        const settingsForm = document.getElementById('settingsForm');
        if (settingsForm) {
            settingsForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const fd = new FormData(settingsForm);
                try {
                    await apiPost({
                        action: 'update_settings',
                        party_title: fd.get('party_title'),
                        announcement: fd.get('announcement'),
                        max_per_singer: Number(fd.get('max_per_singer')),
                        avg_song_minutes: Number(fd.get('avg_song_minutes')),
                        skip_vote_threshold: Number(fd.get('skip_vote_threshold')),
                        fair_rotation: Boolean(document.getElementById('settingFairRotation')?.checked),
                        lock_guest_controls: Boolean(document.getElementById('settingLockGuestControls')?.checked),
                    });
                    showToast('Room settings saved!');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        const toggleLockBtn = document.getElementById('toggleLockBtn');
        if (toggleLockBtn) {
            toggleLockBtn.addEventListener('click', async () => {
                const locked = !appState?.settings?.lock_guest_controls;
                try {
                    await apiPost({ action: 'update_settings', lock_guest_controls: locked });
                    showToast(locked ? '🔒 Guest TV remote & skip locked!' : '🔓 Guest TV remote unlocked.');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        const togglePauseBtn = document.getElementById('togglePauseBtn');
        if (togglePauseBtn) {
            togglePauseBtn.addEventListener('click', async () => {
                const paused = !appState?.settings?.is_paused;
                try {
                    await apiPost({ action: 'update_settings', is_paused: paused });
                    showToast(paused ? 'Guest queue paused.' : 'Guest queue reopened!');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        const clearHistoryBtn = document.getElementById('clearHistoryBtn');
        if (clearHistoryBtn) {
            clearHistoryBtn.addEventListener('click', async () => {
                if (!confirm('Clear all completed/skipped history?')) return;
                try {
                    await apiPost({ action: 'clear_history' });
                    showToast('History cleared.');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        const resetQueueBtn = document.getElementById('resetQueueBtn');
        if (resetQueueBtn) {
            resetQueueBtn.addEventListener('click', async () => {
                if (!confirm('Reset the ENTIRE queue and clear stage + history?')) return;
                try {
                    await apiPost({ action: 'reset_queue' });
                    showToast('Queue completely reset.');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        const editForm = document.getElementById('editSongForm');
        if (editForm) {
            editForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const fd = new FormData(editForm);
                try {
                    await apiPost({
                        action: 'edit',
                        id: fd.get('id'),
                        singer: fd.get('singer'),
                        title: fd.get('title'),
                        artist: fd.get('artist'),
                        key_note: fd.get('key_note'),
                        youtube_url: fd.get('youtube_url'),
                    });
                    closeAllModals();
                    showToast('Entry updated.');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        }

        // Drag-and-Drop Queue Reordering in Host Panel
        const hostUpList = document.getElementById('hostUpcomingList');
        if (hostUpList) {
            let draggedId = null;

            hostUpList.addEventListener('dragstart', (e) => {
                const card = e.target.closest('[data-drag-id]');
                if (!card) return;
                draggedId = card.dataset.dragId;
                card.classList.add('dragging');
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', draggedId);
            });

            hostUpList.addEventListener('dragover', (e) => {
                e.preventDefault();
                const card = e.target.closest('[data-drag-id]');
                hostUpList.querySelectorAll('.drag-over').forEach((c) => c.classList.remove('drag-over'));
                if (card && card.dataset.dragId !== draggedId) {
                    card.classList.add('drag-over');
                }
            });

            hostUpList.addEventListener('dragleave', (e) => {
                const card = e.target.closest('[data-drag-id]');
                if (card) card.classList.remove('drag-over');
            });

            hostUpList.addEventListener('drop', async (e) => {
                e.preventDefault();
                const targetCard = e.target.closest('[data-drag-id]');
                hostUpList.querySelectorAll('.drag-over, .dragging').forEach((c) => c.classList.remove('drag-over', 'dragging'));
                if (!draggedId || !targetCard || targetCard.dataset.dragId === draggedId) return;

                const ids = Array.from(hostUpList.querySelectorAll('[data-drag-id]')).map((el) => el.dataset.dragId);
                const fromIdx = ids.indexOf(draggedId);
                const toIdx = ids.indexOf(targetCard.dataset.dragId);
                if (fromIdx < 0 || toIdx < 0) return;

                ids.splice(fromIdx, 1);
                ids.splice(toIdx, 0, draggedId);
                draggedId = null;

                try {
                    await apiPost({ action: 'reorder', ids });
                    showToast('↕️ Queue order updated!');
                } catch (err) {
                    showToast(err.message, true);
                }
            });

            hostUpList.addEventListener('dragend', () => {
                draggedId = null;
                hostUpList.querySelectorAll('.drag-over, .dragging').forEach((c) => c.classList.remove('drag-over', 'dragging'));
            });
        }

        document.addEventListener('click', async (e) => {
            const themeBtn = e.target.closest('[data-set-theme]');
            if (themeBtn) {
                const theme = themeBtn.dataset.setTheme;
                applyTheme(theme);
                try {
                    await apiPost({ action: 'update_settings', theme });
                    showToast(`🎨 Party theme switched to ${themeBtn.textContent.trim()}!`);
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const hostAction = e.target.closest('[data-host-action]');
            if (hostAction) {
                const act = hostAction.dataset.hostAction;
                try {
                    if (act === 'next') await apiPost({ action: 'next', skip: false });
                    else if (act === 'skip_next') await apiPost({ action: 'next', skip: true });
                    else if (act === 'finish_current') await apiPost({ action: 'finish_current', skip: false });
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const startBtn = e.target.closest('[data-host-start]');
            if (startBtn) {
                try {
                    await apiPost({ action: 'start', id: startBtn.dataset.hostStart });
                    showToast('Singer is now on stage!');
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const moveBtn = e.target.closest('[data-host-move]');
            if (moveBtn) {
                try {
                    await apiPost({ action: 'move', id: moveBtn.dataset.id, direction: moveBtn.dataset.hostMove });
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const editBtn = e.target.closest('[data-host-edit]');
            if (editBtn) {
                const id = editBtn.dataset.hostEdit;
                const item = (appState?.upcoming || []).find((x) => x.id === id);
                if (!item) return;
                document.getElementById('editId').value = item.id;
                document.getElementById('editSinger').value = item.singer;
                document.getElementById('editTitle').value = item.title;
                document.getElementById('editArtist').value = item.artist;
                document.getElementById('editKey').value = item.key_note;
                document.getElementById('editYoutube').value = item.youtube_url || '';
                document.getElementById('editModal').classList.remove('hidden');
                return;
            }

            const requeueBtn = e.target.closest('[data-host-requeue]');
            if (requeueBtn) {
                try {
                    await apiPost({ action: 'requeue', id: requeueBtn.dataset.hostRequeue });
                    showToast('Added back to queue.');
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const delBtn = e.target.closest('[data-host-delete]');
            if (delBtn) {
                if (!confirm('Remove this song from the list?')) return;
                try {
                    await apiPost({ action: 'delete', id: delBtn.dataset.hostDelete });
                    showToast('Removed.');
                } catch (err) {
                    showToast(err.message, true);
                }
            }
        });
    }

    function setupTvEvents() {
        StagePlayer.bindOverlayButtons();
        ScoreCelebration.bindDismiss();

        const fsBtn = document.getElementById('tvFullscreenBtn');
        if (fsBtn) {
            fsBtn.addEventListener('click', () => {
                if (!document.fullscreenElement) {
                    document.documentElement.requestFullscreen?.().catch(() => {});
                } else {
                    document.exitFullscreen?.().catch(() => {});
                }
            });
        }
    }

    function setupPwa() {
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('sw.js').catch(() => {});
        }
        let deferredPrompt = null;
        const installBtn = document.getElementById('installAppBtn');
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredPrompt = e;
            if (installBtn) installBtn.classList.remove('hidden');
        });
        if (installBtn) {
            installBtn.addEventListener('click', async () => {
                if (!deferredPrompt) return;
                deferredPrompt.prompt();
                try {
                    await deferredPrompt.userChoice;
                } finally {
                    deferredPrompt = null;
                    installBtn.classList.add('hidden');
                }
            });
        }
    }

    function setupSharedEvents() {
        const openRecapBtn = document.getElementById('openRecapBtn');
        const recapModal = document.getElementById('recapModal');
        if (openRecapBtn && recapModal) {
            openRecapBtn.addEventListener('click', () => {
                renderRecapModal();
                recapModal.classList.remove('hidden');
            });
        }

        const copyRecapBtn = document.getElementById('copyRecapBtn');
        if (copyRecapBtn) {
            copyRecapBtn.addEventListener('click', async () => {
                const text = buildRecapText(appState);
                try {
                    await navigator.clipboard.writeText(text);
                    showToast('📋 Party recap copied! Paste it into your group chat.');
                } catch {
                    prompt('Copy your party recap below:', text);
                }
            });
        }

        document.addEventListener('click', async (e) => {
            const tvCmdBtn = e.target.closest('[data-tv-cmd]');
            if (tvCmdBtn) {
                const cmd = tvCmdBtn.dataset.tvCmd;
                const sender = (document.getElementById('singerInput')?.value || getSavedSinger() || (isHost ? 'Host' : '')).trim();
                try {
                    await apiPost({ action: 'tv_control', cmd, sender });
                    showToast('📺 Sent command to TV!');
                } catch (err) {
                    showToast(err.message, true);
                }
                return;
            }

            const videoBtn = e.target.closest('[data-play-video]');
            if (videoBtn) {
                openVideoModal(videoBtn.dataset.playVideo, videoBtn.dataset.videoTitle);
                return;
            }
            if (e.target.closest('[data-close-modal]')) {
                closeAllModals();
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') closeAllModals();
        });
    }

    // Boot
    LiveReactions.seedInitial(appState?.reactions || []);
    PartySoundboard.seed(appState?.sfx || []);
    ScoreCelebration.seed(appState?.last_score || null);
    StagePlayer.seedRemoteCmd(appState?.remote_cmd || null);
    FlashBroadcast.seed(appState?.broadcast || null);
    HypeTracker.seed(appState?.now_singing || null);
    setupTabs();
    setupSharedEvents();
    setupPwa();
    if (page === 'guest') setupGuestEvents();
    else if (page === 'host') setupHostEvents();
    else if (page === 'tv') setupTvEvents();

    renderAll();
    if (page === 'guest') {
        // Hydrate per-device cancel permissions immediately on first load
        pollState(true);
    }
    setInterval(pollState, 1500);
})();
