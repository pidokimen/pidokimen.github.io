<?php
require_once 'includes/db.php';
require_once 'includes/functions.php';
requireLogin();

$user = getCurrentUser($pdo);
$matchId = (int)($_GET['match_id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM matches WHERE id = ? AND (player1_id = ? OR player2_id = ?)");
$stmt->execute([$matchId, $user['id'], $user['id']]);
$match = $stmt->fetch();

if (!$match) {
    header("Location: lobby.php");
    exit;
}

$initialTerrain = strtolower(trim((string)($match['field_terrain'] ?? 'neutral')));
if ($initialTerrain === '') {
    $initialTerrain = 'neutral';
}
$ver = '20261208_v10';
?>
<!DOCTYPE html>
<html lang="sl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AetherClash Arena — Match #<?= $matchId ?></title>
    <link rel="icon" href="https://cdn-icons-png.flaticon.com/512/2085/2085841.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@700;900&family=Inter:wght@400;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= $ver ?>">
    <link rel="stylesheet" href="assets/css/arena.css?v=<?= $ver ?>">
</head>
<body class="arena-body terrain-<?= htmlspecialchars($initialTerrain) ?>" id="arenaBody">

<!-- Živa večplastna scena bojišča -->
<div class="arena-scene-layer" id="arenaSceneLayer" aria-hidden="true">
    <div class="scene-backdrop"></div>
    <div class="scene-architecture"></div>
    <div class="scene-atmosphere"></div>
    <div class="scene-particles" id="sceneParticles"></div>
    <div class="scene-vignette"></div>
</div>

<!-- Kinematografski prehod ob spremembi terena -->
<div class="terrain-transition-wave" id="terrainTransitionWave" aria-hidden="true"></div>

<header class="arena-hud">
    <div class="hud-left">
        <a href="lobby.php" class="btn-hud-exit" title="Back to Lobby"><i class="fa-solid fa-door-open"></i> Lobby</a>
        <div class="terrain-indicator" id="terrainBadge" title="Klikni za razlago trenutnega terena">
            <i class="fa-solid fa-globe"></i> Field: <span id="terrainName"><?= strtoupper(htmlspecialchars($initialTerrain)) ?></span>
        </div>
    </div>

    <div class="hud-center">
        <div class="turn-box">
            <span class="turn-lbl">TURN <strong id="turnNumber">1</strong></span>
            <div class="timer-ring" id="timerBox">
                <i class="fa-solid fa-clock"></i> <span id="turnTimer">60</span>s
            </div>
        </div>
    </div>

    <div class="hud-right">
        <form action="api/game_engine.php" method="POST" style="display:inline;">
            <input type="hidden" name="action" value="forfeit">
            <input type="hidden" name="match_id" value="<?= $matchId ?>">
            <button type="submit" class="btn-hud-forfeit" onclick="return confirm('Surrender this match?')"><i class="fa-solid fa-flag"></i> Surrender</button>
        </form>
    </div>
</header>

<div class="arena-workspace">
    <!-- Click-only Battle History Drawer -->
    <div class="battle-history-drawer" id="battleHistoryDrawer">
        <button type="button" class="history-tab" id="btnToggleHistory" onclick="toggleBattleHistory()">
            <i class="fa-solid fa-scroll"></i>
            <span>History</span>
        </button>
        <aside class="battle-log-sidebar" id="battleLogSidebar">
            <div class="log-header">
                <span><i class="fa-solid fa-scroll"></i> Battle History</span>
                <button type="button" class="log-close-btn" onclick="toggleBattleHistory(false)" title="Close">&times;</button>
            </div>
            <div class="log-entries" id="battleLogContainer">
                <div class="log-empty">Match initialized. Preparing decks...</div>
            </div>
        </aside>
    </div>

    <!-- Kompakten stranski oltar nasprotnika (zgoraj levo) -->
    <aside class="commander-totem opponent-totem" aria-label="Opponent Commander">
        <div class="totem-portrait-ring">
            <img id="oppAvatar" src="https://api.dicebear.com/7.x/bottts/svg?seed=Opp" alt="Opponent">
            <div class="totem-hp-gem opp-orb" title="Opponent Vitality">
                <span id="oppHpText">100</span>
            </div>
        </div>
        <div class="totem-details">
            <h3 id="oppName">Waiting...</h3>
            <div class="totem-mini-hp">
                <div class="totem-hp-fill opp-hp" id="oppHpBar" style="width:100%;"></div>
            </div>
            <div class="totem-counts">
                <span title="Cards in Deck"><i class="fa-solid fa-layer-group"></i> <strong id="oppDeckCount">0</strong></span>
                <span title="Cards in Hand"><i class="fa-solid fa-clone"></i> <strong id="oppHandCount">0</strong></span>
            </div>
            <div class="credit-gems" id="oppCreditsBox" title="Opponent Aether"></div>
        </div>
    </aside>

    <!-- Kompakten stranski oltar igralca (spodaj desno) -->
    <aside class="commander-totem player-totem" aria-label="Your Commander">
        <div class="totem-portrait-ring">
            <img id="myAvatar" src="<?= htmlspecialchars($user['avatar']) ?>" alt="You">
            <div class="totem-hp-gem my-orb" title="Your Vitality">
                <span id="myHpText">100</span>
            </div>
        </div>
        <div class="totem-details">
            <h3 id="myName"><?= htmlspecialchars($user['username']) ?></h3>
            <div class="totem-mini-hp">
                <div class="totem-hp-fill my-hp" id="myHpBar" style="width:100%;"></div>
            </div>
            <div class="totem-counts">
                <span title="Cards in Deck"><i class="fa-solid fa-layer-group"></i> <strong id="myDeckCount">0</strong></span>
                <span title="Cards in Hand"><i class="fa-solid fa-clone"></i> <strong id="myHandCount">0</strong>/8</span>
            </div>
            <div class="credit-gems" id="myCreditsBox" title="Available Aether"></div>
        </div>
    </aside>

    <main class="battlefield-center">
        <!-- Povečana taktična bojna miza -->
        <div class="tactical-table" id="lanesBoard">
            <div class="table-engraving-ring" aria-hidden="true"></div>

            <div class="lanes-row opp-row" id="oppLanesRow">
                <?php for ($i = 0; $i < 5; $i++): ?>
                <div class="board-slot opp-slot" data-lane="<?= $i ?>" id="opp-slot-<?= $i ?>">
                    <div class="slot-content"></div>
                </div>
                <?php endfor; ?>
            </div>

            <div class="table-frontline">
                <div class="frontline-rail"></div>
                <div class="clash-divider">
                    <?php for ($i = 0; $i < 5; $i++): ?>
                    <div class="lane-vs-badge" id="vs-badge-<?= $i ?>">
                        <span><i class="fa-solid fa-khanda"></i></span>
                    </div>
                    <?php endfor; ?>
                </div>
            </div>

            <div class="lanes-row my-row" id="myLanesRow">
                <?php for ($i = 0; $i < 5; $i++): ?>
                <div class="board-slot my-slot" data-lane="<?= $i ?>" id="my-slot-<?= $i ?>" onclick="handleSlotClick(<?= $i ?>)">
                    <div class="slot-content"></div>
                </div>
                <?php endfor; ?>
            </div>
        </div>

        <div class="turn-dock-bar">
            <div id="turnStatusMsg" class="status-banner">Select a card from your hand, then click a position!</div>
            <button type="button" id="btnReturnCard" class="btn-return-card" onclick="returnLastCardToHand()" disabled>
                <i class="fa-solid fa-rotate-left"></i> Vrni karto v roko
            </button>
            <button type="button" id="btnEndTurn" class="btn-end-turn" onclick="endMyTurn()">
                <i class="fa-solid fa-check-double"></i> LOCK IN &amp; END TURN
            </button>
        </div>

        <div class="player-hand-dock" id="playerHandDock"></div>
    </main>
</div>

<div id="waitingOverlay" class="arena-overlay hidden">
    <div class="overlay-card">
        <i class="fa-solid fa-satellite-dish fa-spin" style="font-size:3rem; color:#f59e0b;"></i>
        <h2>Waiting for Challenger...</h2>
        <p>Share Match <strong>#<?= $matchId ?></strong> or open another account to join from the Lobby.</p>
        <a href="lobby.php" class="btn btn-secondary">Return to Lobby</a>
    </div>
</div>

<div id="mulliganOverlay" class="arena-overlay hidden">
    <div class="overlay-card mulligan-box">
        <div class="mulligan-top-bar">
            <h2><i class="fa-solid fa-shuffle"></i> Opening Hand Mulligan</h2>
            <div class="mulligan-timer" id="mulliganTimerBadge">
                <i class="fa-solid fa-hourglass-half"></i> <span id="mulliganTimer">20</span>s
            </div>
        </div>
        <p>Click any of your <strong>4 starting cards</strong> you wish to replace with a random card from your deck.</p>
        <div class="mulligan-cards-row" id="mulliganCardsRow"></div>
        <div class="mulligan-actions">
            <button type="button" id="btnConfirmMulligan" class="btn btn-gold btn-lg" onclick="submitMulligan()">
                <i class="fa-solid fa-check"></i> Confirm Hand &amp; Start Duel
            </button>
        </div>
    </div>
</div>

<div id="combatBanner" class="combat-banner hidden">
    <span id="combatBannerText">RESOLVING TURN CLASH!</span>
</div>

<div id="gameOverOverlay" class="arena-overlay hidden">
    <div class="overlay-card gameover-box">
        <i id="gameOverIcon" class="fa-solid fa-trophy" style="font-size:4rem; color:#f59e0b;"></i>
        <h1 id="gameOverTitle">VICTORY!</h1>
        <p id="gameOverSubtitle">You defeated your opponent!</p>
        <a href="lobby.php" class="btn btn-gold btn-lg"><i class="fa-solid fa-rotate-left"></i> Back to Arena Lobby</a>
    </div>
</div>

<div id="cardInspectModal" class="modal-overlay" onclick="closeInspectModal(event)">
    <div class="modal-card-preview" onclick="event.stopPropagation()">
        <button class="modal-close" onclick="closeInspectModal()">&times;</button>
        <div id="modalCardContainer"></div>
        <div class="modal-card-details">
            <h3 id="modalCardName"></h3>
            <p id="modalCardMeta" class="meta-tags"></p>
            <p id="modalCardStats" class="meta-tags"></p>
            <div class="modal-ability-detail">
                <h4><i class="fa-solid fa-wand-magic-sparkles"></i> Special Ability</h4>
                <p id="modalCardAbilityDesc"></p>
            </div>
        </div>
    </div>
</div>

<script>
    const MATCH_ID = <?= $matchId ?>;
    const MY_USER_ID = <?= (int)$user['id'] ?>;
    window.AETHER_SOUND_CONFIG = {
        enabled: <?= ((int)($user['sound_enabled'] ?? 1) === 1) ? 'true' : 'false' ?>,
        volume: <?= (int)($user['sound_volume'] ?? 80) ?>,
        saveUrl: 'api/save_sound.php'
    };
</script>
<script src="assets/js/main.js?v=<?= $ver ?>"></script>
<script src="assets/js/sound.js?v=<?= $ver ?>"></script>
<script src="assets/js/arena.js?v=<?= $ver ?>"></script>
</body>
</html>