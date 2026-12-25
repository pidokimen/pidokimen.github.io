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

function getMaxCopiesForRarity(string $rarity, array $limits): int {
    $key = strtolower(trim($rarity));
    return $limits[$key] ?? 4;
}

function validateDeckCards(array $deckCards, array $limits): array {
    $total = 0;
    $violations = [];

    foreach ($deckCards as $dc) {
        $qty = (int)$dc['deck_qty'];
        $total += $qty;
        $rarity = strtolower(trim((string)($dc['rarity'] ?? 'basic')));
        $cap = getMaxCopiesForRarity($rarity, $limits);
        if ($qty > $cap) {
            $violations[] = "{$dc['name']} (" . ucfirst($rarity) . "): {$qty}/{$cap} max";
        }
    }

    $errors = [];
    if ($total !== 30) {
        $errors[] = "Deck must contain exactly 30 cards ({$total}/30).";
    }
    if (!empty($violations)) {
        $errors[] = "Copy limit exceeded: " . implode(', ', $violations) . ".";
    }

    return [
        'valid'      => ($total === 30 && empty($violations)),
        'total'      => $total,
        'violations' => $violations,
        'errors'     => $errors
    ];
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS user_deck_names (
        user_id INT NOT NULL,
        deck_slot TINYINT NOT NULL,
        deck_name VARCHAR(60) NOT NULL,
        PRIMARY KEY (user_id, deck_slot)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$defaultDeckNames = [
    1 => 'Deck #1',
    2 => 'Deck #2',
    3 => 'Deck #3'
];

$deckNames = $defaultDeckNames;
$nameStmt = $pdo->prepare("SELECT deck_slot, deck_name FROM user_deck_names WHERE user_id = ?");
$nameStmt->execute([$userId]);
foreach ($nameStmt->fetchAll() as $nr) {
    $sKey = (int)$nr['deck_slot'];
    $cleanName = trim((string)$nr['deck_name']);
    if (isset($deckNames[$sKey]) && $cleanName !== '') {
        $deckNames[$sKey] = $cleanName;
    }
}

$activeSlot = (int)($user['active_deck_slot'] ?? 1);
if ($activeSlot < 1 || $activeSlot > 3) {
    $activeSlot = 1;
}

$selectedSlot = (int)($_GET['slot'] ?? $_POST['deck_slot'] ?? $activeSlot);
if ($selectedSlot < 1 || $selectedSlot > 3) {
    $selectedSlot = $activeSlot;
}

$selectedDeckLabel = $deckNames[$selectedSlot] ?? "Deck #{$selectedSlot}";

$flashMsg = '';
$flashType = 'success';
$lastMutatedCardId = (int)($_GET['last_cid'] ?? 0);
$lastMutatedAction = $_GET['last_act'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $cardId = (int)($_POST['card_id'] ?? 0);
    $mutatedOk = false;

    if ($action === 'rename_deck') {
        $newName = trim(preg_replace('/\s+/', ' ', (string)($_POST['deck_name'] ?? '')));
        if ($newName === '') {
            $newName = "Deck #{$selectedSlot}";
        } elseif (mb_strlen($newName) > 40) {
            $newName = mb_substr($newName, 0, 40);
        }

        $pdo->prepare("
            INSERT INTO user_deck_names (user_id, deck_slot, deck_name)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE deck_name = VALUES(deck_name)
        ")->execute([$userId, $selectedSlot, $newName]);

        $deckNames[$selectedSlot] = $newName;
        $flashMsg = "Deck renamed to \"{$newName}\".";
        $mutatedOk = true;
    } elseif ($action === 'set_active_deck') {
        $checkStmt = $pdo->prepare("
            SELECT c.name, c.rarity, ud.quantity AS deck_qty
            FROM user_deck ud
            JOIN cards c ON c.id = ud.card_id
            WHERE ud.user_id = ? AND ud.deck_slot = ?
        ");
        $checkStmt->execute([$userId, $selectedSlot]);
        $validation = validateDeckCards($checkStmt->fetchAll(), $rarityLimits);

        if (!$validation['valid']) {
            $flashMsg = "\"{$selectedDeckLabel}\" is invalid: " . implode(' ', $validation['errors']);
            $flashType = 'error';
        } else {
            $pdo->prepare("UPDATE users SET active_deck_slot = ? WHERE id = ?")->execute([$selectedSlot, $userId]);
            $activeSlot = $selectedSlot;
            $flashMsg = "\"{$selectedDeckLabel}\" is now set as your Active Battle Deck!";
            $mutatedOk = true;
        }
    } elseif ($action === 'add_card' && $cardId > 0) {
        $cardInfoStmt = $pdo->prepare("
            SELECT c.rarity, COALESCE(uc.quantity, 0) AS owned_qty
            FROM cards c
            LEFT JOIN user_cards uc ON uc.card_id = c.id AND uc.user_id = ?
            WHERE c.id = ?
        ");
        $cardInfoStmt->execute([$userId, $cardId]);
        $cardInfo = $cardInfoStmt->fetch();

        $ownedQty = (int)($cardInfo['owned_qty'] ?? 0);
        $cardRarity = strtolower(trim((string)($cardInfo['rarity'] ?? 'basic')));
        $maxRarityCopies = getMaxCopiesForRarity($cardRarity, $rarityLimits);

        $totalStmt = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM user_deck WHERE user_id = ? AND deck_slot = ?");
        $totalStmt->execute([$userId, $selectedSlot]);
        $deckTotal = (int)$totalStmt->fetchColumn();

        $inDeckStmt = $pdo->prepare("SELECT quantity FROM user_deck WHERE user_id = ? AND deck_slot = ? AND card_id = ?");
        $inDeckStmt->execute([$userId, $selectedSlot, $cardId]);
        $inDeckQty = (int)$inDeckStmt->fetchColumn();

        if (!$cardInfo || $ownedQty <= 0) {
            $flashMsg = "You don't own this card.";
            $flashType = 'error';
        } elseif ($deckTotal >= 30) {
            $flashMsg = "\"{$selectedDeckLabel}\" is already full (30/30 cards).";
            $flashType = 'error';
        } elseif ($inDeckQty >= $ownedQty) {
            $flashMsg = "You already added all {$ownedQty} owned copies of this card to \"{$selectedDeckLabel}\".";
            $flashType = 'error';
        } elseif ($inDeckQty >= $maxRarityCopies) {
            $flashMsg = "Maximum {$maxRarityCopies} copy/copies of {$cardRarity} cards allowed per deck.";
            $flashType = 'error';
        } else {
            if ($inDeckQty > 0) {
                $upd = $pdo->prepare("UPDATE user_deck SET quantity = quantity + 1 WHERE user_id = ? AND deck_slot = ? AND card_id = ?");
                $upd->execute([$userId, $selectedSlot, $cardId]);
            } else {
                $ins = $pdo->prepare("INSERT INTO user_deck (user_id, deck_slot, card_id, quantity) VALUES (?, ?, ?, 1)");
                $ins->execute([$userId, $selectedSlot, $cardId]);
            }
            $flashMsg = "Card added to \"{$selectedDeckLabel}\".";
            $mutatedOk = true;
        }
    } elseif ($action === 'remove_card' && $cardId > 0) {
        $inDeckStmt = $pdo->prepare("SELECT quantity FROM user_deck WHERE user_id = ? AND deck_slot = ? AND card_id = ?");
        $inDeckStmt->execute([$userId, $selectedSlot, $cardId]);
        $inDeckQty = (int)$inDeckStmt->fetchColumn();

        if ($inDeckQty > 1) {
            $pdo->prepare("UPDATE user_deck SET quantity = quantity - 1 WHERE user_id = ? AND deck_slot = ? AND card_id = ?")
                ->execute([$userId, $selectedSlot, $cardId]);
            $flashMsg = "Removed 1 copy from \"{$selectedDeckLabel}\".";
            $mutatedOk = true;
        } elseif ($inDeckQty === 1) {
            $pdo->prepare("DELETE FROM user_deck WHERE user_id = ? AND deck_slot = ? AND card_id = ?")
                ->execute([$userId, $selectedSlot, $cardId]);
            $flashMsg = "Card removed from \"{$selectedDeckLabel}\".";
            $mutatedOk = true;
        } else {
            $flashMsg = "Card is not in \"{$selectedDeckLabel}\".";
            $flashType = 'error';
        }
    } elseif ($action === 'clear_deck') {
        $pdo->prepare("DELETE FROM user_deck WHERE user_id = ? AND deck_slot = ?")->execute([$userId, $selectedSlot]);
        $flashMsg = "\"{$selectedDeckLabel}\" cleared.";
        $mutatedOk = true;
    }

    $queryParams = "slot={$selectedSlot}&msg=" . urlencode($flashMsg) . "&mtype=" . urlencode($flashType);
    if ($mutatedOk && $cardId > 0) {
        $queryParams .= "&last_cid={$cardId}&last_act=" . urlencode($action);
    }
    header("Location: deck.php?{$queryParams}");
    exit;
}

if (isset($_GET['msg']) && $_GET['msg'] !== '') {
    $flashMsg = $_GET['msg'];
    $flashType = $_GET['mtype'] ?? 'success';
}

$slotCounts = [1 => 0, 2 => 0, 3 => 0];
$slotValidMap = [1 => false, 2 => false, 3 => false];

$allSlotsStmt = $pdo->prepare("
    SELECT ud.deck_slot, c.name, c.rarity, ud.quantity AS deck_qty
    FROM user_deck ud
    JOIN cards c ON c.id = ud.card_id
    WHERE ud.user_id = ?
");
$allSlotsStmt->execute([$userId]);
$cardsBySlot = [1 => [], 2 => [], 3 => []];
foreach ($allSlotsStmt->fetchAll() as $row) {
    $s = (int)$row['deck_slot'];
    if (isset($cardsBySlot[$s])) {
        $cardsBySlot[$s][] = $row;
    }
}
for ($s = 1; $s <= 3; $s++) {
    $vRes = validateDeckCards($cardsBySlot[$s], $rarityLimits);
    $slotCounts[$s] = $vRes['total'];
    $slotValidMap[$s] = $vRes['valid'];
}

$deckStmt = $pdo->prepare("
    SELECT c.*, ud.quantity AS deck_qty
    FROM user_deck ud
    JOIN cards c ON c.id = ud.card_id
    WHERE ud.user_id = ? AND ud.deck_slot = ?
    ORDER BY c.cost ASC, c.name ASC
");
$deckStmt->execute([$userId, $selectedSlot]);
$deckCards = $deckStmt->fetchAll();

$deckValidation = validateDeckCards($deckCards, $rarityLimits);
$isSelectedDeckValid = $deckValidation['valid'];
$currentDeckTotal = $deckValidation['total'];

$deckMap = [];
foreach ($deckCards as $dc) {
    $deckMap[(int)$dc['id']] = (int)$dc['deck_qty'];
}

$ownedStmt = $pdo->prepare("
    SELECT c.*, uc.quantity AS owned_qty
    FROM user_cards uc
    JOIN cards c ON c.id = uc.card_id
    WHERE uc.user_id = ? AND uc.quantity > 0
    ORDER BY c.cost ASC, c.id ASC
");
$ownedStmt->execute([$userId]);
$collectionCards = $ownedStmt->fetchAll();

include 'includes/header.php';
?>
<style>
    .deck-builder-wrap {
        max-width: 1520px;
        margin: 24px auto;
        padding: 0 20px 40px;
    }

    .deck-page-title-bar {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 14px;
        background: rgba(18, 24, 41, 0.92);
        border: 1px solid var(--border-subtle);
        border-radius: 16px;
        padding: 16px 22px;
        margin-bottom: 16px;
    }

    .deck-page-title {
        margin: 0;
        font-family: 'Cinzel', serif;
        font-size: 1.55rem;
        color: #f8fafc;
    }

    .deck-page-subtitle {
        margin: 4px 0 0;
        color: var(--text-muted);
        font-size: 0.88rem;
    }

    .deck-slots-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        background: rgba(18, 24, 41, 0.9);
        border: 1px solid var(--border-subtle);
        border-radius: 16px;
        padding: 14px 18px;
        margin-bottom: 20px;
    }

    .deck-slot-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
    }

    .deck-slot-tab {
        padding: 10px 18px;
        border-radius: 12px;
        border: 1px solid rgba(255, 255, 255, 0.14);
        background: rgba(255, 255, 255, 0.05);
        color: var(--text-main);
        font-weight: 800;
        font-size: 0.9rem;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }

    .deck-slot-tab:hover {
        background: rgba(255, 255, 255, 0.1);
    }

    .deck-slot-tab.selected {
        background: linear-gradient(135deg, rgba(245, 158, 11, 0.24), rgba(234, 88, 12, 0.18));
        border-color: #f59e0b;
        color: #fde68a;
    }

    .active-badge {
        background: #10b981;
        color: #062118;
        font-size: 0.68rem;
        font-weight: 900;
        padding: 2px 7px;
        border-radius: 999px;
        text-transform: uppercase;
    }

    .invalid-slot-badge {
        background: rgba(239, 68, 68, 0.22);
        color: #fca5a5;
        border: 1px solid rgba(239, 68, 68, 0.45);
        font-size: 0.68rem;
        font-weight: 900;
        padding: 2px 7px;
        border-radius: 999px;
        text-transform: uppercase;
    }

    .sound-pill-btn {
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.16);
        color: #e2e8f0;
        border-radius: 10px;
        padding: 8px 12px;
        font-weight: 800;
        font-size: 0.82rem;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .deck-layout-grid {
        display: grid;
        grid-template-columns: 1fr 390px;
        gap: 24px;
        align-items: start;
    }

    .collection-filter-panel {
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
        gap: 8px;
        align-items: center;
    }

    .filter-label {
        font-size: 0.75rem;
        font-weight: 800;
        text-transform: uppercase;
        color: var(--text-muted);
        margin-right: 4px;
        min-width: 58px;
    }

    .filter-chip-btn {
        padding: 6px 12px;
        border-radius: 999px;
        border: 1px solid rgba(255, 255, 255, 0.14);
        background: rgba(255, 255, 255, 0.05);
        color: var(--text-main);
        font-weight: 800;
        font-size: 0.78rem;
        cursor: pointer;
    }

    .filter-chip-btn.active {
        background: #2563eb;
        border-color: #60a5fa;
        color: #fff;
    }

    .collection-search-input,
    .collection-sort-select {
        background: rgba(10, 14, 24, 0.85);
        border: 1px solid rgba(255, 255, 255, 0.16);
        color: var(--text-main);
        border-radius: 9px;
        padding: 7px 12px;
        font-size: 0.83rem;
        font-weight: 600;
    }

    .collection-search-input {
        flex: 1;
        min-width: 190px;
    }

    .collection-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(236px, max-content));
        justify-content: start;
        gap: 18px;
    }

    .collection-item-box {
        width: fit-content;
        background: rgba(15, 21, 36, 0.85);
        border: 1px solid var(--border-subtle);
        border-radius: 16px;
        padding: 12px;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 10px;
        transition: transform 0.2s ease, box-shadow 0.25s ease, border-color 0.25s ease;
    }

    @keyframes cardAddedPulse {
        0% { transform: scale(0.96); box-shadow: 0 0 0 rgba(52, 211, 153, 0); }
        45% { transform: scale(1.04); box-shadow: 0 0 26px rgba(52, 211, 153, 0.55); border-color: #34d399; }
        100% { transform: scale(1); box-shadow: 0 0 0 rgba(52, 211, 153, 0); }
    }

    @keyframes cardRemovedPulse {
        0% { transform: scale(1.02); box-shadow: 0 0 22px rgba(248, 113, 113, 0.45); border-color: #f87171; }
        100% { transform: scale(1); box-shadow: 0 0 0 rgba(248, 113, 113, 0); }
    }

    .collection-item-box.anim-added {
        animation: cardAddedPulse 0.55s ease;
    }

    .collection-item-box.anim-removed {
        animation: cardRemovedPulse 0.45s ease;
    }

    .collection-item-box .tcg-card {
        flex-shrink: 0;
        cursor: pointer;
    }

    .card-copies-meta {
        width: 100%;
        display: flex;
        justify-content: space-between;
        align-items: center;
        font-size: 0.8rem;
        color: var(--text-muted);
        font-weight: 700;
    }

    .card-copies-meta.over-limit {
        color: #f87171;
    }

    .card-item-actions {
        width: 100%;
        display: flex;
        gap: 8px;
    }

    .btn-deck-step {
        flex: 1;
        padding: 8px 10px;
        border-radius: 10px;
        border: 1px solid rgba(255, 255, 255, 0.14);
        font-weight: 800;
        font-size: 0.82rem;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
    }

    .btn-add-copy {
        background: linear-gradient(135deg, #2563eb, #1d4ed8);
        color: #fff;
        border: none;
    }
    .btn-add-copy:disabled {
        opacity: 0.4;
        cursor: not-allowed;
    }

    .btn-sub-copy {
        background: rgba(239, 68, 68, 0.16);
        color: #fca5a5;
        border-color: rgba(239, 68, 68, 0.35);
        flex: 0 0 44px;
    }
    .btn-sub-copy:disabled {
        opacity: 0.35;
        cursor: not-allowed;
    }

    .deck-sidebar {
        position: sticky;
        top: 20px;
        background: rgba(15, 21, 36, 0.95);
        border: 1px solid var(--border-subtle);
        border-radius: 18px;
        padding: 16px;
        display: flex;
        flex-direction: column;
        gap: 12px;
        max-height: calc(100vh - 40px);
    }

    .deck-sidebar-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 1px solid var(--border-subtle);
        padding-bottom: 10px;
    }

    .deck-sidebar-header h3 {
        margin: 0;
        font-size: 1.05rem;
        color: var(--accent-gold);
    }

    .deck-rules-box {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.1);
        border-radius: 12px;
        padding: 10px 12px;
        font-size: 0.78rem;
        color: #cbd5e1;
        display: flex;
        flex-direction: column;
        gap: 6px;
    }

    .deck-rules-status {
        font-weight: 800;
        display: flex;
        align-items: flex-start;
        gap: 6px;
        line-height: 1.35;
    }

    .deck-rules-status.ok {
        color: #34d399;
    }

    .deck-rules-status.warn {
        color: #f87171;
    }

    .rarity-caps-grid {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    }

    .rarity-cap-chip {
        background: rgba(10, 14, 24, 0.75);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 7px;
        padding: 3px 8px;
        font-size: 0.74rem;
        font-weight: 700;
    }

    .deck-rename-form {
        display: flex;
        gap: 8px;
        align-items: center;
    }

    .deck-rename-input {
        flex: 1;
        min-width: 0;
        background: rgba(10, 14, 24, 0.85);
        border: 1px solid rgba(255, 255, 255, 0.16);
        color: var(--text-main);
        border-radius: 9px;
        padding: 7px 11px;
        font-size: 0.84rem;
        font-weight: 700;
    }

    .deck-progress-pill {
        font-weight: 900;
        font-size: 0.85rem;
        padding: 4px 10px;
        border-radius: 999px;
        background: rgba(239, 68, 68, 0.18);
        color: #fca5a5;
        border: 1px solid rgba(239, 68, 68, 0.4);
    }
    .deck-progress-pill.ready {
        background: rgba(16, 185, 129, 0.2);
        color: #34d399;
        border: 1px solid rgba(16, 185, 129, 0.45);
    }

    .deck-list-scroll {
        overflow-y: auto;
        display: flex;
        flex-direction: column;
        gap: 7px;
        padding-right: 4px;
    }

    .deck-list-row {
        position: relative;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        background: rgba(255, 255, 255, 0.05);
        border: 1px solid rgba(255, 255, 255, 0.1);
        border-radius: 10px;
        padding: 7px 10px;
        cursor: pointer;
        transition: transform 0.2s ease, background 0.2s ease, border-color 0.2s ease;
    }

    .deck-list-row.row-violation {
        background: rgba(239, 68, 68, 0.16);
        border-color: rgba(248, 113, 113, 0.65);
    }

    .deck-list-row.anim-row-added {
        animation: cardAddedPulse 0.55s ease;
    }

    .deck-list-row:hover {
        background: rgba(59, 130, 246, 0.14);
        border-color: rgba(96, 165, 250, 0.35);
    }

    .deck-list-row.selected-preview {
        background: rgba(245, 158, 11, 0.18);
        border-color: #f59e0b;
    }

    .dl-left {
        display: flex;
        align-items: center;
        gap: 8px;
        min-width: 0;
        flex: 1;
    }

    .dl-cost {
        width: 24px;
        height: 24px;
        border-radius: 6px;
        background: #2563eb;
        color: #fff;
        font-weight: 900;
        font-size: 0.78rem;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .dl-name {
        font-weight: 700;
        font-size: 0.84rem;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .dl-right {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-shrink: 0;
    }

    .dl-qty {
        font-weight: 900;
        font-size: 0.82rem;
        color: #fde68a;
    }

    .dl-qty.over-cap {
        color: #f87171;
    }

    .btn-dl-remove {
        width: 26px;
        height: 26px;
        border-radius: 7px;
        border: 1px solid rgba(239, 68, 68, 0.45);
        background: rgba(239, 68, 68, 0.18);
        color: #fca5a5;
        font-weight: 900;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }

    .btn-dl-remove:hover {
        background: #ef4444;
        color: #fff;
    }

    .deck-click-preview-backdrop {
        position: fixed;
        inset: 0;
        background: rgba(5, 8, 16, 0.78);
        backdrop-filter: blur(4px);
        display: none;
        align-items: center;
        justify-content: center;
        z-index: 220;
        padding: 16px;
    }

    .deck-click-preview-backdrop.visible {
        display: flex;
    }

    .deck-click-preview-box {
        position: relative;
        background: #131b2e;
        border: 1px solid rgba(255, 255, 255, 0.18);
        border-radius: 18px;
        padding: 20px 24px;
        display: flex;
        flex-direction: column;
        gap: 14px;
        max-width: 560px;
        width: 100%;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.85);
    }

    .preview-modal-top {
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 1px solid rgba(255, 255, 255, 0.1);
        padding-bottom: 10px;
    }

    .preview-modal-body {
        display: flex;
        gap: 20px;
        align-items: center;
        flex-wrap: wrap;
    }

    .preview-modal-body .tcg-card {
        flex-shrink: 0;
        transform: none !important;
    }

    .preview-details-col {
        flex: 1;
        min-width: 210px;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    .preview-details-col h3 {
        margin: 0;
        font-size: 1.25rem;
        color: var(--accent-gold);
    }

    .preview-meta-line {
        font-size: 0.86rem;
        color: #cbd5e1;
    }

    .preview-stats-badges {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
        margin: 4px 0;
    }

    .preview-stat-chip {
        background: rgba(255, 255, 255, 0.07);
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 8px;
        padding: 5px 10px;
        font-size: 0.82rem;
        font-weight: 800;
    }

    .preview-ability-box {
        background: rgba(255, 255, 255, 0.04);
        border-left: 3px solid #60a5fa;
        border-radius: 8px;
        padding: 10px 12px;
        font-size: 0.85rem;
        line-height: 1.45;
        color: #e2e8f0;
    }

    .preview-close-btn {
        background: rgba(255, 255, 255, 0.08);
        border: 1px solid rgba(255, 255, 255, 0.16);
        color: #fff;
        border-radius: 8px;
        padding: 5px 11px;
        cursor: pointer;
        font-weight: 800;
    }

    .toast-banner {
        position: fixed;
        bottom: 20px;
        right: 20px;
        padding: 10px 16px;
        border-radius: 10px;
        font-weight: 700;
        font-size: 0.86rem;
        z-index: 250;
        background: #1e293b;
        border: 1px solid #38bdf8;
        color: #f8fafc;
        box-shadow: 0 10px 25px rgba(0, 0, 0, 0.5);
    }

    .toast-banner.error {
        border-color: #f87171;
        color: #fecaca;
    }

    @media (max-width: 980px) {
        .deck-layout-grid {
            grid-template-columns: 1fr;
        }
        .deck-sidebar {
            position: static;
            max-height: none;
        }
    }
</style>

<div class="deck-builder-wrap">
    <div class="deck-page-title-bar">
        <div>
            <h1 class="deck-page-title">
                <i class="fa-solid fa-layer-group"></i> AetherClash Deck Builder
            </h1>
            <p class="deck-page-subtitle">
                Build up to 3 decks (exactly 30 cards required; max copies: Basic 5, Bronze 4, Silver 3, Gold 2, Diamond 1).
            </p>
        </div>
    </div>

    <div class="deck-slots-bar">
        <div class="deck-slot-tabs">
            <?php for ($s = 1; $s <= 3; $s++): ?>
                <a href="deck.php?slot=<?= $s ?>"
                   class="deck-slot-tab <?= $selectedSlot === $s ? 'selected' : '' ?>">
                    <i class="fa-solid fa-layer-group"></i>
                    <span><?= htmlspecialchars($deckNames[$s]) ?> (<?= $slotCounts[$s] ?>/30)</span>
                    <?php if ($activeSlot === $s && $slotValidMap[$s]): ?>
                        <span class="active-badge">Active</span>
                    <?php elseif (!$slotValidMap[$s]): ?>
                        <span class="invalid-slot-badge">Invalid</span>
                    <?php endif; ?>
                </a>
            <?php endfor; ?>
        </div>

        <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
            <button type="button" class="sound-pill-btn" id="deckSoundBtn" onclick="toggleDeckSound()">
                <i class="fa-solid fa-volume-high" id="deckSoundIcon"></i> <span id="deckSoundLabel">Sound: ON</span>
            </button>
            <?php if ($activeSlot !== $selectedSlot): ?>
                <form method="POST" action="deck.php?slot=<?= $selectedSlot ?>" class="preserve-state-form" data-act="set_active_deck" style="margin:0;">
                    <input type="hidden" name="action" value="set_active_deck">
                    <input type="hidden" name="deck_slot" value="<?= $selectedSlot ?>">
                    <button type="submit"
                            class="btn btn-gold"
                            <?= $isSelectedDeckValid ? '' : 'disabled title="' . htmlspecialchars(implode(' ', $deckValidation['errors'])) . '"' ?>>
                        <i class="fa-solid fa-star"></i> Set "<?= htmlspecialchars($selectedDeckLabel) ?>" as Active
                    </button>
                </form>
            <?php elseif ($isSelectedDeckValid): ?>
                <span style="color:#34d399; font-weight:800; font-size:0.86rem;">
                    <i class="fa-solid fa-circle-check"></i> Currently used in Arena
                </span>
            <?php else: ?>
                <span style="color:#f87171; font-weight:800; font-size:0.86rem;">
                    <i class="fa-solid fa-triangle-exclamation"></i> Active deck invalid — fix rules before battle
                </span>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flashMsg !== ''): ?>
        <div class="toast-banner <?= $flashType === 'error' ? 'error' : '' ?>" id="flashToast">
            <?= htmlspecialchars($flashMsg) ?>
        </div>
    <?php endif; ?>

    <div class="deck-layout-grid">
        <div>
            <h2 style="margin:0 0 12px; font-size:1.2rem;">
                <i class="fa-solid fa-cards-blank"></i> Your Card Collection (Adding to "<?= htmlspecialchars($selectedDeckLabel) ?>")
            </h2>

            <?php if (empty($collectionCards)): ?>
                <p>You don't own any cards yet. Visit the Shop to open chests!</p>
            <?php else: ?>
                <div class="collection-filter-panel">
                    <div class="filter-row">
                        <input type="text"
                               id="collectionSearch"
                               class="collection-search-input"
                               placeholder="Search card name or ability..."
                               oninput="saveCurrentFilters(); applyCollectionFilters();">

                        <select id="collectionSort" class="collection-sort-select" onchange="saveCurrentFilters(); applyCollectionFilters();">
                            <option value="cost_asc" selected>Sort: Cost (Low → High)</option>
                            <option value="cost_desc">Sort: Cost (High → Low)</option>
                            <option value="atk_asc">Sort: ATK (Low → High)</option>
                            <option value="atk_desc">Sort: ATK (High → Low)</option>
                            <option value="hp_asc">Sort: HP (Low → High)</option>
                            <option value="hp_desc">Sort: HP (High → Low)</option>
                            <option value="def_asc">Sort: DEF (Low → High)</option>
                            <option value="name_asc">Sort: Name (A → Z)</option>
                        </select>

                        <button type="button" class="filter-chip-btn" onclick="resetCollectionFilters()">
                            <i class="fa-solid fa-rotate-left"></i> Reset
                        </button>
                    </div>

                    <div class="filter-row">
                        <span class="filter-label">Rarity:</span>
                        <button type="button" class="filter-chip-btn active" data-rarity="all" onclick="setRarityFilter('all', this)">All (<?= count($collectionCards) ?>)</button>
                        <button type="button" class="filter-chip-btn" data-rarity="basic" onclick="setRarityFilter('basic', this)">Basic</button>
                        <button type="button" class="filter-chip-btn" data-rarity="bronze" onclick="setRarityFilter('bronze', this)">Bronze</button>
                        <button type="button" class="filter-chip-btn" data-rarity="silver" onclick="setRarityFilter('silver', this)">Silver</button>
                        <button type="button" class="filter-chip-btn" data-rarity="gold" onclick="setRarityFilter('gold', this)">Gold</button>
                        <button type="button" class="filter-chip-btn" data-rarity="diamond" onclick="setRarityFilter('diamond', this)">Diamond</button>
                    </div>

                    <div class="filter-row">
                        <span class="filter-label">Type:</span>
                        <button type="button" class="filter-chip-btn active" data-type="all" onclick="setTypeFilter('all', this)">All</button>
                        <button type="button" class="filter-chip-btn" data-type="fire" onclick="setTypeFilter('fire', this)">Fire</button>
                        <button type="button" class="filter-chip-btn" data-type="water" onclick="setTypeFilter('water', this)">Water</button>
                        <button type="button" class="filter-chip-btn" data-type="space" onclick="setTypeFilter('space', this)">Space</button>
                        <button type="button" class="filter-chip-btn" data-type="nature" onclick="setTypeFilter('nature', this)">Nature</button>
                        <button type="button" class="filter-chip-btn" data-type="mech" onclick="setTypeFilter('mech', this)">Mech</button>
                        <button type="button" class="filter-chip-btn" data-type="medieval" onclick="setTypeFilter('medieval', this)">Medieval</button>
                    </div>

                    <div class="filter-row">
                        <span class="filter-label">Cost:</span>
                        <button type="button" class="filter-chip-btn active" data-cost="all" onclick="setCostFilter('all', this)">All</button>
                        <?php for ($costVal = 1; $costVal <= 10; $costVal++): ?>
                            <button type="button" class="filter-chip-btn" data-cost="<?= $costVal ?>" onclick="setCostFilter('<?= $costVal ?>', this)"><?= $costVal ?></button>
                        <?php endfor; ?>
                    </div>
                </div>

                <div class="collection-grid" id="collectionGrid">
                    <?php foreach ($collectionCards as $index => $card):
                        $cid = (int)$card['id'];
                        $ownedQty = (int)$card['owned_qty'];
                        $inDeckQty = $deckMap[$cid] ?? 0;
                        $rarityCap = getMaxCopiesForRarity((string)$card['rarity'], $rarityLimits);
                        $maxAllowed = min($ownedQty, $rarityCap);
                        $canAdd = ($inDeckQty < $maxAllowed) && ($currentDeckTotal < 30);
                        $isOverLimit = ($inDeckQty > $rarityCap);
                        $abBadge = (!empty($card['ability_type']) && $card['ability_type'] !== 'none')
                            ? '<span class="ab-active"><i class="fa-solid fa-sparkles"></i> ' . htmlspecialchars($card['ability_name']) . '</span>'
                            : '<span class="ab-none"><i class="fa-solid fa-ban"></i> No Ability</span>';

                        $animClass = '';
                        if ($lastMutatedCardId === $cid) {
                            if ($lastMutatedAction === 'add_card') $animClass = 'anim-added';
                            elseif ($lastMutatedAction === 'remove_card') $animClass = 'anim-removed';
                        }

                        $searchHaystack = strtolower($card['name'] . ' ' . ($card['ability_name'] ?? '') . ' ' . ($card['ability_desc'] ?? '') . ' ' . $card['type'] . ' ' . $card['rarity']);

                        $cardJson = htmlspecialchars(json_encode([
                            'id' => $cid,
                            'name' => $card['name'],
                            'type' => $card['type'],
                            'rarity' => $card['rarity'],
                            'cost' => (int)$card['cost'],
                            'health' => (int)$card['health'],
                            'attack' => (int)$card['attack'],
                            'defence' => (int)$card['defence'],
                            'ability_type' => $card['ability_type'] ?? 'none',
                            'ability_name' => $card['ability_name'] ?? 'None',
                            'ability_desc' => $card['ability_desc'] ?? '',
                            'image_url' => $card['image_url'],
                            'owned_qty' => $ownedQty,
                            'in_deck_qty' => $inDeckQty,
                            'rarity_cap' => $rarityCap
                        ]), ENT_QUOTES, 'UTF-8');
                    ?>
                    <div class="collection-item-box <?= $animClass ?>"
                         data-card-id="<?= $cid ?>"
                         data-order="<?= $index ?>"
                         data-name="<?= htmlspecialchars(strtolower($card['name'])) ?>"
                         data-search="<?= htmlspecialchars($searchHaystack) ?>"
                         data-rarity="<?= htmlspecialchars($card['rarity']) ?>"
                         data-type="<?= htmlspecialchars($card['type']) ?>"
                         data-cost="<?= (int)$card['cost'] ?>"
                         data-atk="<?= (int)$card['attack'] ?>"
                         data-hp="<?= (int)$card['health'] ?>"
                         data-def="<?= (int)$card['defence'] ?>">
                        <div class="tcg-card type-<?= htmlspecialchars($card['type']) ?> rarity-<?= htmlspecialchars($card['rarity']) ?>"
                             data-card='<?= $cardJson ?>'
                             onclick="openDeckCardPreview(this)">
                            <div class="card-cost-gem"><?= (int)$card['cost'] ?></div>
                            <div class="card-rarity-pill"><?= htmlspecialchars($card['rarity']) ?></div>
                            <div class="card-header">
                                <span class="card-title"><?= htmlspecialchars($card['name']) ?></span>
                            </div>
                            <div class="card-art-frame">
                                <img src="<?= htmlspecialchars($card['image_url']) ?>" alt="<?= htmlspecialchars($card['name']) ?>" loading="lazy">
                                <span class="card-type-badge"><?= htmlspecialchars($card['type']) ?></span>
                            </div>
                            <div class="card-stats-grid">
                                <div class="stat-box stat-hp"><i class="fa-solid fa-heart"></i> <span><?= (int)$card['health'] ?></span></div>
                                <div class="stat-box stat-atk"><i class="fa-solid fa-khanda"></i> <span><?= (int)$card['attack'] ?></span></div>
                                <div class="stat-box stat-def"><i class="fa-solid fa-shield-halved"></i> <span><?= (int)$card['defence'] ?></span></div>
                            </div>
                            <div class="card-ability-box"><?= $abBadge ?></div>
                        </div>

                        <div class="card-copies-meta <?= $isOverLimit ? 'over-limit' : '' ?>">
                            <span>Owned: <strong><?= $ownedQty ?></strong></span>
                            <span>In Deck: <strong><?= $inDeckQty ?>/<?= $maxAllowed ?></strong> (Max <?= $rarityCap ?>)</span>
                        </div>

                        <div class="card-item-actions" onclick="event.stopPropagation();">
                            <form method="POST" action="deck.php?slot=<?= $selectedSlot ?>" class="preserve-state-form" data-act="add_card" style="flex:1; display:flex;">
                                <input type="hidden" name="action" value="add_card">
                                <input type="hidden" name="deck_slot" value="<?= $selectedSlot ?>">
                                <input type="hidden" name="card_id" value="<?= $cid ?>">
                                <button type="submit" class="btn-deck-step btn-add-copy" <?= $canAdd ? '' : 'disabled' ?>>
                                    <i class="fa-solid fa-plus"></i> Add to Deck
                                </button>
                            </form>

                            <form method="POST" action="deck.php?slot=<?= $selectedSlot ?>" class="preserve-state-form" data-act="remove_card" style="display:flex;">
                                <input type="hidden" name="action" value="remove_card">
                                <input type="hidden" name="deck_slot" value="<?= $selectedSlot ?>">
                                <input type="hidden" name="card_id" value="<?= $cid ?>">
                                <button type="submit" class="btn-deck-step btn-sub-copy" title="Remove 1 copy" <?= $inDeckQty > 0 ? '' : 'disabled' ?>>
                                    <i class="fa-solid fa-minus"></i>
                                </button>
                            </form>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <aside class="deck-sidebar">
            <div class="deck-sidebar-header">
                <h3><i class="fa-solid fa-book-skull"></i> <?= htmlspecialchars($selectedDeckLabel) ?></h3>
                <span class="deck-progress-pill <?= $isSelectedDeckValid ? 'ready' : '' ?>">
                    <?= $currentDeckTotal ?> / 30
                </span>
            </div>

            <div class="deck-rules-box">
                <?php if ($isSelectedDeckValid): ?>
                    <div class="deck-rules-status ok">
                        <i class="fa-solid fa-circle-check"></i> Deck is valid (30/30 cards &amp; copy limits OK).
                    </div>
                <?php else: ?>
                    <?php foreach ($deckValidation['errors'] as $errLine): ?>
                        <div class="deck-rules-status warn">
                            <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($errLine) ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <div class="rarity-caps-grid">
                    <span class="rarity-cap-chip">Basic: max 5</span>
                    <span class="rarity-cap-chip">Bronze: max 4</span>
                    <span class="rarity-cap-chip">Silver: max 3</span>
                    <span class="rarity-cap-chip">Gold: max 2</span>
                    <span class="rarity-cap-chip">Diamond: max 1</span>
                </div>
            </div>

            <form method="POST" action="deck.php?slot=<?= $selectedSlot ?>" class="deck-rename-form preserve-state-form" data-act="rename_deck">
                <input type="hidden" name="action" value="rename_deck">
                <input type="hidden" name="deck_slot" value="<?= $selectedSlot ?>">
                <input type="text"
                       name="deck_name"
                       class="deck-rename-input"
                       maxlength="40"
                       value="<?= htmlspecialchars($selectedDeckLabel) ?>"
                       placeholder="Enter deck name...">
                <button type="submit" class="btn btn-secondary" style="padding:7px 12px; font-size:0.82rem;">
                    <i class="fa-solid fa-pen"></i> Save Name
                </button>
            </form>

            <div class="deck-list-scroll" id="deckListContainer">
                <?php if (empty($deckCards)): ?>
                    <div style="color:var(--text-muted); font-size:0.85rem; padding:12px 4px;">
                        "<?= htmlspecialchars($selectedDeckLabel) ?>" is empty. Add 30 cards from your collection.
                    </div>
                <?php else: ?>
                    <?php foreach ($deckCards as $dc):
                        $cid = (int)$dc['id'];
                        $rowAnim = ($lastMutatedCardId === $cid && $lastMutatedAction === 'add_card') ? 'anim-row-added' : '';
                        $rarityCap = getMaxCopiesForRarity((string)$dc['rarity'], $rarityLimits);
                        $rowOverCap = ((int)$dc['deck_qty'] > $rarityCap);
                        $dcJson = htmlspecialchars(json_encode([
                            'id' => $cid,
                            'name' => $dc['name'],
                            'type' => $dc['type'],
                            'rarity' => $dc['rarity'],
                            'cost' => (int)$dc['cost'],
                            'health' => (int)$dc['health'],
                            'attack' => (int)$dc['attack'],
                            'defence' => (int)$dc['defence'],
                            'ability_type' => $dc['ability_type'] ?? 'none',
                            'ability_name' => $dc['ability_name'] ?? 'None',
                            'ability_desc' => $dc['ability_desc'] ?? '',
                            'image_url' => $dc['image_url'],
                            'in_deck_qty' => (int)$dc['deck_qty'],
                            'rarity_cap' => $rarityCap
                        ]), ENT_QUOTES, 'UTF-8');
                    ?>
                    <div class="deck-list-row <?= $rowAnim ?> <?= $rowOverCap ? 'row-violation' : '' ?>"
                         data-card='<?= $dcJson ?>'
                         onclick="openDeckCardPreview(this)">
                        <div class="dl-left">
                            <span class="dl-cost"><?= (int)$dc['cost'] ?></span>
                            <span class="dl-name"><?= htmlspecialchars($dc['name']) ?></span>
                        </div>
                        <div class="dl-right">
                            <span class="dl-qty <?= $rowOverCap ? 'over-cap' : '' ?>">x<?= (int)$dc['deck_qty'] ?>/<?= $rarityCap ?></span>
                            <form method="POST" action="deck.php?slot=<?= $selectedSlot ?>" class="preserve-state-form" data-act="remove_card" style="margin:0;" onclick="event.stopPropagation();">
                                <input type="hidden" name="action" value="remove_card">
                                <input type="hidden" name="deck_slot" value="<?= $selectedSlot ?>">
                                <input type="hidden" name="card_id" value="<?= $cid ?>">
                                <button type="submit" class="btn-dl-remove" title="Remove 1 copy from <?= htmlspecialchars($selectedDeckLabel) ?>">
                                    <i class="fa-solid fa-trash-can"></i>
                                </button>
                            </form>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <?php if (!empty($deckCards)): ?>
                <form method="POST" action="deck.php?slot=<?= $selectedSlot ?>" class="preserve-state-form" data-act="clear_deck" style="margin-top:4px;" onsubmit="return confirm('Clear all cards from <?= htmlspecialchars(addslashes($selectedDeckLabel)) ?>?');">
                    <input type="hidden" name="action" value="clear_deck">
                    <input type="hidden" name="deck_slot" value="<?= $selectedSlot ?>">
                    <button type="submit" class="btn btn-secondary" style="width:100%;">
                        <i class="fa-solid fa-broom"></i> Clear "<?= htmlspecialchars($selectedDeckLabel) ?>"
                    </button>
                </form>
            <?php endif; ?>
        </aside>
    </div>
</div>

<!-- Full Card Details Modal on Click -->
<div id="deckClickPreviewBackdrop" class="deck-click-preview-backdrop" onclick="closeDeckCardPreview(event)">
    <div class="deck-click-preview-box" onclick="event.stopPropagation()">
        <div class="preview-modal-top">
            <span style="font-weight:800; font-size:0.9rem; color:#94a3b8;">
                <i class="fa-solid fa-circle-info"></i> Card Details
            </span>
            <button type="button" class="preview-close-btn" onclick="closeDeckCardPreview()">&times; Close</button>
        </div>
        <div class="preview-modal-body">
            <div id="deckClickPreviewCard"></div>
            <div class="preview-details-col">
                <h3 id="previewCardName"></h3>
                <div class="preview-meta-line" id="previewCardMeta"></div>
                <div class="preview-stats-badges" id="previewCardStats"></div>
                <div class="preview-ability-box">
                    <div style="font-weight:800; margin-bottom:4px;" id="previewAbilityTitle"></div>
                    <div id="previewAbilityDesc"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const SCROLL_STORAGE_KEY = 'aetherclash_deck_scroll_y';
const FILTER_STORAGE_KEY = 'aetherclash_deck_filters_v2';
const SOUND_PREF_KEY = 'aetherclash_deck_sound_on';

let activeRarityFilter = 'all';
let activeTypeFilter = 'all';
let activeCostFilter = 'all';
let deckSoundEnabled = localStorage.getItem(SOUND_PREF_KEY) !== '0';
let deckAudioCtx = null;

function getDeckAudioCtx() {
    if (!deckSoundEnabled) return null;
    if (!deckAudioCtx) {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (Ctx) deckAudioCtx = new Ctx();
    }
    if (deckAudioCtx && deckAudioCtx.state === 'suspended') {
        deckAudioCtx.resume().catch(() => {});
    }
    return deckAudioCtx;
}

function updateDeckSoundUi() {
    const label = document.getElementById('deckSoundLabel');
    const icon = document.getElementById('deckSoundIcon');
    if (label) label.textContent = deckSoundEnabled ? 'Sound: ON' : 'Sound: OFF';
    if (icon) icon.className = deckSoundEnabled ? 'fa-solid fa-volume-high' : 'fa-solid fa-volume-xmark';
}

function toggleDeckSound() {
    deckSoundEnabled = !deckSoundEnabled;
    localStorage.setItem(SOUND_PREF_KEY, deckSoundEnabled ? '1' : '0');
    updateDeckSoundUi();
    if (deckSoundEnabled) playDeckTone(640, 0.09, 'sine', 0, 0.08);
}

function playDeckTone(freq, duration, type = 'triangle', delay = 0, gainPeak = 0.11) {
    const ctx = getDeckAudioCtx();
    if (!ctx) return;
    const now = ctx.currentTime + delay;
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.type = type;
    osc.frequency.setValueAtTime(freq, now);
    gain.gain.setValueAtTime(0.0001, now);
    gain.gain.exponentialRampToValueAtTime(gainPeak, now + 0.015);
    gain.gain.exponentialRampToValueAtTime(0.0001, now + duration);
    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.start(now);
    osc.stop(now + duration + 0.02);
}

function playAddCardSound() {
    playDeckTone(523.25, 0.11, 'triangle', 0.0, 0.11);
    playDeckTone(783.99, 0.18, 'sine', 0.07, 0.12);
}

function playRemoveCardSound() {
    playDeckTone(440, 0.11, 'triangle', 0.0, 0.1);
    playDeckTone(329.63, 0.16, 'sine', 0.07, 0.09);
}

function saveCurrentFilters() {
    const state = {
        rarity: activeRarityFilter,
        type: activeTypeFilter,
        cost: activeCostFilter,
        search: document.getElementById('collectionSearch')?.value || '',
        sort: document.getElementById('collectionSort')?.value || 'cost_asc'
    };
    sessionStorage.setItem(FILTER_STORAGE_KEY, JSON.stringify(state));
}

function restoreSavedFilters() {
    const raw = sessionStorage.getItem(FILTER_STORAGE_KEY);
    if (!raw) return;
    try {
        const st = JSON.parse(raw);
        activeRarityFilter = st.rarity || 'all';
        activeTypeFilter = st.type || 'all';
        activeCostFilter = st.cost || 'all';

        const searchEl = document.getElementById('collectionSearch');
        const sortEl = document.getElementById('collectionSort');
        if (searchEl && typeof st.search === 'string') searchEl.value = st.search;
        if (sortEl && typeof st.sort === 'string') sortEl.value = st.sort;

        document.querySelectorAll('[data-rarity]').forEach(b => {
            b.classList.toggle('active', b.getAttribute('data-rarity') === activeRarityFilter);
        });
        document.querySelectorAll('[data-type]').forEach(b => {
            b.classList.toggle('active', b.getAttribute('data-type') === activeTypeFilter);
        });
        document.querySelectorAll('[data-cost]').forEach(b => {
            b.classList.toggle('active', b.getAttribute('data-cost') === activeCostFilter);
        });
    } catch (e) {}
}

document.addEventListener('DOMContentLoaded', () => {
    updateDeckSoundUi();
    restoreSavedFilters();
    applyCollectionFilters();

    const savedY = sessionStorage.getItem(SCROLL_STORAGE_KEY);
    if (savedY !== null) {
        requestAnimationFrame(() => {
            window.scrollTo({ top: parseInt(savedY, 10), behavior: 'instant' });
        });
        sessionStorage.removeItem(SCROLL_STORAGE_KEY);
    }

    document.querySelectorAll('.preserve-state-form').forEach(form => {
        form.addEventListener('submit', () => {
            const act = form.getAttribute('data-act') || '';
            if (act === 'add_card') playAddCardSound();
            else if (act === 'remove_card' || act === 'clear_deck') playRemoveCardSound();
            saveCurrentFilters();
            sessionStorage.setItem(SCROLL_STORAGE_KEY, String(window.scrollY));
        });
    });

    const urlParams = new URLSearchParams(window.location.search);
    const lastAct = urlParams.get('last_act') || '';
    if (lastAct === 'add_card') playAddCardSound();
    else if (lastAct === 'remove_card') playRemoveCardSound();

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closeDeckCardPreview();
        }
    });

    const toast = document.getElementById('flashToast');
    if (toast) {
        setTimeout(() => toast.remove(), 2800);
    }
});

function setRarityFilter(rarity, btnEl) {
    activeRarityFilter = rarity;
    document.querySelectorAll('[data-rarity]').forEach(b => b.classList.remove('active'));
    btnEl.classList.add('active');
    saveCurrentFilters();
    applyCollectionFilters();
}

function setTypeFilter(type, btnEl) {
    activeTypeFilter = type;
    document.querySelectorAll('[data-type]').forEach(b => b.classList.remove('active'));
    btnEl.classList.add('active');
    saveCurrentFilters();
    applyCollectionFilters();
}

function setCostFilter(cost, btnEl) {
    activeCostFilter = cost;
    document.querySelectorAll('[data-cost]').forEach(b => b.classList.remove('active'));
    btnEl.classList.add('active');
    saveCurrentFilters();
    applyCollectionFilters();
}

function resetCollectionFilters() {
    activeRarityFilter = 'all';
    activeTypeFilter = 'all';
    activeCostFilter = 'all';
    const searchEl = document.getElementById('collectionSearch');
    const sortEl = document.getElementById('collectionSort');
    if (searchEl) searchEl.value = '';
    if (sortEl) sortEl.value = 'cost_asc';

    document.querySelectorAll('[data-rarity]').forEach(b => {
        b.classList.toggle('active', b.getAttribute('data-rarity') === 'all');
    });
    document.querySelectorAll('[data-type]').forEach(b => {
        b.classList.toggle('active', b.getAttribute('data-type') === 'all');
    });
    document.querySelectorAll('[data-cost]').forEach(b => {
        b.classList.toggle('active', b.getAttribute('data-cost') === 'all');
    });

    saveCurrentFilters();
    applyCollectionFilters();
}

function applyCollectionFilters() {
    const grid = document.getElementById('collectionGrid');
    if (!grid) return;

    const query = (document.getElementById('collectionSearch')?.value || '').trim().toLowerCase();
    const sortBy = document.getElementById('collectionSort')?.value || 'cost_asc';
    const items = Array.from(grid.querySelectorAll('.collection-item-box'));

    items.forEach(item => {
        const r = item.getAttribute('data-rarity');
        const t = item.getAttribute('data-type');
        const c = item.getAttribute('data-cost');
        const s = item.getAttribute('data-search') || '';

        const matchRarity = (activeRarityFilter === 'all' || r === activeRarityFilter);
        const matchType = (activeTypeFilter === 'all' || t === activeTypeFilter);
        const matchCost = (activeCostFilter === 'all' || c === activeCostFilter);
        const matchSearch = (query === '' || s.includes(query));

        item.style.display = (matchRarity && matchType && matchCost && matchSearch) ? 'flex' : 'none';
    });

    items.sort((a, b) => {
        if (sortBy === 'cost_desc') return Number(b.dataset.cost) - Number(a.dataset.cost) || Number(a.dataset.order) - Number(b.dataset.order);
        if (sortBy === 'atk_asc') return Number(a.dataset.atk) - Number(b.dataset.atk) || Number(a.dataset.order) - Number(b.dataset.order);
        if (sortBy === 'atk_desc') return Number(b.dataset.atk) - Number(a.dataset.atk) || Number(a.dataset.order) - Number(b.dataset.order);
        if (sortBy === 'hp_asc') return Number(a.dataset.hp) - Number(b.dataset.hp) || Number(a.dataset.order) - Number(b.dataset.order);
        if (sortBy === 'hp_desc') return Number(b.dataset.hp) - Number(a.dataset.hp) || Number(a.dataset.order) - Number(b.dataset.order);
        if (sortBy === 'def_asc') return Number(a.dataset.def) - Number(b.dataset.def) || Number(a.dataset.order) - Number(b.dataset.order);
        if (sortBy === 'name_asc') return a.dataset.name.localeCompare(b.dataset.name) || Number(a.dataset.order) - Number(b.dataset.order);
        return Number(a.dataset.cost) - Number(b.dataset.cost) || Number(a.dataset.order) - Number(b.dataset.order);
    });

    items.forEach(item => grid.appendChild(item));
}

function openDeckCardPreview(el) {
    playDeckTone(620, 0.08, 'sine', 0, 0.07);
    document.querySelectorAll('.deck-list-row').forEach(r => r.classList.remove('selected-preview'));
    if (el.classList.contains('deck-list-row')) {
        el.classList.add('selected-preview');
    }

    const card = JSON.parse(el.getAttribute('data-card'));
    const backdrop = document.getElementById('deckClickPreviewBackdrop');
    const cardHost = document.getElementById('deckClickPreviewCard');

    const abBadge = (card.ability_type && card.ability_type !== 'none')
        ? `<span class="ab-active"><i class="fa-solid fa-sparkles"></i> ${escapeHtml(card.ability_name)}</span>`
        : `<span class="ab-none"><i class="fa-solid fa-ban"></i> No Ability</span>`;

    cardHost.innerHTML = `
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

    document.getElementById('previewCardName').textContent = card.name;
    let metaParts = [
        `Type: <strong>${escapeHtml(String(card.type).toUpperCase())}</strong>`,
        `Rarity: <strong>${escapeHtml(String(card.rarity).toUpperCase())}</strong>`,
        `Cost: <strong>${card.cost}</strong>`
    ];
    if (card.owned_qty !== undefined) {
        metaParts.push(`Owned: <strong>${card.owned_qty}</strong>`);
    }
    if (card.in_deck_qty !== undefined) {
        const capPart = card.rarity_cap ? `/${card.rarity_cap}` : '';
        metaParts.push(`In Deck: <strong>${card.in_deck_qty}${capPart}</strong>`);
    }
    document.getElementById('previewCardMeta').innerHTML = metaParts.join(' &bull; ');

    document.getElementById('previewCardStats').innerHTML = `
        <span class="preview-stat-chip" style="color:#4ade80;">HP: ${card.health}</span>
        <span class="preview-stat-chip" style="color:#f87171;">ATK: ${card.attack}</span>
        <span class="preview-stat-chip" style="color:#60a5fa;">DEF: ${card.defence}</span>
    `;

    const hasAbility = card.ability_type && card.ability_type !== 'none';
    document.getElementById('previewAbilityTitle').textContent = hasAbility
        ? `Ability: ${card.ability_name}`
        : 'Ability: None';
    document.getElementById('previewAbilityDesc').textContent = hasAbility
        ? (card.ability_desc || 'No description available.')
        : 'This card has no special ability.';

    backdrop.classList.add('visible');
}

function closeDeckCardPreview(event = null) {
    if (event && event.target !== document.getElementById('deckClickPreviewBackdrop')) return;
    const backdrop = document.getElementById('deckClickPreviewBackdrop');
    if (backdrop) backdrop.classList.remove('visible');
}

function escapeHtml(str) {
    return String(str || '').replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
}
</script>
<?php include 'includes/footer.php'; ?>