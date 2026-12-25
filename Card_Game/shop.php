<?php
require_once 'includes/db.php';
require_once 'includes/functions.php';
requireLogin();

$user = getCurrentUser($pdo);
$userId = (int)$user['id'];

$rarityLimits = [
    'basic'   => 5,
    'bronze'  => 4,
    'silver'  => 3,
    'gold'    => 2,
    'diamond' => 1
];

$rarityRefunds = [
    'basic'   => 30,
    'bronze'  => 50,
    'silver'  => 100,
    'gold'    => 300,
    'diamond' => 500
];

function getMaxCopiesForRarity(string $rarity, array $limits): int {
    $key = strtolower(trim($rarity));
    return $limits[$key] ?? 4;
}

function getRefundForRarity(string $rarity, array $refunds): int {
    $key = strtolower(trim($rarity));
    return $refunds[$key] ?? 50;
}

$chests = [
    'basic' => [
        'name' => 'Basic Treasure Chest',
        'price' => 200,
        'icon' => 'fa-box-open',
        'color' => '#94a3b8',
        'desc' => '3 Cards per chest: 50% Basic, 50% Bronze. Only Basic and Bronze cards can drop.',
        'weights' => ['basic' => 50, 'bronze' => 50]
    ],
    'silver' => [
        'name' => 'Silver Treasure Chest',
        'price' => 600,
        'icon' => 'fa-shield-halved',
        'color' => '#38bdf8',
        'desc' => '3 Cards per chest: 50% Bronze, 50% Silver. Only Bronze and Silver cards can drop.',
        'weights' => ['bronze' => 50, 'silver' => 50]
    ],
    'gold' => [
        'name' => 'Gold Treasure Chest',
        'price' => 1500,
        'icon' => 'fa-crown',
        'color' => '#fbbf24',
        'desc' => '3 Cards per chest: 90% Gold, 10% Diamond. Only Gold and Diamond cards can drop.',
        'weights' => ['gold' => 90, 'diamond' => 10]
    ],
    'diamond' => [
        'name' => 'Diamond Treasure Chest',
        'price' => 3000,
        'icon' => 'fa-gem',
        'color' => '#c084fc',
        'desc' => '3 Cards per chest: 100% Diamond. Guaranteed Diamond cards only!',
        'weights' => ['diamond' => 100]
    ]
];

function rollWeightedRarity(array $weights): string {
    $total = array_sum($weights);
    $rand = random_int(1, max(1, $total));
    $acc = 0;
    foreach ($weights as $rarity => $w) {
        $acc += $w;
        if ($rand <= $acc) {
            return $rarity;
        }
    }
    return array_key_first($weights);
}

$openedRewards = null;
$totalRefundGold = 0;
$openedChestName = '';
$openedChestKey = 'basic';
$shopError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'buy_chest') {
    $chestKey = $_POST['chest_type'] ?? '';

    if (!isset($chests[$chestKey])) {
        $shopError = 'Invalid treasure chest selected.';
    } else {
        $chest = $chests[$chestKey];
        $cost = (int)$chest['price'];

        $pdo->beginTransaction();
        try {
            $uStmt = $pdo->prepare("SELECT gold FROM users WHERE id = ? FOR UPDATE");
            $uStmt->execute([$userId]);
            $currentGold = (int)$uStmt->fetchColumn();

            if ($currentGold < $cost) {
                $pdo->rollBack();
                $shopError = "Not enough Gold! You need {$cost} Gold to open the {$chest['name']}.";
            } else {
                $allCards = $pdo->query("SELECT * FROM cards ORDER BY id ASC")->fetchAll();
                $cardsByRarity = [];
                $cardMaxCapMap = [];
                foreach ($allCards as $c) {
                    $rKey = strtolower(trim((string)($c['rarity'] ?? '')));
                    $cardMaxCapMap[(int)$c['id']] = getMaxCopiesForRarity($rKey, $rarityLimits);
                    if ($rKey !== '') {
                        $cardsByRarity[$rKey][] = $c;
                    }
                }

                $allowedRarities = array_keys($chest['weights']);
                $missingRarity = null;
                foreach ($allowedRarities as $rKey) {
                    if (empty($cardsByRarity[$rKey])) {
                        $missingRarity = $rKey;
                        break;
                    }
                }

                if ($missingRarity !== null) {
                    $pdo->rollBack();
                    $shopError = "No cards found in database for rarity '{$missingRarity}' required by {$chest['name']}.";
                } else {
                    $pdo->prepare("UPDATE users SET gold = gold - ? WHERE id = ?")->execute([$cost, $userId]);

                    $ownedStmt = $pdo->prepare("SELECT card_id, quantity FROM user_cards WHERE user_id = ? FOR UPDATE");
                    $ownedStmt->execute([$userId]);
                    $ownedMap = [];
                    foreach ($ownedStmt->fetchAll() as $row) {
                        $rowCid = (int)$row['card_id'];
                        $cap = $cardMaxCapMap[$rowCid] ?? 5;
                        $ownedMap[$rowCid] = min($cap, (int)$row['quantity']);
                    }

                    $rewards = [];
                    $refundSum = 0;

                    for ($i = 0; $i < 3; $i++) {
                        $targetRarity = rollWeightedRarity($chest['weights']);
                        $pool = $cardsByRarity[$targetRarity];
                        $chosen = $pool[array_rand($pool)];

                        $cid = (int)$chosen['id'];
                        $cardRarity = (string)($chosen['rarity'] ?? 'basic');
                        $maxCapForCard = getMaxCopiesForRarity($cardRarity, $rarityLimits);
                        $prevQty = $ownedMap[$cid] ?? 0;
                        $cardRefundValue = getRefundForRarity($cardRarity, $rarityRefunds);
                        $atMaxCap = $prevQty >= $maxCapForCard;
                        $newQty = $atMaxCap ? $maxCapForCard : ($prevQty + 1);

                        if (!$atMaxCap) {
                            $pdo->prepare("
                                INSERT INTO user_cards (user_id, card_id, quantity)
                                VALUES (?, ?, 1)
                                ON DUPLICATE KEY UPDATE quantity = LEAST(?, quantity + 1)
                            ")->execute([$userId, $cid, $maxCapForCard]);
                        }

                        $ownedMap[$cid] = $newQty;

                        // Refund se izplača takoj, ko dosežeš zgornjo mejo redkosti (Basic 5 -> 30g, Bronze 4 -> 50g, Silver 3 -> 100g, Gold 2 -> 300g, Diamond 1 -> 500g)
                        $isDuplicate = ($prevQty >= 1) || $atMaxCap;
                        $refund = $atMaxCap ? $cardRefundValue : 0;
                        $refundSum += $refund;

                        $rewards[] = [
                            'card' => $chosen,
                            'is_duplicate' => $isDuplicate,
                            'at_max_cap' => $atMaxCap,
                            'refund' => $refund,
                            'value_gold' => $cardRefundValue,
                            'new_qty' => $newQty,
                            'max_qty' => $maxCapForCard
                        ];
                    }

                    if ($refundSum > 0) {
                        $pdo->prepare("UPDATE users SET gold = gold + ? WHERE id = ?")->execute([$refundSum, $userId]);
                    }

                    $pdo->commit();

                    $openedRewards = $rewards;
                    $totalRefundGold = $refundSum;
                    $openedChestName = $chest['name'];
                    $openedChestKey = $chestKey;
                    $user = getCurrentUser($pdo);
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $shopError = 'Error opening chest: ' . $e->getMessage();
        }
    }
}

$allCatalogCards = $pdo->query("
    SELECT * FROM cards
    ORDER BY cost ASC, id ASC
")->fetchAll();

$catalogCapMap = [];
foreach ($allCatalogCards as $catCard) {
    $catalogCapMap[(int)$catCard['id']] = getMaxCopiesForRarity((string)($catCard['rarity'] ?? 'basic'), $rarityLimits);
}

$userOwnedStmt = $pdo->prepare("SELECT card_id, quantity FROM user_cards WHERE user_id = ?");
$userOwnedStmt->execute([$userId]);
$userOwnedMap = [];
foreach ($userOwnedStmt->fetchAll() as $r) {
    $rCid = (int)$r['card_id'];
    $cap = $catalogCapMap[$rCid] ?? 5;
    $userOwnedMap[$rCid] = min($cap, (int)$r['quantity']);
}

include 'includes/header.php';
?>
<style>
    .shop-wrap {
        max-width: 1460px;
        margin: 24px auto;
        padding: 0 20px 56px;
    }

    .shop-page-title-bar {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 14px;
        background: rgba(18, 24, 41, 0.92);
        border: 1px solid var(--border-subtle);
        border-radius: 16px;
        padding: 16px 22px;
        margin-bottom: 20px;
    }

    .shop-page-title {
        margin: 0;
        font-family: 'Cinzel', serif;
        font-size: 1.55rem;
        color: #f8fafc;
    }

    .shop-page-subtitle {
        margin: 4px 0 0;
        color: var(--text-muted);
        font-size: 0.88rem;
    }

    .chests-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
        gap: 20px;
        margin-bottom: 34px;
    }

    .chest-card {
        background: linear-gradient(180deg, rgba(22, 30, 52, 0.95), rgba(12, 17, 30, 0.98));
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 18px;
        padding: 20px;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 14px;
        box-shadow: 0 14px 30px rgba(0, 0, 0, 0.45);
        transition: transform 0.2s ease, border-color 0.2s ease;
    }

    .chest-card:hover {
        transform: translateY(-3px);
        border-color: rgba(251, 191, 36, 0.4);
    }

    .chest-icon-circle {
        width: 62px;
        height: 62px;
        border-radius: 16px;
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.16);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.75rem;
    }

    .chest-title {
        margin: 0;
        font-family: 'Cinzel', serif;
        font-size: 1.15rem;
    }

    .chest-desc {
        margin: 0;
        font-size: 0.84rem;
        color: #cbd5e1;
        line-height: 1.45;
    }

    .chest-rates-list {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    }

    .rate-chip {
        font-size: 0.72rem;
        font-weight: 800;
        padding: 3px 8px;
        border-radius: 6px;
        background: rgba(255, 255, 255, 0.07);
        color: #e2e8f0;
    }

    .btn-buy-chest {
        width: 100%;
        padding: 11px 16px;
        border-radius: 12px;
        border: none;
        background: linear-gradient(135deg, #f59e0b, #d97706);
        color: #090d16;
        font-weight: 900;
        font-size: 0.92rem;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
    }

    .btn-buy-chest:disabled {
        opacity: 0.45;
        cursor: not-allowed;
    }

    .rewards-overlay {
        position: fixed;
        inset: 0;
        padding: 5vh 5vw;
        background: radial-gradient(circle at center, rgba(28, 37, 68, 0.92), rgba(4, 7, 15, 0.96));
        backdrop-filter: blur(8px);
        display: flex;
        align-items: center;
        justify-content: center;
        z-index: 260;
        overflow-y: auto;
    }

    .rewards-modal {
        position: relative;
        background: linear-gradient(165deg, rgba(20, 29, 52, 0.98), rgba(11, 16, 30, 0.99));
        border: 1px solid rgba(251, 191, 36, 0.55);
        border-radius: 20px;
        padding: 16px 20px;
        width: 100%;
        max-width: 740px;
        max-height: 90vh;
        overflow-y: auto;
        text-align: center;
        box-shadow: 0 28px 75px rgba(0, 0, 0, 0.9), 0 0 40px rgba(251, 191, 36, 0.16);
        animation: modalPopIn 0.35s cubic-bezier(0.22, 1, 0.36, 1);
    }

    @keyframes modalPopIn {
        from { opacity: 0; transform: scale(0.92) translateY(14px); }
        to { opacity: 1; transform: scale(1) translateY(0); }
    }

    .chest-anim-stage {
        position: relative;
        height: 68px;
        display: flex;
        align-items: center;
        justify-content: center;
        margin: 0 auto 4px;
    }

    .chest-aura-ring {
        position: absolute;
        width: 62px;
        height: 62px;
        border-radius: 50%;
        border: 2px solid rgba(251, 191, 36, 0.7);
        box-shadow: 0 0 28px rgba(251, 191, 36, 0.65), inset 0 0 18px rgba(251, 191, 36, 0.35);
        animation: chestAuraPulse 1.4s ease-out forwards;
        pointer-events: none;
    }

    @keyframes chestAuraPulse {
        0% { transform: scale(0.55); opacity: 0; }
        45% { transform: scale(1.25); opacity: 1; }
        100% { transform: scale(1.65); opacity: 0; }
    }

    .chest-anim-emblem {
        position: relative;
        z-index: 2;
        width: 52px;
        height: 52px;
        border-radius: 15px;
        background: radial-gradient(circle at 30% 25%, rgba(254, 240, 138, 0.42), rgba(245, 158, 11, 0.16) 55%, rgba(15, 23, 42, 0.95));
        border: 2px solid rgba(251, 191, 36, 0.85);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.5rem;
        color: #fde68a;
        box-shadow: 0 0 24px rgba(251, 191, 36, 0.45);
        animation: chestUnlockSequence 1.1s cubic-bezier(0.22, 1, 0.36, 1) forwards;
    }

    @keyframes chestUnlockSequence {
        0% { transform: scale(0.7) rotate(0deg); filter: brightness(0.9); }
        18% { transform: scale(1.06) rotate(-11deg); filter: brightness(1.2); }
        36% { transform: scale(1.1) rotate(11deg); filter: brightness(1.4); }
        54% { transform: scale(1.15) rotate(-8deg); filter: brightness(1.65); }
        76% { transform: scale(1.26) rotate(0deg) translateY(-3px); filter: brightness(2); box-shadow: 0 0 55px rgba(251, 191, 36, 0.95); }
        100% { transform: scale(1) rotate(0deg) translateY(0); filter: brightness(1.15); box-shadow: 0 0 24px rgba(251, 191, 36, 0.45); }
    }

    .rewards-cards-row {
        display: grid;
        grid-template-columns: repeat(3, minmax(140px, 1fr));
        gap: 12px;
        margin: 10px 0 14px;
        align-items: center;
    }

    .reward-slot {
        position: relative;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 14px;
        padding: 8px;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 6px;
        cursor: pointer;
        transition: transform 0.22s ease, box-shadow 0.25s ease, border-color 0.25s ease;
    }

    .reward-slot:not(.revealed) {
        border-color: rgba(251, 191, 36, 0.35);
        background: linear-gradient(155deg, rgba(30, 41, 72, 0.9), rgba(13, 19, 36, 0.96));
    }

    .reward-slot:not(.revealed):hover {
        transform: translateY(-2px);
        border-color: rgba(251, 191, 36, 0.75);
        box-shadow: 0 8px 20px rgba(251, 191, 36, 0.2);
    }

    .reward-slot:not(.revealed) .tcg-card,
    .reward-slot:not(.revealed) .reward-tag {
        display: none;
    }

    .card-cover-box {
        width: 100%;
        height: 256px;
        zoom: 0.8;
        border-radius: 14px;
        background:
            radial-gradient(circle at 50% 35%, rgba(251, 191, 36, 0.22), transparent 65%),
            repeating-linear-gradient(45deg, rgba(255,255,255,0.02) 0px, rgba(255,255,255,0.02) 8px, transparent 8px, transparent 16px);
        border: 1px dashed rgba(251, 191, 36, 0.45);
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 10px;
        color: #fde68a;
        padding: 12px;
        box-sizing: border-box;
    }

    .card-cover-box i {
        font-size: 2rem;
        animation: coverFloat 1.8s ease-in-out infinite;
    }

    @keyframes coverFloat {
        0%, 100% { transform: translateY(0) scale(1); }
        50% { transform: translateY(-5px) scale(1.08); }
    }

    .reward-slot.revealed .card-cover-box {
        display: none;
    }

    .reward-slot .tcg-card {
        width: 100%;
        min-width: 0;
        zoom: 0.8;
    }

    .reward-slot.revealed .tcg-card {
        animation: cardRevealPop 0.42s cubic-bezier(0.18, 0.89, 0.32, 1.18) forwards;
    }

    @keyframes cardRevealPop {
        0% { opacity: 0; transform: scale(0.75); filter: brightness(2); }
        70% { opacity: 1; transform: scale(1.03); filter: brightness(1.2); }
        100% { opacity: 1; transform: scale(1); filter: brightness(1); }
    }

    .reward-slot.revealed.rarity-glow-gold {
        border-color: rgba(251, 191, 36, 0.7);
        box-shadow: 0 0 22px rgba(251, 191, 36, 0.26);
    }

    .reward-slot.revealed.rarity-glow-diamond {
        border-color: rgba(192, 132, 252, 0.8);
        box-shadow: 0 0 26px rgba(192, 132, 252, 0.35);
    }

    /* Prečrtana karta ko dosežeš omejitev kopij za njeno redkost in dobiš refund */
    .reward-slot.revealed.is-refunded-struck .tcg-card {
        position: relative;
        opacity: 0.72;
        filter: grayscale(0.45);
    }

    .reward-slot.revealed.is-refunded-struck .tcg-card::after {
        content: "";
        position: absolute;
        inset: 0;
        background: linear-gradient(
            to top right,
            transparent calc(50% - 2.5px),
            rgba(239, 68, 68, 0.95) calc(50% - 2.5px),
            rgba(239, 68, 68, 0.95) calc(50% + 2.5px),
            transparent calc(50% + 2.5px)
        );
        border-radius: inherit;
        pointer-events: none;
        z-index: 12;
    }

    .reward-tag {
        font-size: 0.7rem;
        font-weight: 800;
        padding: 3px 9px;
        border-radius: 999px;
        line-height: 1.25;
    }
    .reward-tag.new {
        background: rgba(16, 185, 129, 0.2);
        color: #34d399;
        border: 1px solid rgba(16, 185, 129, 0.45);
    }
    .reward-tag.dup {
        background: rgba(239, 68, 68, 0.2);
        color: #fca5a5;
        border: 1px solid rgba(248, 113, 113, 0.5);
    }

    .catalog-filter-panel {
        background: rgba(15, 21, 36, 0.92);
        border: 1px solid var(--border-subtle);
        border-radius: 16px;
        padding: 14px 16px;
        margin-bottom: 18px;
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    .filter-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 8px;
    }

    .filter-label {
        font-size: 0.75rem;
        font-weight: 800;
        text-transform: uppercase;
        color: var(--text-muted);
        min-width: 58px;
    }

    .filter-btn {
        padding: 6px 12px;
        border-radius: 999px;
        border: 1px solid rgba(255, 255, 255, 0.14);
        background: rgba(255, 255, 255, 0.05);
        color: var(--text-main);
        font-weight: 800;
        font-size: 0.78rem;
        cursor: pointer;
    }

    .filter-btn.active {
        background: #2563eb;
        border-color: #60a5fa;
        color: #fff;
    }

    .shop-search-input,
    .shop-sort-select {
        background: rgba(10, 14, 24, 0.85);
        border: 1px solid rgba(255, 255, 255, 0.16);
        color: var(--text-main);
        border-radius: 9px;
        padding: 7px 12px;
        font-size: 0.83rem;
        font-weight: 600;
    }

    .shop-search-input {
        flex: 1;
        min-width: 190px;
    }

    .catalog-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(210px, 1fr));
        gap: 16px;
    }

    .catalog-card-box {
        background: rgba(15, 21, 36, 0.85);
        border: 1px solid var(--border-subtle);
        border-radius: 16px;
        padding: 12px;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 10px;
        cursor: pointer;
    }

    .catalog-card-box .tcg-card {
        width: 100%;
        min-width: 0;
    }

    .catalog-meta-footer {
        width: 100%;
        display: flex;
        justify-content: space-between;
        align-items: center;
        font-size: 0.78rem;
        color: #cbd5e1;
        font-weight: 700;
        padding-top: 2px;
    }

    .shop-alert-err {
        background: rgba(239, 68, 68, 0.18);
        border: 1px solid rgba(248, 113, 113, 0.5);
        color: #fecaca;
        padding: 12px 16px;
        border-radius: 12px;
        margin-bottom: 18px;
        font-weight: 700;
    }

    .inspect-backdrop {
        position: fixed;
        inset: 0;
        background: rgba(5, 8, 16, 0.82);
        backdrop-filter: blur(4px);
        display: none;
        align-items: center;
        justify-content: center;
        z-index: 280;
        padding: 16px;
    }

    .inspect-backdrop.visible {
        display: flex;
    }

    .inspect-modal {
        background: #131b2e;
        border: 1px solid rgba(255, 255, 255, 0.18);
        border-radius: 18px;
        padding: 20px 24px;
        max-width: 560px;
        width: 100%;
        display: flex;
        flex-direction: column;
        gap: 14px;
    }

    .inspect-body {
        display: flex;
        gap: 20px;
        align-items: center;
        flex-wrap: wrap;
    }

    .inspect-body .tcg-card {
        width: 210px;
        min-width: 210px;
        transform: none !important;
    }

    @media (max-width: 720px) {
        .rewards-cards-row {
            grid-template-columns: 1fr;
        }
    }
</style>

<div class="shop-wrap">
    <div class="shop-page-title-bar">
        <div>
            <h1 class="shop-page-title">
                <i class="fa-solid fa-store"></i> AetherClash Chest Shop
            </h1>
            <p class="shop-page-subtitle">
                Open treasure chests to grow your collection (max copies &amp; refund: Basic 5/30g, Bronze 4/50g, Silver 3/100g, Gold 2/300g, Diamond 1/500g).
            </p>
        </div>
    </div>

    <?php if ($shopError !== ''): ?>
        <div class="shop-alert-err">
            <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($shopError) ?>
        </div>
    <?php endif; ?>

    <!-- 4 Treasure Chests -->
    <div class="chests-grid">
        <?php foreach ($chests as $key => $ch):
            $canAfford = (int)$user['gold'] >= (int)$ch['price'];
        ?>
        <div class="chest-card">
            <div style="display:flex; align-items:center; gap:14px;">
                <div class="chest-icon-circle" style="color:<?= htmlspecialchars($ch['color']) ?>;">
                    <i class="fa-solid <?= htmlspecialchars($ch['icon']) ?>"></i>
                </div>
                <div>
                    <h3 class="chest-title" style="color:<?= htmlspecialchars($ch['color']) ?>;">
                        <?= htmlspecialchars($ch['name']) ?>
                    </h3>
                    <span style="font-size:0.78rem; color:var(--text-muted); font-weight:700;">3 Cards per Chest</span>
                </div>
            </div>

            <p class="chest-desc"><?= htmlspecialchars($ch['desc']) ?></p>

            <div class="chest-rates-list">
                <?php foreach ($ch['weights'] as $rName => $pct): ?>
                    <span class="rate-chip"><?= strtoupper($rName) ?>: <?= $pct ?>%</span>
                <?php endforeach; ?>
            </div>

            <form method="POST" action="shop.php" style="margin:0;" onsubmit="playChestOpenSound();">
                <input type="hidden" name="action" value="buy_chest">
                <input type="hidden" name="chest_type" value="<?= htmlspecialchars($key) ?>">
                <button type="submit" class="btn-buy-chest" <?= $canAfford ? '' : 'disabled' ?>>
                    <i class="fa-solid fa-key"></i> Open Chest — <?= number_format((int)$ch['price']) ?> Gold
                </button>
            </form>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Card Compendium Filters -->
    <div class="catalog-filter-panel">
        <div class="filter-row">
            <h2 style="margin:0; font-size:1.2rem; margin-right:auto;">
                <i class="fa-solid fa-book-open"></i> Complete Card Compendium (Preview Only)
            </h2>
            <input type="text"
                   id="shopSearchInput"
                   class="shop-search-input"
                   placeholder="Search card name or ability..."
                   oninput="applyShopFilters()">
            <select id="shopSortSelect" class="shop-sort-select" onchange="applyShopFilters()">
                <option value="cost_asc" selected>Sort: Cost (Low → High)</option>
                <option value="atk_asc">Sort: ATK (Low → High)</option>
                <option value="hp_asc">Sort: HP (Low → High)</option>
                <option value="def_asc">Sort: DEF (Low → High)</option>
            </select>
            <button type="button" class="filter-btn" onclick="resetShopFilters()">
                <i class="fa-solid fa-rotate-left"></i> Reset
            </button>
        </div>

        <div class="filter-row">
            <span class="filter-label">Rarity:</span>
            <button type="button" class="filter-btn active" data-shop-rarity="all" onclick="setShopRarity('all', this)">All (<?= count($allCatalogCards) ?>)</button>
            <button type="button" class="filter-btn" data-shop-rarity="basic" onclick="setShopRarity('basic', this)">Basic (max 5)</button>
            <button type="button" class="filter-btn" data-shop-rarity="bronze" onclick="setShopRarity('bronze', this)">Bronze (max 4)</button>
            <button type="button" class="filter-btn" data-shop-rarity="silver" onclick="setShopRarity('silver', this)">Silver (max 3)</button>
            <button type="button" class="filter-btn" data-shop-rarity="gold" onclick="setShopRarity('gold', this)">Gold (max 2)</button>
            <button type="button" class="filter-btn" data-shop-rarity="diamond" onclick="setShopRarity('diamond', this)">Diamond (max 1)</button>
        </div>

        <div class="filter-row">
            <span class="filter-label">Type:</span>
            <button type="button" class="filter-btn active" data-shop-type="all" onclick="setShopType('all', this)">All</button>
            <button type="button" class="filter-btn" data-shop-type="fire" onclick="setShopType('fire', this)">Fire</button>
            <button type="button" class="filter-btn" data-shop-type="water" onclick="setShopType('water', this)">Water</button>
            <button type="button" class="filter-btn" data-shop-type="space" onclick="setShopType('space', this)">Space</button>
            <button type="button" class="filter-btn" data-shop-type="nature" onclick="setShopType('nature', this)">Nature</button>
            <button type="button" class="filter-btn" data-shop-type="mech" onclick="setShopType('mech', this)">Mech</button>
            <button type="button" class="filter-btn" data-shop-type="medieval" onclick="setShopType('medieval', this)">Medieval</button>
        </div>

        <div class="filter-row">
            <span class="filter-label">Cost:</span>
            <button type="button" class="filter-btn active" data-shop-cost="all" onclick="setShopCost('all', this)">All</button>
            <?php for ($costVal = 1; $costVal <= 10; $costVal++): ?>
                <button type="button" class="filter-btn" data-shop-cost="<?= $costVal ?>" onclick="setShopCost('<?= $costVal ?>', this)"><?= $costVal ?></button>
            <?php endfor; ?>
        </div>
    </div>

    <div class="catalog-grid" id="catalogGrid">
        <?php foreach ($allCatalogCards as $idx => $c):
            $cid = (int)$c['id'];
            $maxCardCap = $catalogCapMap[$cid] ?? 5;
            $ownedQty = $userOwnedMap[$cid] ?? 0;
            $valGold = getRefundForRarity((string)($c['rarity'] ?? 'basic'), $rarityRefunds);
            $effectiveRefund = ($ownedQty >= $maxCardCap) ? $valGold : 0;
            $abBadge = (!empty($c['ability_type']) && $c['ability_type'] !== 'none')
                ? '<span class="ab-active"><i class="fa-solid fa-sparkles"></i> ' . htmlspecialchars($c['ability_name']) . '</span>'
                : '<span class="ab-none"><i class="fa-solid fa-ban"></i> No Ability</span>';

            $searchHay = strtolower($c['name'] . ' ' . ($c['ability_name'] ?? '') . ' ' . ($c['ability_desc'] ?? '') . ' ' . $c['type'] . ' ' . $c['rarity']);

            $cJson = htmlspecialchars(json_encode([
                'id' => $cid,
                'name' => $c['name'],
                'type' => $c['type'],
                'rarity' => $c['rarity'],
                'cost' => (int)$c['cost'],
                'health' => (int)$c['health'],
                'attack' => (int)$c['attack'],
                'defence' => (int)$c['defence'],
                'ability_type' => $c['ability_type'] ?? 'none',
                'ability_name' => $c['ability_name'] ?? 'None',
                'ability_desc' => $c['ability_desc'] ?? '',
                'image_url' => $c['image_url'],
                'owned_qty' => $ownedQty,
                'max_qty' => $maxCardCap,
                'value_gold' => $valGold,
                'refund_gold' => $valGold
            ]), ENT_QUOTES, 'UTF-8');
        ?>
        <div class="catalog-card-box"
             data-order="<?= $idx ?>"
             data-name="<?= htmlspecialchars(strtolower($c['name'])) ?>"
             data-search="<?= htmlspecialchars($searchHay) ?>"
             data-rarity="<?= htmlspecialchars($c['rarity']) ?>"
             data-type="<?= htmlspecialchars($c['type']) ?>"
             data-cost="<?= (int)$c['cost'] ?>"
             data-atk="<?= (int)$c['attack'] ?>"
             data-hp="<?= (int)$c['health'] ?>"
             data-def="<?= (int)$c['defence'] ?>"
             data-card='<?= $cJson ?>'
             onclick="openCatalogInspect(this)">
            <div class="tcg-card type-<?= htmlspecialchars($c['type']) ?> rarity-<?= htmlspecialchars($c['rarity']) ?>">
                <div class="card-cost-gem"><?= (int)$c['cost'] ?></div>
                <div class="card-rarity-pill"><?= htmlspecialchars($c['rarity']) ?></div>
                <div class="card-header">
                    <span class="card-title"><?= htmlspecialchars($c['name']) ?></span>
                </div>
                <div class="card-art-frame">
                    <img src="<?= htmlspecialchars($c['image_url']) ?>" alt="<?= htmlspecialchars($c['name']) ?>" loading="lazy">
                    <span class="card-type-badge"><?= htmlspecialchars($c['type']) ?></span>
                </div>
                <div class="card-stats-grid">
                    <div class="stat-box stat-hp"><i class="fa-solid fa-heart"></i> <span><?= (int)$c['health'] ?></span></div>
                    <div class="stat-box stat-atk"><i class="fa-solid fa-khanda"></i> <span><?= (int)$c['attack'] ?></span></div>
                    <div class="stat-box stat-def"><i class="fa-solid fa-shield-halved"></i> <span><?= (int)$c['defence'] ?></span></div>
                </div>
                <div class="card-ability-box"><?= $abBadge ?></div>
            </div>

            <div class="catalog-meta-footer">
                <span>Owned: <strong><?= $ownedQty ?>/<?= $maxCardCap ?></strong></span>
                <span style="color:#fde68a;"><i class="fa-solid fa-coins"></i> Refund: +<?= $valGold ?>g</span>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- Opened Chest Rewards Modal -->
<?php if ($openedRewards !== null): ?>
<div class="rewards-overlay" id="rewardsOverlay">
    <div class="rewards-modal">
        <div class="chest-anim-stage">
            <div class="chest-aura-ring"></div>
            <div class="chest-anim-emblem">
                <i class="fa-solid <?= htmlspecialchars($chests[$openedChestKey]['icon'] ?? 'fa-box-open') ?>"></i>
            </div>
        </div>

        <h2 style="margin:0; font-family:'Cinzel',serif; color:#fbbf24; font-size:1.3rem;">
            <i class="fa-solid fa-sparkles"></i> <?= htmlspecialchars($openedChestName) ?> Unlocked!
        </h2>

        <p style="margin:4px 0 0; color:#cbd5e1; font-size:0.82rem; font-weight:700;">
            Click each card to reveal it.
            <?php if ($totalRefundGold > 0): ?>
                <span style="color:#fde68a;"> &bull; Max Copy Refund: +<?= number_format($totalRefundGold) ?> Gold</span>
            <?php endif; ?>
        </p>

        <div class="rewards-cards-row" id="rewardsCardsRow">
            <?php foreach ($openedRewards as $slotIdx => $rw):
                $rc = $rw['card'];
                $rar = strtolower($rc['rarity'] ?? 'basic');
                $slotMaxQty = (int)($rw['max_qty'] ?? getMaxCopiesForRarity($rar, $rarityLimits));
                $glowClass = ($rar === 'diamond') ? 'rarity-glow-diamond' : (($rar === 'gold') ? 'rarity-glow-gold' : '');
                $refundedStruckClass = ((int)$rw['refund'] > 0) ? 'is-refunded-struck' : '';
                $abBadge = (!empty($rc['ability_type']) && $rc['ability_type'] !== 'none')
                    ? '<span class="ab-active"><i class="fa-solid fa-sparkles"></i> ' . htmlspecialchars($rc['ability_name']) . '</span>'
                    : '<span class="ab-none"><i class="fa-solid fa-ban"></i> No Ability</span>';

                $rwJson = htmlspecialchars(json_encode([
                    'id' => (int)$rc['id'],
                    'name' => $rc['name'],
                    'type' => $rc['type'],
                    'rarity' => $rc['rarity'],
                    'cost' => (int)$rc['cost'],
                    'health' => (int)$rc['health'],
                    'attack' => (int)$rc['attack'],
                    'defence' => (int)$rc['defence'],
                    'ability_type' => $rc['ability_type'] ?? 'none',
                    'ability_name' => $rc['ability_name'] ?? 'None',
                    'ability_desc' => $rc['ability_desc'] ?? '',
                    'image_url' => $rc['image_url'],
                    'owned_qty' => (int)$rw['new_qty'],
                    'max_qty' => $slotMaxQty,
                    'value_gold' => (int)$rw['value_gold'],
                    'refund_gold' => (int)$rw['value_gold']
                ]), ENT_QUOTES, 'UTF-8');
            ?>
            <div class="reward-slot <?= $glowClass ?> <?= $refundedStruckClass ?>"
                 data-slot-index="<?= $slotIdx ?>"
                 data-rarity="<?= htmlspecialchars($rar) ?>"
                 data-card='<?= $rwJson ?>'
                 onclick="handleRewardSlotClick(this, event)">
                <div class="card-cover-box">
                    <i class="fa-solid fa-question"></i>
                    <span style="font-size:0.85rem; font-weight:800; text-transform:uppercase; letter-spacing:0.06em;">Click to Reveal</span>
                </div>

                <div class="tcg-card type-<?= htmlspecialchars($rc['type']) ?> rarity-<?= htmlspecialchars($rc['rarity']) ?>">
                    <div class="card-cost-gem"><?= (int)$rc['cost'] ?></div>
                    <div class="card-rarity-pill"><?= htmlspecialchars($rc['rarity']) ?></div>
                    <div class="card-header">
                        <span class="card-title"><?= htmlspecialchars($rc['name']) ?></span>
                    </div>
                    <div class="card-art-frame">
                        <img src="<?= htmlspecialchars($rc['image_url']) ?>" alt="<?= htmlspecialchars($rc['name']) ?>">
                        <span class="card-type-badge"><?= htmlspecialchars($rc['type']) ?></span>
                    </div>
                    <div class="card-stats-grid">
                        <div class="stat-box stat-hp"><i class="fa-solid fa-heart"></i> <span><?= (int)$rc['health'] ?></span></div>
                        <div class="stat-box stat-atk"><i class="fa-solid fa-khanda"></i> <span><?= (int)$rc['attack'] ?></span></div>
                        <div class="stat-box stat-def"><i class="fa-solid fa-shield-halved"></i> <span><?= (int)$rc['defence'] ?></span></div>
                    </div>
                    <div class="card-ability-box"><?= $abBadge ?></div>
                </div>

                <?php if ((int)$rw['refund'] > 0): ?>
                    <span class="reward-tag dup">
                        Already <?= $slotMaxQty ?>/<?= $slotMaxQty ?> &bull; +<?= (int)$rw['refund'] ?>g Refund
                    </span>
                <?php elseif ($rw['is_duplicate']): ?>
                    <span class="reward-tag new">
                        Card Added (x<?= (int)$rw['new_qty'] ?>/<?= $slotMaxQty ?>) &bull; No Refund
                    </span>
                <?php else: ?>
                    <span class="reward-tag new">
                        NEW! (x<?= (int)$rw['new_qty'] ?>/<?= $slotMaxQty ?>)
                    </span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

        <button type="button" class="btn btn-gold" onclick="document.getElementById('rewardsOverlay').remove();">
            <i class="fa-solid fa-check"></i> Collect Rewards
        </button>
    </div>
</div>
<?php endif; ?>

<!-- Card Details Modal -->
<div class="inspect-backdrop" id="inspectBackdrop" onclick="closeCatalogInspect(event)">
    <div class="inspect-modal" onclick="event.stopPropagation()">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid rgba(255,255,255,0.1); padding-bottom:10px;">
            <span style="font-weight:800; color:#94a3b8;"><i class="fa-solid fa-circle-info"></i> Card Compendium Info</span>
            <button type="button" onclick="closeCatalogInspect()" style="background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.16); color:#fff; border-radius:8px; padding:4px 10px; cursor:pointer;"><i class="fa-solid fa-xmark"></i> Close</button>
        </div>
        <div class="inspect-body">
            <div id="inspectCardContainer"></div>
            <div style="flex:1; min-width:210px; display:flex; flex-direction:column; gap:8px;">
                <h3 id="inspectName" style="margin:0; color:var(--accent-gold); font-size:1.25rem;"></h3>
                <div id="inspectMeta" style="font-size:0.86rem; color:#cbd5e1;"></div>
                <div id="inspectStats" style="display:flex; gap:8px; flex-wrap:wrap;"></div>
                <div style="background:rgba(255,255,255,0.04); border-left:3px solid #60a5fa; border-radius:8px; padding:10px 12px; font-size:0.85rem;">
                    <div id="inspectAbTitle" style="font-weight:800; margin-bottom:4px;"></div>
                    <div id="inspectAbDesc"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
let soundEnabled = true;
let audioCtx = null;

function getAudioContext() {
    if (!soundEnabled) return null;
    if (!audioCtx) {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (Ctx) audioCtx = new Ctx();
    }
    if (audioCtx && audioCtx.state === 'suspended') {
        audioCtx.resume().catch(() => {});
    }
    return audioCtx;
}

function toggleSound() {
    soundEnabled = !soundEnabled;
    document.getElementById('soundLabel').textContent = soundEnabled ? 'Sound: ON' : 'Sound: OFF';
    document.getElementById('soundIcon').className = soundEnabled ? 'fa-solid fa-volume-high' : 'fa-solid fa-volume-xmark';
    if (soundEnabled) playCardClickSound();
}

function playTone(freq, duration, type = 'triangle', delay = 0, gainPeak = 0.12) {
    const ctx = getAudioContext();
    if (!ctx) return;

    const now = ctx.currentTime + delay;
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.type = type;
    osc.frequency.setValueAtTime(freq, now);

    gain.gain.setValueAtTime(0.0001, now);
    gain.gain.exponentialRampToValueAtTime(gainPeak, now + 0.02);
    gain.gain.exponentialRampToValueAtTime(0.0001, now + duration);

    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.start(now);
    osc.stop(now + duration + 0.03);
}

function playChestOpenSound() {
    playTone(196, 0.15, 'sawtooth', 0.0, 0.08);
    playTone(293.66, 0.16, 'triangle', 0.12, 0.11);
    playTone(392, 0.2, 'triangle', 0.24, 0.12);
    playTone(587.33, 0.34, 'sine', 0.36, 0.14);
}

function playCardRevealSound(rarity = 'basic') {
    if (rarity === 'diamond') {
        playTone(784, 0.18, 'sine', 0.0, 0.12);
        playTone(1046.5, 0.22, 'sine', 0.09, 0.13);
        playTone(1318.5, 0.35, 'triangle', 0.18, 0.12);
    } else if (rarity === 'gold') {
        playTone(587.33, 0.16, 'triangle', 0.0, 0.11);
        playTone(880, 0.28, 'sine', 0.1, 0.12);
    } else {
        playTone(523.25, 0.14, 'sine', 0.0, 0.09);
    }
}

function playCardClickSound() {
    playTone(620, 0.09, 'sine', 0.0, 0.08);
}

document.addEventListener('DOMContentLoaded', () => {
    if (document.querySelectorAll('#rewardsCardsRow .reward-slot').length > 0) {
        playChestOpenSound();
    }
    applyShopFilters();
});

function handleRewardSlotClick(slotEl, event) {
    if (!slotEl.classList.contains('revealed')) {
        slotEl.classList.add('revealed');
        playCardRevealSound(slotEl.getAttribute('data-rarity') || 'basic');
        return;
    }
    openCatalogInspect(slotEl);
}

let shopRarity = 'all';
let shopType = 'all';
let shopCost = 'all';

function setShopRarity(rarity, btnEl) {
    shopRarity = rarity;
    document.querySelectorAll('[data-shop-rarity]').forEach(b => b.classList.remove('active'));
    btnEl.classList.add('active');
    applyShopFilters();
}

function setShopType(type, btnEl) {
    shopType = type;
    document.querySelectorAll('[data-shop-type]').forEach(b => b.classList.remove('active'));
    btnEl.classList.add('active');
    applyShopFilters();
}

function setShopCost(cost, btnEl) {
    shopCost = cost;
    document.querySelectorAll('[data-shop-cost]').forEach(b => b.classList.remove('active'));
    btnEl.classList.add('active');
    applyShopFilters();
}

function resetShopFilters() {
    shopRarity = 'all';
    shopType = 'all';
    shopCost = 'all';
    document.getElementById('shopSearchInput').value = '';
    document.getElementById('shopSortSelect').value = 'cost_asc';
    document.querySelectorAll('[data-shop-rarity]').forEach(b => b.classList.toggle('active', b.getAttribute('data-shop-rarity') === 'all'));
    document.querySelectorAll('[data-shop-type]').forEach(b => b.classList.toggle('active', b.getAttribute('data-shop-type') === 'all'));
    document.querySelectorAll('[data-shop-cost]').forEach(b => b.classList.toggle('active', b.getAttribute('data-shop-cost') === 'all'));
    applyShopFilters();
}

function applyShopFilters() {
    const grid = document.getElementById('catalogGrid');
    if (!grid) return;

    const q = (document.getElementById('shopSearchInput')?.value || '').trim().toLowerCase();
    const sortBy = document.getElementById('shopSortSelect')?.value || 'cost_asc';
    const items = Array.from(grid.querySelectorAll('.catalog-card-box'));

    items.forEach(item => {
        const r = item.getAttribute('data-rarity');
        const t = item.getAttribute('data-type');
        const c = item.getAttribute('data-cost');
        const s = item.getAttribute('data-search') || '';
        const matchR = (shopRarity === 'all' || r === shopRarity);
        const matchT = (shopType === 'all' || t === shopType);
        const matchC = (shopCost === 'all' || c === shopCost);
        const matchS = (q === '' || s.includes(q));
        item.style.display = (matchR && matchT && matchC && matchS) ? 'flex' : 'none';
    });

    items.sort((a, b) => {
        if (sortBy === 'atk_asc') return Number(a.dataset.atk) - Number(b.dataset.atk) || Number(a.dataset.order) - Number(b.dataset.order);
        if (sortBy === 'hp_asc') return Number(a.dataset.hp) - Number(b.dataset.hp) || Number(a.dataset.order) - Number(b.dataset.order);
        if (sortBy === 'def_asc') return Number(a.dataset.def) - Number(b.dataset.def) || Number(a.dataset.order) - Number(b.dataset.order);
        return Number(a.dataset.cost) - Number(b.dataset.cost) || Number(a.dataset.order) - Number(b.dataset.order);
    });

    items.forEach(item => grid.appendChild(item));
}

function openCatalogInspect(el) {
    playCardClickSound();
    const card = JSON.parse(el.getAttribute('data-card'));
    const maxQty = card.max_qty || 5;
    const abBadge = (card.ability_type && card.ability_type !== 'none')
        ? `<span class="ab-active"><i class="fa-solid fa-sparkles"></i> ${escapeHtml(card.ability_name)}</span>`
        : `<span class="ab-none"><i class="fa-solid fa-ban"></i> No Ability</span>`;

    document.getElementById('inspectCardContainer').innerHTML = `
        <div class="tcg-card type-${escapeHtml(card.type)} rarity-${escapeHtml(card.rarity)}">
            <div class="card-cost-gem">${card.cost}</div>
            <div class="card-rarity-pill">${escapeHtml(card.rarity)}</div>
            <div class="card-header">
                <span class="card-title">${escapeHtml(card.name)}</span>
            </div>
            <div class="card-art-frame">
                <img src="${escapeHtml(card.image_url)}" alt="${escapeHtml(card.name)}">
                <span class="card-type-badge">${escapeHtml(card.type)}</span>
            </div>
            <div class="card-stats-grid">
                <div class="stat-box stat-hp"><i class="fa-solid fa-heart"></i> <span>${card.health}</span></div>
                <div class="stat-box stat-atk"><i class="fa-solid fa-khanda"></i> <span>${card.attack}</span></div>
                <div class="stat-box stat-def"><i class="fa-solid fa-shield-halved"></i> <span>${card.defence}</span></div>
            </div>
            <div class="card-ability-box">${abBadge}</div>
        </div>
    `;

    document.getElementById('inspectName').textContent = card.name;
    document.getElementById('inspectMeta').innerHTML =
        `Type: <strong>${escapeHtml(String(card.type).toUpperCase())}</strong> &bull; ` +
        `Rarity: <strong>${escapeHtml(String(card.rarity).toUpperCase())}</strong> &bull; ` +
        `Owned: <strong>x${card.owned_qty}/${maxQty}</strong> &bull; ` +
        `Refund (at ${maxQty}/${maxQty}): <strong>+${card.refund_gold} Gold</strong>`;

    document.getElementById('inspectStats').innerHTML = `
        <span style="background:rgba(255,255,255,0.07); padding:4px 10px; border-radius:8px; font-weight:800; color:#4ade80;">HP: ${card.health}</span>
        <span style="background:rgba(255,255,255,0.07); padding:4px 10px; border-radius:8px; font-weight:800; color:#f87171;">ATK: ${card.attack}</span>
        <span style="background:rgba(255,255,255,0.07); padding:4px 10px; border-radius:8px; font-weight:800; color:#60a5fa;">DEF: ${card.defence}</span>
    `;

    const hasAb = card.ability_type && card.ability_type !== 'none';
    document.getElementById('inspectAbTitle').textContent = hasAb ? `Ability: ${card.ability_name}` : 'Ability: None';
    document.getElementById('inspectAbDesc').textContent = hasAb ? (card.ability_desc || '') : 'This card has no special ability.';
    document.getElementById('inspectBackdrop').classList.add('visible');
}

function closeCatalogInspect(event = null) {
    if (event && event.target !== document.getElementById('inspectBackdrop')) return;
    document.getElementById('inspectBackdrop').classList.remove('visible');
}

function escapeHtml(str) {
    return String(str || '').replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
}
</script>
<?php include 'includes/footer.php'; ?>
