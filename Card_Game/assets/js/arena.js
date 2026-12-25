let latestGameState = null;
let selectedHandIndex = null;
let mulliganSwapSet = new Set();
let mulliganSubmitted = false;
let mulliganSecondsLeft = 20;
let mulliganCountdownInterval = null;
let lastAnimatedTurn = 0;
let isAnimatingTurn = false;
let lastBoardSignature = '';
let lastHandSignature = '';
let lastLogSignature = '';
let lastSeenTerrain = null;
let stagedSlotHistory = [];
let displayedTimeLeft = 60;
let lastServerTurn = 0;

const TYPE_ICONS = {
    water:    { icon: 'fa-solid fa-droplet', label: 'Water' },
    fire:     { icon: 'fa-solid fa-fire', label: 'Fire' },
    nature:   { icon: 'fa-solid fa-leaf', label: 'Nature' },
    space:    { icon: 'fa-solid fa-meteor', label: 'Space' },
    mech:     { icon: 'fa-solid fa-gear', label: 'Mech' },
    medieval: { icon: 'fa-solid fa-shield-halved', label: 'Medieval' },
    neutral:  { icon: 'fa-solid fa-circle-dot', label: 'Neutral' }
};

const FIELD_DESCRIPTIONS = {
    neutral: {
        title: 'AETHER SANCTUM (Privzeto polje)',
        desc: 'Nevtralno antično svetišče brez aktivnega učinka terena. Ob igri karte z Terrain Shift sposobnostjo se pokrajina in učinek na polju posodobita.'
    },
    water: {
        title: 'ABYSSAL REEF — WATER (Vodno polje)',
        desc: 'Globokomorski greben s svetlobnimi žarki in mehurčki.'
    },
    fire: {
        title: 'INFERNO CALDERA — FIRE (Ognjeno polje)',
        desc: 'Vulkansko žrelo z žarečo magmo in iskrami.'
    },
    space: {
        title: 'NEBULA EXPANSE — SPACE (Vesoljsko polje)',
        desc: 'Kozmična meglica z planetarnimi obroči in zvezdami.'
    },
    nature: {
        title: 'EMERALD GROVE — NATURE (Naravno polje)',
        desc: 'Smaragdni gozd z žarki sonca in svetlobnimi sporami.'
    },
    mech: {
        title: 'CYBER FOUNDRY — MECH (Mehansko polje)',
        desc: 'Visokotehnološki reaktor z laserskim skenerjem.'
    },
    medieval: {
        title: 'ROYAL CITADEL — MEDIEVAL (Srednjeveško polje)',
        desc: 'Kraljeva citadela s plapolajočimi baklami.'
    }
};

const PARTICLE_THEMES = {
    neutral: { colors: ['#93c5fd', '#c4b5fd', '#fde68a'], count: 22 },
    water:   { colors: ['rgba(186,230,253,0.75)', 'rgba(56,189,248,0.65)', 'rgba(255,255,255,0.6)'], count: 28 },
    fire:    { colors: ['#fb923c', '#facc15', '#ef4444'], count: 28 },
    space:   { colors: ['#e9d5ff', '#93c5fd', '#ffffff'], count: 24 },
    nature:  { colors: ['#6ee7b7', '#fde047', '#a7f3d0'], count: 24 },
    mech:    { colors: ['#38bdf8', '#94a3b8', '#7dd3fc'], count: 18 },
    medieval:{ colors: ['#fbbf24', '#f97316', '#fde68a'], count: 22 }
};

function normalizeKey(val, fallback = 'neutral') {
    const clean = String(val || '').trim().toLowerCase();
    return clean !== '' ? clean : fallback;
}

function getTypeIconHtml(typeKey) {
    const key = normalizeKey(typeKey, 'neutral');
    const info = TYPE_ICONS[key] || TYPE_ICONS.neutral;
    return `<span class="fc-type-icon" title="${escapeHtml(info.label)}"><i class="${info.icon}"></i></span>`;
}

function formatSignedDelta(val, statLabel) {
    const n = Number(val) || 0;
    if (n === 0) return '';
    return `${n > 0 ? `+${n}` : `${n}`} ${statLabel}`;
}

/* Enotno zaporedje: HP, ATK, DEF */
function summarizeDeltas(dAtk, dDef, dHp) {
    return [
        formatSignedDelta(dHp, 'HP'),
        formatSignedDelta(dAtk, 'ATK'),
        formatSignedDelta(dDef, 'DEF')
    ].filter(Boolean).join(', ');
}

function buildLiveTerrainDescription(terrainKey, cfg) {
    const base = FIELD_DESCRIPTIONS[terrainKey] || FIELD_DESCRIPTIONS.neutral;
    if (!cfg || typeof cfg !== 'object') {
        return `${base.title}\n\n${base.desc}`;
    }

    const tName = cfg.name || 'Terrain Shift';
    const cardName = cfg.card_name || '';
    const elem = normalizeKey(cfg.type || terrainKey, 'neutral').toUpperCase();
    const target = normalizeKey(cfg.terrain_target || 'all', 'all');
    const targetLabel =
        target === 'same_type'  ? `samo karte istega tipa (${elem})` :
        target === 'other_type' ? `samo karte drugih tipov (ne ${elem})` :
        'vse karte na polju';

    const deltaText = summarizeDeltas(cfg.terrain_atk, cfg.terrain_def, cfg.terrain_hp) || 'brez spremembe statistik';
    const extraDesc = cfg.ability_desc ? `\nOpis sposobnosti: ${cfg.ability_desc}` : '';

    return `${base.title}\n` +
           `Aktivna sposobnost: ${tName}${cardName ? ` (Karta: ${cardName})` : ''}\n` +
           `Učinek (pred spopadom / na začetku poteze): ${deltaText}\n` +
           `Cilj: ${targetLabel}${extraDesc}`;
}

document.addEventListener('DOMContentLoaded', () => {
    const badge = document.getElementById('terrainBadge');
    if (badge) {
        badge.addEventListener('click', openFieldModal);
    }
    const initTerrain = normalizeKey(document.getElementById('terrainName')?.textContent, 'neutral');
    spawnSceneParticles(initTerrain);
    updateReturnCardButton();
    pollGameState();
    setInterval(pollGameState, 1500);

    setInterval(() => {
        if (isAnimatingTurn) return;
        if (!latestGameState || latestGameState.status !== 'active') return;
        if (displayedTimeLeft > 0) {
            displayedTimeLeft -= 1;
            renderTimerUI();
        }
    }, 1000);
});

function renderTimerUI() {
    const timerEl = document.getElementById('turnTimer');
    const timerBox = document.getElementById('timerBox');
    if (timerEl) timerEl.textContent = displayedTimeLeft;
    if (timerBox) {
        timerBox.classList.toggle('urgent', !isAnimatingTurn && displayedTimeLeft <= 10);
        timerBox.classList.toggle('paused', isAnimatingTurn);
    }
}

function spawnSceneParticles(terrain) {
    const container = document.getElementById('sceneParticles');
    if (!container) return;
    const key = normalizeKey(terrain, 'neutral');
    if (container.dataset.terrain === key) return;
    container.dataset.terrain = key;

    const theme = PARTICLE_THEMES[key] || PARTICLE_THEMES.neutral;
    container.innerHTML = '';

    for (let i = 0; i < theme.count; i++) {
        const p = document.createElement('span');
        p.className = 'arena-particle';
        const size = (key === 'water') ? (4 + Math.random() * 8) : (3 + Math.random() * 5);
        const color = theme.colors[i % theme.colors.length];
        p.style.width = `${size}px`;
        p.style.height = `${size}px`;
        p.style.left = `${Math.random() * 100}%`;
        p.style.background = color;
        p.style.boxShadow = `0 0 ${size * 2}px ${color}`;
        if (key === 'water') {
            p.style.border = '1px solid rgba(255,255,255,0.65)';
            p.style.background = 'rgba(186, 230, 253, 0.25)';
        }
        p.style.animationDuration = `${7 + Math.random() * 9}s`;
        p.style.animationDelay = `${-Math.random() * 12}s`;
        container.appendChild(p);
    }
}

function triggerTerrainWave(terrain) {
    const wave = document.getElementById('terrainTransitionWave');
    if (!wave) return;
    const colorMap = {
        water: '#38bdf8',
        fire: '#f97316',
        space: '#c084fc',
        nature: '#34d399',
        mech: '#38bdf8',
        medieval: '#fbbf24',
        neutral: '#818cf8'
    };
    wave.style.color = colorMap[terrain] || '#818cf8';
    wave.classList.remove('active');
    void wave.offsetWidth;
    wave.classList.add('active');
}

function openFieldModal() {
    const curTerrain = normalizeKey(
        latestGameState?.field_terrain || document.getElementById('terrainName')?.textContent,
        'neutral'
    );
    const cfg = latestGameState?.active_terrain_config || null;
    window.AetherSound?.cardSelect?.();
    alert(buildLiveTerrainDescription(curTerrain, cfg));
}

function toggleBattleHistory(forceState = null) {
    const drawer = document.getElementById('battleHistoryDrawer');
    if (!drawer) return;
    if (typeof forceState === 'boolean') {
        drawer.classList.toggle('open', forceState);
    } else {
        drawer.classList.toggle('open');
    }
}

function updateReturnCardButton() {
    const btn = document.getElementById('btnReturnCard');
    if (!btn) return;
    const staged = latestGameState?.me?.staged || {};
    const hasStaged = stagedSlotHistory.length > 0 || Object.keys(staged).length > 0;
    const locked = !latestGameState || latestGameState.status !== 'active' || !!latestGameState.me?.ready;
    btn.disabled = !hasStaged || locked;
}

async function returnLastCardToHand() {
    if (!latestGameState || latestGameState.status !== 'active' || latestGameState.me.ready) return;
    const staged = latestGameState.me.staged || {};
    let targetSlot = stagedSlotHistory.length > 0 ? stagedSlotHistory.pop() : null;

    if (targetSlot === null || !staged[String(targetSlot)]) {
        const keys = Object.keys(staged);
        if (keys.length === 0) return;
        targetSlot = parseInt(keys[keys.length - 1], 10);
    }

    window.AetherSound?.returnCard?.();
    const fd = new FormData();
    fd.append('action', 'unstage_card');
    fd.append('match_id', MATCH_ID);
    fd.append('slot', targetSlot);
    await fetch('api/game_engine.php', { method: 'POST', body: fd });
    selectedHandIndex = null;
    pollGameState();
}

async function pollGameState() {
    if (isAnimatingTurn) return;
    try {
        const res = await fetch(`api/game_engine.php?action=poll&match_id=${MATCH_ID}&_=${Date.now()}`);
        const data = await res.json();
        if (data.error || isAnimatingTurn) return;
        latestGameState = data;
        renderGameState(data);
    } catch (err) {
        console.error('Polling error:', err);
    }
}

function renderGameState(data) {
    if (isAnimatingTurn) return;

    const terrain = normalizeKey(data.field_terrain, 'neutral');
    const body = document.getElementById('arenaBody');
    body.className = `arena-body terrain-${terrain}`;
    document.getElementById('terrainName').textContent = terrain.toUpperCase();
    spawnSceneParticles(terrain);

    if (lastSeenTerrain !== null && lastSeenTerrain !== terrain) {
        window.AetherSound?.terrainShift?.();
        triggerTerrainWave(terrain);
    }
    lastSeenTerrain = terrain;

    const srvTurn = Number(data.turn_number) || 1;
    document.getElementById('turnNumber').textContent = srvTurn;

    const waitingOverlay = document.getElementById('waitingOverlay');
    const mulliganOverlay = document.getElementById('mulliganOverlay');
    const gameOverOverlay = document.getElementById('gameOverOverlay');

    if (data.status === 'waiting') {
        waitingOverlay.classList.remove('hidden');
        mulliganOverlay.classList.add('hidden');
        stopMulliganTimer();
        return;
    } else {
        waitingOverlay.classList.add('hidden');
    }

    if (data.status === 'mulligan' && !data.me.mulligan_done && !mulliganSubmitted) {
        mulliganOverlay.classList.remove('hidden');
        startMulliganTimerIfNeeded();
        renderMulliganCards(data.me.hand);
    } else {
        mulliganOverlay.classList.add('hidden');
        stopMulliganTimer();
    }

    if (data.me) {
        document.getElementById('myName').textContent = data.me.username;
        document.getElementById('myAvatar').src = data.me.avatar;
        document.getElementById('myDeckCount').textContent = data.me.deck_count;
        document.getElementById('myHandCount').textContent = data.me.hand.length;
        renderCredits('myCreditsBox', data.me.credits_avail, data.me.credits_total);
    }

    if (data.opp) {
        document.getElementById('oppName').textContent = data.opp.username;
        document.getElementById('oppAvatar').src = data.opp.avatar;
        document.getElementById('oppDeckCount').textContent = data.opp.deck_count;
        document.getElementById('oppHandCount').textContent = data.opp.hand_count;
        renderCredits('oppCreditsBox', data.opp.credits_avail, data.opp.credits_total);
    }

    if (data.last_turn_events && data.last_turn_events.turn && data.last_turn_events.events) {
        const evTurn = parseInt(data.last_turn_events.turn, 10);
        if (evTurn > lastAnimatedTurn && srvTurn > 1) {
            lastAnimatedTurn = evTurn;
            isAnimatingTurn = true;
            renderTimerUI();
            playTurnClashAnimations(data.last_turn_events.events, data);
            return;
        }
    }

    const serverTime = Math.max(0, Number(data.time_left) || 0);
    if (srvTurn !== lastServerTurn) {
        lastServerTurn = srvTurn;
        displayedTimeLeft = serverTime;
    } else if (Math.abs(displayedTimeLeft - serverTime) > 2) {
        displayedTimeLeft = serverTime;
    }
    renderTimerUI();

    if (data.me) updateHpBar('my', data.my_hp, false);
    if (data.opp) updateHpBar('opp', data.opp_hp, false);

    renderBoardsAndHand(data);
    renderBattleLog(data.battle_log || []);
    updateTurnControls(data);
    updateReturnCardButton();

    if (data.status === 'finished') {
        gameOverOverlay.classList.remove('hidden');
        const won = parseInt(data.winner_id, 10) === parseInt(MY_USER_ID, 10);
        const isDraw = data.winner_id === null;
        document.getElementById('gameOverTitle').textContent = isDraw ? 'DRAW GAME!' : (won ? 'VICTORY!' : 'DEFEAT!');
        document.getElementById('gameOverSubtitle').textContent = data.result_text || (won ? 'You conquered the arena!' : 'Better luck next battle!');
        document.getElementById('gameOverIcon').className = isDraw
            ? 'fa-solid fa-handshake'
            : (won ? 'fa-solid fa-trophy' : 'fa-solid fa-hourglass-end');

        if (!isDraw) {
            if (won) window.AetherSound?.victory?.();
            else window.AetherSound?.defeat?.();
        }
    } else {
        gameOverOverlay.classList.add('hidden');
    }
}

function startMulliganTimerIfNeeded() {
    if (mulliganCountdownInterval !== null) return;
    mulliganSecondsLeft = 20;
    updateMulliganTimerUI();

    mulliganCountdownInterval = setInterval(() => {
        mulliganSecondsLeft -= 1;
        if (mulliganSecondsLeft < 0) {
            mulliganSecondsLeft = 0;
        }
        updateMulliganTimerUI();

        if (mulliganSecondsLeft <= 0 && !mulliganSubmitted) {
            stopMulliganTimer();
            submitMulligan();
        }
    }, 1000);
}

function stopMulliganTimer() {
    if (mulliganCountdownInterval !== null) {
        clearInterval(mulliganCountdownInterval);
        mulliganCountdownInterval = null;
    }
}

function updateMulliganTimerUI() {
    const el = document.getElementById('mulliganTimer');
    const badge = document.getElementById('mulliganTimerBadge');
    if (el) el.textContent = mulliganSecondsLeft;
    if (badge) badge.classList.toggle('urgent', mulliganSecondsLeft <= 5);
}

function updateHpBar(who, hp, animateHit = false) {
    const val = Math.max(0, Number(hp) || 0);
    const clamped = Math.max(0, Math.min(100, val));
    const bar = document.getElementById(`${who}HpBar`);
    const orbText = document.getElementById(`${who}HpText`);
    const orb = document.querySelector(`.${who}-orb`);

    if (bar) bar.style.width = `${clamped}%`;
    if (orbText) orbText.textContent = `${val}`;
    if (animateHit && orb) {
        orb.classList.remove('orb-hit');
        void orb.offsetWidth;
        orb.classList.add('orb-hit');
    }
}

function renderCredits(containerId, avail, total) {
    const box = document.getElementById(containerId);
    box.innerHTML = '';
    for (let i = 0; i < total; i++) {
        const gem = document.createElement('div');
        gem.className = 'credit-gem' + (i < avail ? ' active' : '');
        box.appendChild(gem);
    }
}

function renderMulliganCards(hand) {
    const row = document.getElementById('mulliganCardsRow');
    const cards4 = hand.slice(0, 4);
    const sig = cards4.map((c, i) => `${i}:${c.uid || c.id}:${mulliganSwapSet.has(i) ? 1 : 0}`).join('|');
    if (row.dataset.sig === sig) return;
    row.dataset.sig = sig;

    row.innerHTML = '';
    cards4.forEach((card, idx) => {
        const wrap = document.createElement('div');
        wrap.className = 'mulligan-card-wrap' + (mulliganSwapSet.has(idx) ? ' swapping' : '');
        wrap.onclick = () => {
            window.AetherSound?.cardSelect?.();
            if (mulliganSwapSet.has(idx)) {
                mulliganSwapSet.delete(idx);
            } else {
                mulliganSwapSet.add(idx);
            }
            renderMulliganCards(hand);
        };
        wrap.innerHTML = `<div class="swap-badge">SWAP</div>` + buildCardMarkup(card);
        row.appendChild(wrap);
    });
}

async function submitMulligan() {
    if (mulliganSubmitted) return;
    mulliganSubmitted = true;
    stopMulliganTimer();
    window.AetherSound?.turnEnd?.();

    const btn = document.getElementById('btnConfirmMulligan');
    if (btn) btn.disabled = true;

    const fd = new FormData();
    fd.append('action', 'mulligan');
    fd.append('match_id', MATCH_ID);
    fd.append('swap_indices', JSON.stringify(Array.from(mulliganSwapSet)));
    await fetch('api/game_engine.php', { method: 'POST', body: fd });
    mulliganSwapSet.clear();
    pollGameState();
}

function updateSelectableTargets(myBoard, myStaged, allowSelect = true) {
    for (let i = 0; i < 5; i++) {
        const mySlotEl = document.getElementById(`my-slot-${i}`);
        if (!mySlotEl) continue;
        const canPlace = allowSelect && selectedHandIndex !== null && !myStaged[String(i)];
        mySlotEl.classList.toggle('selectable-target', canPlace);
    }
}

function renderBoardSlots(myBoard, myStaged, oppBoard, allowSelect = true) {
    for (let i = 0; i < 5; i++) {
        const mySlotContent = document.querySelector(`#my-slot-${i} .slot-content`);
        if (mySlotContent) {
            if (myStaged[String(i)]) {
                mySlotContent.innerHTML = buildFieldCardMarkup(myStaged[String(i)], true);
            } else if (myBoard[i]) {
                mySlotContent.innerHTML = buildFieldCardMarkup(myBoard[i], false);
            } else {
                mySlotContent.innerHTML = '';
            }
        }

        const oppSlotContent = document.querySelector(`#opp-slot-${i} .slot-content`);
        if (oppSlotContent) {
            if (oppBoard[i]) {
                oppSlotContent.innerHTML = buildFieldCardMarkup(oppBoard[i], false);
            } else {
                oppSlotContent.innerHTML = '';
            }
        }
    }
    updateSelectableTargets(myBoard, myStaged, allowSelect);
}

function renderBoardsAndHand(data, force = false) {
    const myBoard = data.me.board || [null, null, null, null, null];
    const myStaged = data.me.staged || {};
    const oppBoard = data.opp ? (data.opp.board || [null, null, null, null, null]) : [null, null, null, null, null];
    const hand = data.me.hand || [];

    const boardSig = JSON.stringify({ myBoard, myStaged, oppBoard });
    if (force || boardSig !== lastBoardSignature) {
        lastBoardSignature = boardSig;
        renderBoardSlots(myBoard, myStaged, oppBoard, true);
    } else {
        updateSelectableTargets(myBoard, myStaged, true);
    }

    const handSig = JSON.stringify({
        handIds: hand.map((c, idx) => `${idx}:${c.uid || c.id}`),
        selectedHandIndex,
        ready: !!data.me.ready
    });

    if (force || handSig !== lastHandSignature) {
        lastHandSignature = handSig;
        const handDock = document.getElementById('playerHandDock');
        handDock.innerHTML = '';
        hand.forEach((card, idx) => {
            const isSelected = selectedHandIndex === idx;
            const slot = document.createElement('div');
            slot.className = 'hand-card-slot' + (isSelected ? ' selected' : '');

            const inner = document.createElement('div');
            inner.className = 'hand-card-inner';
            inner.onclick = (e) => {
                e.stopPropagation();
                if (data.me.ready || isAnimatingTurn) return;
                window.AetherSound?.cardSelect?.();
                selectedHandIndex = (selectedHandIndex === idx) ? null : idx;
                document.querySelectorAll('#playerHandDock .hand-card-slot').forEach((el, sIdx) => {
                    el.classList.toggle('selected', sIdx === selectedHandIndex);
                });
                updateSelectableTargets(myBoard, myStaged, true);
                updateTurnControls(data);
            };
            inner.innerHTML = buildCardMarkup(card);

            slot.appendChild(inner);
            handDock.appendChild(slot);
        });
    }
}

async function handleSlotClick(laneIndex) {
    if (!latestGameState || latestGameState.status !== 'active' || latestGameState.me.ready || isAnimatingTurn) return;

    const myStaged = latestGameState.me.staged || {};
    if (myStaged[String(laneIndex)] && selectedHandIndex === null) {
        window.AetherSound?.returnCard?.();
        stagedSlotHistory = stagedSlotHistory.filter(s => s !== laneIndex);
        const fd = new FormData();
        fd.append('action', 'unstage_card');
        fd.append('match_id', MATCH_ID);
        fd.append('slot', laneIndex);
        await fetch('api/game_engine.php', { method: 'POST', body: fd });
        pollGameState();
        return;
    }

    if (selectedHandIndex === null) return;

    const fd = new FormData();
    fd.append('action', 'stage_card');
    fd.append('match_id', MATCH_ID);
    fd.append('hand_index', selectedHandIndex);
    fd.append('slot', laneIndex);

    const res = await fetch('api/game_engine.php', { method: 'POST', body: fd });
    const out = await res.json();
    if (out.error) {
        alert(out.error);
    } else {
        window.AetherSound?.deployCard?.();
        stagedSlotHistory.push(laneIndex);
        selectedHandIndex = null;
        pollGameState();
    }
}

async function endMyTurn() {
    if (!latestGameState || latestGameState.me.ready || isAnimatingTurn) return;
    window.AetherSound?.turnEnd?.();
    stagedSlotHistory = [];
    selectedHandIndex = null;
    const fd = new FormData();
    fd.append('action', 'end_turn');
    fd.append('match_id', MATCH_ID);
    await fetch('api/game_engine.php', { method: 'POST', body: fd });
    pollGameState();
}

function updateTurnControls(data) {
    const btn = document.getElementById('btnEndTurn');
    const statusMsg = document.getElementById('turnStatusMsg');

    if (data.status !== 'active') {
        btn.disabled = true;
        statusMsg.textContent = 'Preparing match...';
        return;
    }

    if (data.me.ready) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-hourglass"></i> TURN LOCKED — WAITING...';
        statusMsg.textContent = 'Your plays are locked in! Waiting for opponent...';
    } else {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-check-double"></i> LOCK IN &amp; END TURN';
        if (selectedHandIndex !== null) {
            const c = data.me.hand[selectedHandIndex];
            statusMsg.textContent = `Selected "${c.name}" (${c.cost} Aether) — Click any lane position (replaces existing card if occupied)!`;
        } else {
            statusMsg.textContent = 'Select a card from your hand, then click a position!';
        }
    }
}

function renderBattleLog(logs) {
    const sig = JSON.stringify(logs);
    if (sig === lastLogSignature) return;
    lastLogSignature = sig;

    const container = document.getElementById('battleLogContainer');
    container.innerHTML = '';
    logs.slice().reverse().forEach(entry => {
        const div = document.createElement('div');
        div.className = 'log-item';
        div.innerHTML = entry;
        container.appendChild(div);
    });
}

function cloneCard(c) {
    if (!c) return null;
    const copy = Object.assign({}, c);
    if (copy.cur_hp === undefined) copy.cur_hp = copy.health;
    if (copy.cur_atk === undefined) copy.cur_atk = copy.attack;
    if (copy.cur_def === undefined) copy.cur_def = copy.defence;
    return copy;
}

function spawnSlashEffect(slotEl) {
    if (!slotEl) return;
    const slash = document.createElement('div');
    slash.className = 'slash-impact-fx';
    slotEl.appendChild(slash);
    setTimeout(() => slash.remove(), 680);
}

async function animateCardDefeatIfNeeded(slotId, cardObj, customLabel = 'DEFEATED!') {
    if (!cardObj) return;
    const slotEl = document.getElementById(slotId);
    const cardEl = slotEl ? slotEl.querySelector('.field-card') : null;
    window.AetherSound?.cardDestroy?.();
    if (slotEl) {
        spawnFloatingText(slotEl, customLabel, 'debuff');
    }
    if (cardEl) {
        cardEl.classList.add('card-shatter-anim');
        await sleep(920);
    }
}

function inspectFieldCard(cardObj, isStaged = false) {
    if (!cardObj) return;
    window.AetherSound?.cardSelect?.();

    const modal = document.getElementById('cardInspectModal');
    const container = document.getElementById('modalCardContainer');
    if (!modal || !container) return;

    container.innerHTML = buildCardMarkup(cardObj);
    const clonedCard = container.querySelector('.tcg-card');
    if (clonedCard) {
        clonedCard.style.transform = 'none';
        clonedCard.style.margin = '0';
        clonedCard.style.cursor = 'default';
    }

    const hp = cardObj.cur_hp !== undefined ? Math.max(0, cardObj.cur_hp) : cardObj.health;
    const atk = cardObj.cur_atk !== undefined ? Math.max(0, cardObj.cur_atk) : cardObj.attack;
    const def = cardObj.cur_def !== undefined ? Math.max(0, cardObj.cur_def) : cardObj.defence;
    const cardType = normalizeKey(cardObj.type, 'neutral').toUpperCase();
    const cardRarity = normalizeKey(cardObj.rarity, 'bronze').toUpperCase();
    const cost = cardObj.cost ?? 0;

    document.getElementById('modalCardName').textContent = cardObj.name || '';
    document.getElementById('modalCardMeta').textContent =
        `${cardRarity} • ${cardType} • Cost: ${cost} Aether${isStaged ? ' • STAGED' : ''}`;

    const statsEl = document.getElementById('modalCardStats');
    if (statsEl) {
        statsEl.textContent = `Current Stats — HP: ${hp} | ATK: ${atk} | DEF: ${def}`;
    }

    const abType = cardObj.ability_type || 'none';
    const abName = cardObj.ability_name || 'None';
    const abDesc = cardObj.ability_desc || '';
    const descEl = document.getElementById('modalCardAbilityDesc');

    if (abType === 'none' || abName === 'None') {
        descEl.textContent = 'Ta karta nima posebne sposobnosti (No Ability).';
    } else {
        descEl.textContent = abDesc
            ? `${abName}: ${abDesc}`
            : `${abName} (${abType}): Posebna sposobnost na bojišču.`;
    }

    modal.classList.add('open');
}

function applyVisualAndSimDelta(boardArr, side, predicateFn, dAtk, dDef, dHp, tone, prefixText, summaryText) {
    for (let i = 0; i < 5; i++) {
        const card = boardArr[i];
        if (!card || !predicateFn(card)) continue;

        card.cur_atk = (Number(card.cur_atk) || 0) + dAtk;
        card.cur_def = (Number(card.cur_def) || 0) + dDef;
        card.cur_hp  = (Number(card.cur_hp) || 0) + dHp;

        const slotId = (side === 'p1') ? `my-slot-${i}` : `opp-slot-${i}`;
        const slotEl = document.getElementById(slotId);
        if (slotEl) {
            slotEl.classList.add(tone === 'buff' ? 'slot-buff-anim' : 'slot-debuff-anim');
            spawnFloatingText(slotEl, `${prefixText}${summaryText ? ` (${summaryText})` : ''}`, tone);
            setTimeout(() => slotEl.classList.remove('slot-buff-anim', 'slot-debuff-anim'), 1100);
        }
    }
}

async function playTurnClashAnimations(events, fullData) {
    isAnimatingTurn = true;
    renderTimerUI();

    const banner = document.getElementById('combatBanner');
    const bannerText = document.getElementById('combatBannerText');
    const statusMsg = document.getElementById('turnStatusMsg');
    banner.classList.remove('hidden');

    let simMyHp = Number(fullData.my_hp) || 100;
    let simOppHp = Number(fullData.opp_hp) || 100;
    for (const ev of events) {
        if (ev.type === 'direct_attack') {
            const isMyAttack = (ev.attacker === fullData.my_side);
            const dmg = Number(ev.damage) || 0;
            if (isMyAttack) simOppHp += dmg;
            else simMyHp += dmg;
        }
    }

    const simMyBoard = (fullData.me?.board || [null, null, null, null, null]).map(cloneCard);
    const simOppBoard = (fullData.opp?.board || [null, null, null, null, null]).map(cloneCard);
    const simMyStaged = {};
    const pendingRevealSlots = new Set();
    const destroyedByEffectSlots = new Set();

    // Pri zamenjanih kartah najprej prikažemo STARO karto (ev.card) in označimo slot, da nova karta ne uide pred uničenjem
    for (const ev of events) {
        if (ev.type === 'card_destroyed' && String(ev.reason || '').toLowerCase().startsWith('replaced by ')) {
            const slot = Number(ev.slot);
            const sideKey = (ev.side === fullData.my_side) ? 'my' : 'opp';
            pendingRevealSlots.add(`${sideKey}:${slot}`);
            if (sideKey === 'my') {
                simMyBoard[slot] = ev.card ? cloneCard(ev.card) : null;
            } else {
                simOppBoard[slot] = ev.card ? cloneCard(ev.card) : null;
            }
        }
    }

    for (const ev of events) {
        if (ev.type === 'card_destroyed' && (ev.reason === 'Debuff / Aura' || ev.reason === 'Terrain Shift')) {
            const slot = Number(ev.slot);
            const sideKey = (ev.side === fullData.my_side) ? 'my' : 'opp';
            destroyedByEffectSlots.add(`${sideKey}:${slot}`);
            if (sideKey === 'my' && !simMyBoard[slot] && ev.card) {
                simMyBoard[slot] = cloneCard(ev.card);
            } else if (sideKey === 'opp' && !simOppBoard[slot] && ev.card) {
                simOppBoard[slot] = cloneCard(ev.card);
            }
        }
        if (ev.type === 'card_duel') {
            const lane = Number(ev.lane);
            const myBefore = (fullData.my_side === 'p1') ? ev.c1_before : ev.c2_before;
            const oppBefore = (fullData.my_side === 'p1') ? ev.c2_before : ev.c1_before;

            if (myBefore && !pendingRevealSlots.has(`my:${lane}`)) simMyBoard[lane] = cloneCard(myBefore);
            if (oppBefore && !pendingRevealSlots.has(`opp:${lane}`)) simOppBoard[lane] = cloneCard(oppBefore);
        }
    }

    const getEventPredicate = (ev) => {
        if (ev.type === 'terrain_turn_tick') {
            const tScope = normalizeKey(ev.terrain_target, 'all');
            const tElem  = normalizeKey(ev.terrain_type, '');
            return (c) => {
                if (!c) return false;
                const cType = normalizeKey(c.type, 'neutral');
                if (tScope === 'same_type')  return tElem !== '' && cType === tElem;
                if (tScope === 'other_type') return tElem !== '' && cType !== tElem;
                return true;
            };
        }
        const srcType = normalizeKey(ev.source_type || ev.card_type, '');
        const isBuff = (ev.type === 'buff_same');
        return (c) => {
            if (!c) return false;
            const cType = normalizeKey(c.type, 'neutral');
            return isBuff ? (srcType !== '' && cType === srcType) : (srcType !== '' && cType !== srcType);
        };
    };

    const preCombatBuffEvents = events.filter(
        e => e.type === 'buff_same' || e.type === 'debuff_other' || e.type === 'terrain_turn_tick'
    );
    // Obraten vrstni red: povrnemo vrednosti na stanje pred učinki poteze (natančen inverz prištevanja d v applyVisualAndSimDelta)
    for (let idx = preCombatBuffEvents.length - 1; idx >= 0; idx--) {
        const bev = preCombatBuffEvents[idx];
        const dAtk = Number(bev.d_atk) || 0;
        const dDef = Number(bev.d_def) || 0;
        const dHp  = Number(bev.d_hp) || 0;
        const pred = getEventPredicate(bev);

        for (const [sideKey, b] of [['my', simMyBoard], ['opp', simOppBoard]]) {
            for (let i = 0; i < 5; i++) {
                if (pendingRevealSlots.has(`${sideKey}:${i}`)) continue;
                const card = b[i];
                if (!card || !pred(card)) continue;

                card.cur_atk = (Number(card.cur_atk) || 0) - dAtk;
                card.cur_def = (Number(card.cur_def) || 0) - dDef;

                const curHp = Number(card.cur_hp) || 0;
                if (destroyedByEffectSlots.has(`${sideKey}:${i}`) && curHp <= 0 && dHp < 0) {
                    // Karta je bila uničena zaradi debuffa: začetni HP pred debuffom je bil vsaj |dHp| (omejen z osnovnim HP)
                    const baseHp = Number(card.health) || Math.abs(dHp);
                    card.cur_hp = Math.min(baseHp, Math.max(1, Math.abs(dHp)));
                } else {
                    card.cur_hp = curHp - dHp;
                }
            }
        }
    }

    updateHpBar('my', simMyHp, false);
    updateHpBar('opp', simOppHp, false);
    lastBoardSignature = '';
    renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);

    bannerText.textContent = `TURN ${fullData.turn_number - 1} RESOLUTION`;
    if (statusMsg) statusMsg.textContent = 'Resolving turn effects & clashes — timer paused!';
    await sleep(900);

    for (const ev of events) {
        if (ev.type === 'reveal') {
            const slot = Number(ev.slot);
            const isMySide = (ev.side === fullData.my_side);
            pendingRevealSlots.delete(`${isMySide ? 'my' : 'opp'}:${slot}`);
            if (isMySide && ev.card) simMyBoard[slot] = cloneCard(ev.card);
            if (!isMySide && ev.card) simOppBoard[slot] = cloneCard(ev.card);
            lastBoardSignature = '';
            renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);

        } else if (ev.type === 'terrain_change') {
            const nextTerrain = normalizeKey(ev.terrain, 'neutral');
            const cfg = ev.config || null;
            const deltaDesc = cfg ? summarizeDeltas(cfg.terrain_atk, cfg.terrain_def, cfg.terrain_hp) : '';
            window.AetherSound?.terrainShift?.();
            triggerTerrainWave(nextTerrain);
            spawnSceneParticles(nextTerrain);
            bannerText.textContent = `TERRAIN SHIFT: ${nextTerrain.toUpperCase()}${deltaDesc ? ` (${deltaDesc})` : ''}`;
            if (statusMsg) {
                statusMsg.textContent = `Arena shifted to ${nextTerrain.toUpperCase()}${deltaDesc ? ` — ${deltaDesc}` : ''}!`;
            }
            document.getElementById('arenaBody').className = `arena-body terrain-${nextTerrain}`;
            document.getElementById('terrainName').textContent = nextTerrain.toUpperCase();
            lastSeenTerrain = nextTerrain;
            renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);
            await sleep(1650);

        } else if (ev.type === 'terrain_cancel') {
            window.AetherSound?.terrainShift?.();
            triggerTerrainWave('neutral');
            spawnSceneParticles('neutral');
            bannerText.textContent = `TERRAIN CANCELED — AETHER SANCTUM RESTORED`;
            if (statusMsg) statusMsg.textContent = 'Elemental terrain canceled — back to neutral field.';
            document.getElementById('arenaBody').className = `arena-body terrain-neutral`;
            document.getElementById('terrainName').textContent = `NEUTRAL`;
            lastSeenTerrain = 'neutral';
            renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);
            await sleep(1550);

        } else if (ev.type === 'buff_same' || ev.type === 'debuff_other') {
            const dAtk = Number(ev.d_atk) || 0;
            const dDef = Number(ev.d_def) || 0;
            const dHp  = Number(ev.d_hp) || 0;
            const isBuff = (ev.type === 'buff_same');
            const summary = summarizeDeltas(dAtk, dDef, dHp);

            window.AetherSound?.cardSelect?.();
            bannerText.textContent = `${isBuff ? 'BUFF' : 'DEBUFF'}: ${String(ev.ability || ev.source || '').toUpperCase()}${summary ? ` (${summary})` : ''}`;
            if (statusMsg) {
                statusMsg.textContent = `${ev.source || 'Card'} (${ev.ability || ''}) applies ${summary || 'effect'} to ${ev.affected || 0} card(s) on field.`;
            }

            const pred = getEventPredicate(ev);
            const tone = isBuff ? 'buff' : 'debuff';
            const prefix = isBuff ? 'BUFF' : 'DEBUFF';

            applyVisualAndSimDelta(simMyBoard, fullData.my_side, pred, dAtk, dDef, dHp, tone, prefix, summary);
            applyVisualAndSimDelta(simOppBoard, fullData.my_side === 'p1' ? 'p2' : 'p1', pred, dAtk, dDef, dHp, tone, prefix, summary);

            lastBoardSignature = '';
            renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);
            await sleep(1350);

        } else if (ev.type === 'terrain_turn_tick') {
            const dAtk = Number(ev.d_atk) || 0;
            const dDef = Number(ev.d_def) || 0;
            const dHp  = Number(ev.d_hp) || 0;
            const summary = summarizeDeltas(dAtk, dDef, dHp);
            const isNegative = (dAtk < 0 || dDef < 0 || dHp < 0);
            const tone = isNegative ? 'debuff' : 'buff';
            const pred = getEventPredicate(ev);

            window.AetherSound?.terrainShift?.();
            bannerText.textContent = `TERRAIN EFFECT (${String(ev.terrain || 'FIELD').toUpperCase()}): ${summary}`;
            if (statusMsg) {
                statusMsg.textContent = `Terrain "${ev.terrain}" applies ${summary} before combat.`;
            }

            applyVisualAndSimDelta(simMyBoard, fullData.my_side, pred, dAtk, dDef, dHp, tone, 'TERRAIN', summary);
            applyVisualAndSimDelta(simOppBoard, fullData.my_side === 'p1' ? 'p2' : 'p1', pred, dAtk, dDef, dHp, tone, 'TERRAIN', summary);

            lastBoardSignature = '';
            renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);
            await sleep(1250);

        } else if (ev.type === 'card_destroyed') {
            const slot = Number(ev.slot);
            const isMySide = (ev.side === fullData.my_side);
            const slotId = isMySide ? `my-slot-${slot}` : `opp-slot-${slot}`;
            const targetBoard = isMySide ? simMyBoard : simOppBoard;
            const isReplaced = String(ev.reason || '').toLowerCase().startsWith('replaced by ');
            const cardObj = isReplaced ? ev.card : (targetBoard[slot] || ev.card);

            if (cardObj) {
                targetBoard[slot] = cloneCard(cardObj);
                targetBoard[slot].cur_hp = 0;
                lastBoardSignature = '';
                renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);
                bannerText.textContent = isReplaced
                    ? `${String(cardObj.name || 'CARD').toUpperCase()} REPLACED!`
                    : `${String(cardObj.name || 'CARD').toUpperCase()} DESTROYED!`;
                await animateCardDefeatIfNeeded(slotId, targetBoard[slot], isReplaced ? 'REPLACED!' : 'DESTROYED!');
                targetBoard[slot] = null;
                lastBoardSignature = '';
                renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);
            }

        } else if (ev.type === 'direct_attack') {
            window.AetherSound?.attackHit?.();
            const lane = Number(ev.lane);
            const dmg = Number(ev.damage) || 0;
            const isMyAttack = (ev.attacker === fullData.my_side);
            const attackerSlotId = isMyAttack ? `my-slot-${lane}` : `opp-slot-${lane}`;
            const targetSlotId = isMyAttack ? `opp-slot-${lane}` : `my-slot-${lane}`;
            const targetOrb = isMyAttack ? document.querySelector('.opp-orb') : document.querySelector('.my-orb');

            const attackerEl = document.getElementById(attackerSlotId);
            if (attackerEl) {
                attackerEl.classList.add(isMyAttack ? 'slot-lunge-up' : 'slot-lunge-down');
            }

            if (isMyAttack) {
                simOppHp = Math.max(0, simOppHp - dmg);
                updateHpBar('opp', simOppHp, true);
            } else {
                simMyHp = Math.max(0, simMyHp - dmg);
                updateHpBar('my', simMyHp, true);
            }

            bannerText.textContent = `${String(ev.card?.name || 'UNIT').toUpperCase()} DIRECT STRIKE (-${dmg} HP)`;
            if (statusMsg) {
                statusMsg.textContent = isMyAttack
                    ? `Your ${ev.card?.name} dealt ${dmg} damage to opponent!`
                    : `Enemy ${ev.card?.name} dealt ${dmg} damage to you!`;
            }

            highlightSlotAndFloat(targetSlotId, `-${dmg} HP`);
            if (targetOrb) spawnFloatingText(targetOrb, `-${dmg} HP`, 'debuff');

            await sleep(1750);
            if (attackerEl) {
                attackerEl.classList.remove('slot-lunge-up', 'slot-lunge-down');
            }

        } else if (ev.type === 'card_duel') {
            window.AetherSound?.attackHit?.();
            const lane = Number(ev.lane);
            const vsBadge = document.getElementById(`vs-badge-${lane}`);
            if (vsBadge) vsBadge.classList.add('clashing');

            const mySlot = document.getElementById(`my-slot-${lane}`);
            const oppSlot = document.getElementById(`opp-slot-${lane}`);
            if (mySlot) {
                mySlot.classList.add('slot-lunge-up', 'slot-clash-anim');
                spawnSlashEffect(mySlot);
            }
            if (oppSlot) {
                oppSlot.classList.add('slot-lunge-down', 'slot-clash-anim');
                spawnSlashEffect(oppSlot);
            }

            const dmgToMe = (fullData.my_side === 'p1') ? (Number(ev.dmg_to_1) || 0) : (Number(ev.dmg_to_2) || 0);
            const dmgToOpp = (fullData.my_side === 'p1') ? (Number(ev.dmg_to_2) || 0) : (Number(ev.dmg_to_1) || 0);

            const myAfter = (fullData.my_side === 'p1') ? ev.c1 : ev.c2;
            const oppAfter = (fullData.my_side === 'p1') ? ev.c2 : ev.c1;

            if (myAfter) {
                simMyBoard[lane] = cloneCard(myAfter);
            } else if (simMyBoard[lane]) {
                simMyBoard[lane].cur_hp = Math.max(0, (Number(simMyBoard[lane].cur_hp) || 0) - dmgToMe);
            }

            if (oppAfter) {
                simOppBoard[lane] = cloneCard(oppAfter);
            } else if (simOppBoard[lane]) {
                simOppBoard[lane].cur_hp = Math.max(0, (Number(simOppBoard[lane].cur_hp) || 0) - dmgToOpp);
            }

            lastBoardSignature = '';
            renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);

            bannerText.textContent = `CLASH: YOUR CARD -${dmgToMe} HP | ENEMY CARD -${dmgToOpp} HP`;
            if (statusMsg) {
                statusMsg.textContent = `Clash resolved — your card took ${dmgToMe} dmg, enemy card took ${dmgToOpp} dmg.`;
            }

            if (mySlot && simMyBoard[lane]) spawnFloatingText(mySlot, dmgToMe > 0 ? `-${dmgToMe} HP` : 'GUARDED', 'debuff');
            if (oppSlot && simOppBoard[lane]) spawnFloatingText(oppSlot, dmgToOpp > 0 ? `-${dmgToOpp} HP` : 'GUARDED', 'debuff');

            await sleep(1250);

            const shatterPromises = [];
            if (simMyBoard[lane] && simMyBoard[lane].cur_hp <= 0) {
                shatterPromises.push(animateCardDefeatIfNeeded(`my-slot-${lane}`, simMyBoard[lane], 'DEFEATED!'));
            }
            if (simOppBoard[lane] && simOppBoard[lane].cur_hp <= 0) {
                shatterPromises.push(animateCardDefeatIfNeeded(`opp-slot-${lane}`, simOppBoard[lane], 'DEFEATED!'));
            }
            if (shatterPromises.length > 0) {
                await Promise.all(shatterPromises);
                if (simMyBoard[lane] && simMyBoard[lane].cur_hp <= 0) simMyBoard[lane] = null;
                if (simOppBoard[lane] && simOppBoard[lane].cur_hp <= 0) simOppBoard[lane] = null;
                lastBoardSignature = '';
                renderBoardSlots(simMyBoard, simMyStaged, simOppBoard, false);
            }

            if (vsBadge) vsBadge.classList.remove('clashing');
            if (mySlot) mySlot.classList.remove('slot-lunge-up', 'slot-clash-anim');
            if (oppSlot) oppSlot.classList.remove('slot-lunge-down', 'slot-clash-anim');
            await sleep(450);
        }
    }

    await sleep(450);
    banner.classList.add('hidden');
    isAnimatingTurn = false;
    lastBoardSignature = '';
    const finalData = (latestGameState && Number(latestGameState.turn_number) >= Number(fullData.turn_number))
        ? latestGameState
        : fullData;
    displayedTimeLeft = Math.max(0, Number(finalData.time_left) || 60);
    lastServerTurn = Number(finalData.turn_number) || lastServerTurn;
    renderTimerUI();
    renderGameState(finalData);
}

function highlightSlotAndFloat(slotId, text) {
    const el = document.getElementById(slotId);
    if (!el) return;
    el.classList.add('slot-clash-anim');
    spawnSlashEffect(el);
    spawnFloatingText(el, text, 'debuff');
    setTimeout(() => el.classList.remove('slot-clash-anim'), 950);
}

function spawnFloatingText(anchorEl, text, tone = 'debuff') {
    const rect = anchorEl.getBoundingClientRect();
    const fl = document.createElement('div');
    fl.className = `floating-dmg tone-${tone}`;
    fl.textContent = text;
    fl.style.left = `${rect.left + rect.width / 2}px`;
    fl.style.top = `${rect.top + rect.height / 2}px`;
    document.body.appendChild(fl);
    setTimeout(() => fl.remove(), 1750);
}

function sleep(ms) {
    return new Promise(resolve => setTimeout(resolve, ms));
}

function buildFieldCardMarkup(card, isStaged) {
    const hp = card.cur_hp !== undefined ? Math.max(0, card.cur_hp) : card.health;
    const atk = card.cur_atk !== undefined ? Math.max(0, card.cur_atk) : card.attack;
    const def = card.cur_def !== undefined ? Math.max(0, card.cur_def) : card.defence;
    const cardType = normalizeKey(card.type, 'neutral');
    const cardRarity = normalizeKey(card.rarity, 'bronze');
    const abText = (card.ability_type && card.ability_type !== 'none') ? `✨ ${card.ability_name}` : '';
    const typeIcon = getTypeIconHtml(cardType);
    const encodedCard = encodeURIComponent(JSON.stringify(card));

    return `
    <div class="field-card type-${escapeHtml(cardType)} rarity-${escapeHtml(cardRarity)} ${isStaged ? 'staged-card' : ''}"
         data-card-json="${encodedCard}"
         onclick="event.stopPropagation(); inspectFieldCard(JSON.parse(decodeURIComponent(this.dataset.cardJson)), ${isStaged ? 'true' : 'false'});">
        ${isStaged ? '<span class="staged-pill">STAGED (Click to undo)</span>' : ''}
        <div class="fc-header-bar">
            <span class="fc-name">${escapeHtml(card.name)}</span>
            ${typeIcon}
        </div>
        <div class="fc-art-frame">
            <img class="fc-art" src="${escapeHtml(card.image_url)}" alt="${escapeHtml(card.name)}">
        </div>
        ${abText ? `<div class="fc-ability-mini">${escapeHtml(abText)}</div>` : ''}
        <div class="fc-stats">
            <div class="fc-stat-pill fc-stat-hp" title="Health"><i class="fa-solid fa-heart"></i><strong>${hp}</strong></div>
            <div class="fc-stat-pill fc-stat-atk" title="Attack"><i class="fa-solid fa-khanda"></i><strong>${atk}</strong></div>
            <div class="fc-stat-pill fc-stat-def" title="Defence"><i class="fa-solid fa-shield-halved"></i><strong>${def}</strong></div>
        </div>
    </div>`;
}

function buildCardMarkup(card) {
    const cardType = normalizeKey(card.type, 'neutral');
    const cardRarity = normalizeKey(card.rarity, 'bronze');
    const info = TYPE_ICONS[cardType] || TYPE_ICONS.neutral;
    const abBadge = (card.ability_type && card.ability_type !== 'none')
        ? `<span class="ab-active" title="${escapeHtml(card.ability_desc || '')}"><i class="fa-solid fa-sparkles"></i> ${escapeHtml(card.ability_name)}</span>`
        : `<span class="ab-none"><i class="fa-solid fa-ban"></i> No Ability</span>`;

    return `
    <div class="tcg-card type-${escapeHtml(cardType)} rarity-${escapeHtml(cardRarity)}"
         data-id="${card.id}"
         data-name="${escapeHtml(card.name)}"
         data-type="${escapeHtml(cardType)}"
         data-rarity="${escapeHtml(cardRarity)}"
         data-cost="${card.cost}"
         data-hp="${card.health}"
         data-atk="${card.attack}"
         data-def="${card.defence}"
         data-abtype="${escapeHtml(card.ability_type || 'none')}"
         data-abname="${escapeHtml(card.ability_name || 'None')}"
         data-abdesc="${escapeHtml(card.ability_desc || '')}"
         data-img="${escapeHtml(card.image_url)}">
        <div class="card-cost-gem">${card.cost}</div>
        <div class="card-rarity-pill">${escapeHtml(cardRarity)}</div>
        <div class="card-header">
            <span class="card-title">${escapeHtml(card.name)}</span>
        </div>
        <div class="card-art-frame">
            <img src="${escapeHtml(card.image_url)}" alt="${escapeHtml(card.name)}" loading="lazy">
            <span class="card-type-badge" title="${escapeHtml(info.label)}"><i class="${info.icon}"></i></span>
        </div>
        <div class="card-stats-grid">
            <div class="stat-box stat-hp"><i class="fa-solid fa-heart"></i> <span>${card.health}</span></div>
            <div class="stat-box stat-atk"><i class="fa-solid fa-khanda"></i> <span>${card.attack}</span></div>
            <div class="stat-box stat-def"><i class="fa-solid fa-shield-halved"></i> <span>${card.defence}</span></div>
        </div>
        <div class="card-ability-box">${abBadge}</div>
    </div>`;
}

function escapeHtml(str) {
    return String(str || '').replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
}