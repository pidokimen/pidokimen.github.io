<?php
require_once 'includes/db.php';
require_once 'includes/functions.php';
requireLogin();

$user = getCurrentUser($pdo);

$activeSlot = (int)($user['active_deck_slot'] ?? 1);
if ($activeSlot < 1 || $activeSlot > 3) {
    $activeSlot = 1;
}

$rarityLimits = [
    'basic'   => 5,
    'bronze'  => 4,
    'silver'  => 3,
    'gold'    => 2,
    'diamond' => 1
];

$stmtDeck = $pdo->prepare("
    SELECT ud.quantity, c.name, c.rarity
    FROM user_deck ud
    JOIN cards c ON c.id = ud.card_id
    WHERE ud.user_id = ? AND ud.deck_slot = ?
");
$stmtDeck->execute([$user['id'], $activeSlot]);
$activeDeckRows = $stmtDeck->fetchAll();

$deckCount = 0;
$deckViolations = [];
foreach ($activeDeckRows as $row) {
    $qty = (int)$row['quantity'];
    $deckCount += $qty;
    $rKey = strtolower(trim((string)($row['rarity'] ?? 'basic')));
    $cap = $rarityLimits[$rKey] ?? 4;
    if ($qty > $cap) {
        $deckViolations[] = "{$row['name']} ({$qty}/{$cap})";
    }
}
$isDeckValid = ($deckCount === 30 && empty($deckViolations));

$aiBots = $pdo->query("SELECT * FROM users WHERE is_ai = 1 ORDER BY id ASC")->fetchAll();

$openMatches = $pdo->prepare("
    SELECT m.*, u.username AS host_name, u.avatar AS host_avatar 
    FROM matches m 
    JOIN users u ON u.id = m.player1_id 
    WHERE m.status = 'waiting' AND m.is_ai_match = 0 AND m.player1_id != ?
    ORDER BY m.created_at DESC
");
$openMatches->execute([$user['id']]);
$waitingList = $openMatches->fetchAll();

$activeStmt = $pdo->prepare("
    SELECT * FROM matches 
    WHERE (player1_id = ? OR player2_id = ?) AND status IN ('waiting','mulligan','active') 
    ORDER BY id DESC LIMIT 1
");
$activeStmt->execute([$user['id'], $user['id']]);
$activeMatch = $activeStmt->fetch();

include 'includes/header.php';
?>
<div class="page-header">
    <h1><i class="fa-solid fa-swords"></i> Battle Arena Lobby</h1>
    <p>Challenge intelligent AI Commanders or duel live against other online players!</p>
</div>

<?php if (!$isDeckValid): ?>
    <div class="alert alert-danger">
        Your active deck (Slot #<?= $activeSlot ?>) has <strong><?= $deckCount ?>/30</strong> cards<?php if (!empty($deckViolations)): ?> and exceeds copy limits: <strong><?= htmlspecialchars(implode(', ', $deckViolations)) ?></strong><?php endif; ?>.
        You need a valid <strong>30-card deck</strong> (max Basic 5, Bronze 4, Silver 3, Gold 2, Diamond 1) in your <a href="deck.php?slot=<?= $activeSlot ?>" style="color:#fff;text-decoration:underline;">Deck Builder</a> to play!
    </div>
<?php endif; ?>

<?php if ($activeMatch): ?>
    <div class="glass-panel active-match-banner">
        <div>
            <h3><i class="fa-solid fa-fire-flame-curved"></i> You have an active match (#<?= $activeMatch['id'] ?>)!</h3>
            <p>Status: <strong><?= strtoupper($activeMatch['status']) ?></strong> | Turn: <?= $activeMatch['turn_number'] ?></p>
        </div>
        <div style="display:flex; gap:10px;">
            <a href="game.php?match_id=<?= $activeMatch['id'] ?>" class="btn btn-gold"><i class="fa-solid fa-play"></i> Rejoin Match</a>
            <form action="api/game_engine.php" method="POST">
                <input type="hidden" name="action" value="forfeit">
                <input type="hidden" name="match_id" value="<?= $activeMatch['id'] ?>">
                <button type="submit" class="btn btn-danger">Abandon</button>
            </form>
        </div>
    </div>
<?php endif; ?>

<div class="lobby-grid">
    <div class="glass-panel">
        <h2><i class="fa-solid fa-robot"></i> Offline Mode — Challenge AI Commanders</h2>
        <p class="sub-muted">Each AI Commander wields a custom-built deck matching their rank. Earn Gold for victories!</p>
        <div class="ai-list">
            <?php
            $aiDesc = [
                'easy' => ['label' => 'Easy (Basic Deck)', 'reward' => '50 Gold', 'desc' => 'Uses Basic cards with simple tactics. Great for warmups.'],
                'medium' => ['label' => 'Medium (Bronze/Silver)', 'reward' => '100 Gold', 'desc' => 'Balanced synergy deck with buff & debuff abilities.'],
                'hard' => ['label' => 'Hard (Silver/Gold)', 'reward' => '180 Gold', 'desc' => 'Aggressive tactical deck with Terrain Shift cards.'],
                'boss' => ['label' => 'Boss (Gold/Diamond)', 'reward' => '300 Gold', 'desc' => 'Deadly legendary deck packed with Diamond titans & terrains!']
            ];
            foreach ($aiBots as $bot):
                $info = $aiDesc[$bot['ai_difficulty']] ?? $aiDesc['easy'];
            ?>
            <div class="ai-card diff-<?= $bot['ai_difficulty'] ?>">
                <img src="<?= htmlspecialchars($bot['avatar']) ?>" alt="AI">
                <div class="ai-info">
                    <div class="ai-top">
                        <h4><?= htmlspecialchars($bot['username']) ?></h4>
                        <span class="reward-tag"><i class="fa-solid fa-coins"></i> +<?= $info['reward'] ?></span>
                    </div>
                    <span class="diff-pill"><?= $info['label'] ?></span>
                    <p><?= $info['desc'] ?></p>
                </div>
                <form action="api/game_engine.php" method="POST">
                    <input type="hidden" name="action" value="create_ai">
                    <input type="hidden" name="ai_id" value="<?= $bot['id'] ?>">
                    <button type="submit" class="btn btn-primary" <?= !$isDeckValid ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-bolt"></i> Fight
                    </button>
                </form>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="glass-panel">
        <h2><i class="fa-solid fa-globe"></i> Online Multiplayer — Live PvP</h2>
        <p class="sub-muted">Simultaneous 60-second turns! Host a match or join an open challenger.</p>
        
        <form action="api/game_engine.php" method="POST" style="margin-bottom: 20px;">
            <input type="hidden" name="action" value="create_pvp">
            <button type="submit" class="btn btn-gold btn-block" <?= !$isDeckValid ? 'disabled' : '' ?>>
                <i class="fa-solid fa-plus-circle"></i> Create Public PvP Match (Win +200 Gold)
            </button>
        </form>

        <h3>Open Challengers (<?= count($waitingList) ?>)</h3>
        <?php if (empty($waitingList)): ?>
            <div class="empty-box">
                <i class="fa-solid fa-hourglass-half"></i>
                <p>No open PvP rooms right now. Create a room or open a second browser tab with another account to test PvP locally!</p>
            </div>
        <?php else: ?>
            <div class="pvp-list">
                <?php foreach ($waitingList as $m): ?>
                <div class="pvp-row">
                    <div class="pvp-host">
                        <img src="<?= htmlspecialchars($m['host_avatar']) ?>" alt="Host">
                        <div>
                            <strong><?= htmlspecialchars($m['host_name']) ?></strong>
                            <small>Match #<?= $m['id'] ?> • Waiting for opponent</small>
                        </div>
                    </div>
                    <form action="api/game_engine.php" method="POST">
                        <input type="hidden" name="action" value="join_pvp">
                        <input type="hidden" name="match_id" value="<?= $m['id'] ?>">
                        <button type="submit" class="btn btn-primary" <?= !$isDeckValid ? 'disabled' : '' ?>>Join Duel</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php include 'includes/footer.php'; ?>