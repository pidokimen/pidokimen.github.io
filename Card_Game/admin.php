<?php
require_once 'includes/db.php';
require_once 'includes/functions.php';
requireLogin();

$user = getCurrentUser($pdo);
if (!$user || empty($user['is_admin'])) {
    header('Location: index.php');
    exit;
}

if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken = $_SESSION['admin_csrf'];

$flashSuccess = '';
$flashError = '';

// Samodejni izračun vrednosti karte (price) glede na redkost (refund * 2)
function getRefundByRarity(string $rarity): int {
    return match (strtolower(trim($rarity))) {
        'basic'   => 50,
        'bronze'  => 100,
        'silver'  => 150,
        'gold'    => 250,
        'diamond' => 500,
        default   => 100,
    };
}

function getCardPriceByRarity(string $rarity): int {
    return getRefundByRarity($rarity) * 2;
}

// Zaznaj obstoječe stolpce v tabeli users
$userCols = [];
try {
    $colsStmt = $pdo->query("SHOW COLUMNS FROM users");
    $userCols = $colsStmt->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $userCols = ['id', 'username', 'password_hash', 'gold', 'wins', 'is_admin'];
}

$passCol = 'password_hash';
if (!in_array('password_hash', $userCols, true) && in_array('password', $userCols, true)) {
    $passCol = 'password';
}

// Po potrebi dodaj stolpca avatar in is_ai v tabelo users, če še ne obstajata
foreach (['avatar' => "VARCHAR(255) NOT NULL DEFAULT 'assets/images/avatars/default.png'", 'is_ai' => "TINYINT(1) NOT NULL DEFAULT 0"] as $uCol => $uSql) {
    if (!in_array($uCol, $userCols, true)) {
        try {
            $pdo->exec("ALTER TABLE users ADD COLUMN {$uCol} {$uSql}");
            $userCols[] = $uCol;
        } catch (Throwable $ignored) {
        }
    }
}

$hasAvatarCol         = in_array('avatar', $userCols, true);
$hasGoldCol           = in_array('gold', $userCols, true);
$hasWinsCol           = in_array('wins', $userCols, true);
$hasIsAiCol           = in_array('is_ai', $userCols, true);
$hasIsAdminCol        = in_array('is_admin', $userCols, true);
$hasActiveDeckSlotCol = in_array('active_deck_slot', $userCols, true);

// Ostali dodatni stolpci v tabeli users, ki niso sistemski ali že posebej urejani
$excludedExtraUserCols = [
    'id', 'username', 'password', 'password_hash', 'pass_hash',
    'avatar', 'gold', 'wins', 'is_ai', 'is_admin', 'active_deck_slot',
    'created_at', 'updated_at', 'last_login'
];
$extraEditableUserCols = array_values(array_filter(
    $userCols,
    fn($c) => !in_array(strtolower($c), array_map('strtolower', $excludedExtraUserCols), true)
));

// Zaznaj obstoječe stolpce v tabeli cards in po potrebi dodaj stolpce za razširjene buff/debuff in terrain učinke
$cardCols = [];
try {
    $cStmt = $pdo->query("SHOW COLUMNS FROM cards");
    $cardCols = $cStmt->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $cardCols = ['id', 'name', 'type', 'rarity', 'cost', 'health', 'attack', 'defence', 'ability_type', 'ability_name', 'ability_value', 'ability_desc', 'image_url', 'price'];
}

$extraAlterDefs = [
    'mod_atk'        => "INT NOT NULL DEFAULT 0",
    'mod_def'        => "INT NOT NULL DEFAULT 0",
    'mod_hp'         => "INT NOT NULL DEFAULT 0",
    'terrain_atk'    => "INT NOT NULL DEFAULT 0",
    'terrain_def'    => "INT NOT NULL DEFAULT 0",
    'terrain_hp'     => "INT NOT NULL DEFAULT 0",
    'terrain_target' => "VARCHAR(24) NOT NULL DEFAULT 'all'",
];

foreach ($extraAlterDefs as $colName => $colSql) {
    if (!in_array($colName, $cardCols, true)) {
        try {
            $pdo->exec("ALTER TABLE cards ADD COLUMN {$colName} {$colSql}");
            $cardCols[] = $colName;
        } catch (Throwable $ignored) {
        }
    }
}

$hasPriceCol         = in_array('price', $cardCols, true);
$hasAbValCol         = in_array('ability_value', $cardCols, true);
$hasAbDescCol        = in_array('ability_desc', $cardCols, true);
$hasModAtkCol        = in_array('mod_atk', $cardCols, true);
$hasModDefCol        = in_array('mod_def', $cardCols, true);
$hasModHpCol         = in_array('mod_hp', $cardCols, true);
$hasTerrainAtkCol    = in_array('terrain_atk', $cardCols, true);
$hasTerrainDefCol    = in_array('terrain_def', $cardCols, true);
$hasTerrainHpCol     = in_array('terrain_hp', $cardCols, true);
$hasTerrainTargetCol = in_array('terrain_target', $cardCols, true);

$allowedTypes = ['neutral', 'fire', 'water', 'space', 'nature', 'mech', 'medieval'];
$allowedRarities = ['basic', 'bronze', 'silver', 'gold', 'diamond'];
$allowedAbilities = ['none', 'buff_same', 'debuff_other', 'terrain'];
$allowedTerrainTargets = ['all', 'same_type', 'other_type'];

$activeAdminTab = 'tabCards';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrfToken, $postedToken)) {
        $flashError = 'Neveljaven varnostni žeton. Osveži stran in poskusi znova.';
    } else {
        $action = $_POST['action'] ?? '';

        try {
            if ($action === 'add_card' || $action === 'edit_card') {
                $activeAdminTab = 'tabCards';
                $cardId        = (int)($_POST['card_id'] ?? 0);
                $name          = trim((string)($_POST['name'] ?? ''));
                $type          = strtolower(trim((string)($_POST['type'] ?? 'fire')));
                $rarity        = strtolower(trim((string)($_POST['rarity'] ?? 'bronze')));
                $cost          = max(0, min(10, (int)($_POST['cost'] ?? 2)));
                $hp            = max(1, min(99, (int)($_POST['health'] ?? 10)));
                $atk           = max(0, min(99, (int)($_POST['attack'] ?? 5)));
                $def           = max(0, min(99, (int)($_POST['defence'] ?? 2)));
                $abType        = strtolower(trim((string)($_POST['ability_type'] ?? 'none')));
                $abName        = trim((string)($_POST['ability_name'] ?? '')) ?: 'None';
                $abDesc        = trim((string)($_POST['ability_desc'] ?? ''));
                $imgUrl        = trim((string)($_POST['image_url'] ?? '')) ?: 'https://cdn-icons-png.flaticon.com/512/3819/3819284.png';

                if (!in_array($type, $allowedTypes, true)) $type = 'fire';
                if (!in_array($rarity, $allowedRarities, true)) $rarity = 'bronze';
                if (!in_array($abType, $allowedAbilities, true)) $abType = 'none';

                $price = getCardPriceByRarity($rarity);

                $modAtk        = max(-99, min(99, (int)($_POST['mod_atk'] ?? 0)));
                $modDef        = max(-99, min(99, (int)($_POST['mod_def'] ?? 0)));
                $modHp         = max(-99, min(99, (int)($_POST['mod_hp'] ?? 0)));

                $terrainAtk    = max(-99, min(99, (int)($_POST['terrain_atk'] ?? 0)));
                $terrainDef    = max(-99, min(99, (int)($_POST['terrain_def'] ?? 0)));
                $terrainHp     = max(-99, min(99, (int)($_POST['terrain_hp'] ?? 0)));
                $terrainTarget = strtolower(trim((string)($_POST['terrain_target'] ?? 'all')));

                if (!in_array($terrainTarget, $allowedTerrainTargets, true)) $terrainTarget = 'all';

                $legacyAbVal = max(0, min(99, (int)($_POST['ability_value'] ?? 0)));
                if ($abType === 'buff_same' && $modAtk === 0 && $modDef === 0 && $modHp === 0 && $legacyAbVal > 0) {
                    $modAtk = $legacyAbVal;
                } elseif ($abType === 'debuff_other' && $modAtk === 0 && $modDef === 0 && $modHp === 0 && $legacyAbVal > 0) {
                    $modAtk = -$legacyAbVal;
                }

                if ($abType === 'none') {
                    $modAtk = 0;
                    $modDef = 0;
                    $modHp  = 0;
                    $terrainAtk = 0;
                    $terrainDef = 0;
                    $terrainHp  = 0;
                    $abVal = 0;
                } elseif ($abType === 'terrain') {
                    $modAtk = 0;
                    $modDef = 0;
                    $modHp  = 0;
                    $abVal = max(abs($terrainAtk), abs($terrainDef), abs($terrainHp), $legacyAbVal);
                } else {
                    $terrainAtk = 0;
                    $terrainDef = 0;
                    $terrainHp  = 0;
                    $abVal = max(abs($modAtk), abs($modDef), abs($modHp), $legacyAbVal);
                }

                if ($name === '') {
                    $flashError = 'Ime karte je obvezno.';
                } elseif ($action === 'edit_card' && $cardId > 0) {
                    $sets = [
                        'name = ?', 'type = ?', 'rarity = ?', 'cost = ?',
                        'health = ?', 'attack = ?', 'defence = ?',
                        'ability_type = ?', 'ability_name = ?', 'image_url = ?'
                    ];
                    $params = [$name, $type, $rarity, $cost, $hp, $atk, $def, $abType, $abName, $imgUrl];

                    if ($hasAbValCol)         { $sets[] = 'ability_value = ?';  $params[] = $abVal; }
                    if ($hasAbDescCol)        { $sets[] = 'ability_desc = ?';   $params[] = $abDesc; }
                    if ($hasPriceCol)         { $sets[] = 'price = ?';          $params[] = $price; }
                    if ($hasModAtkCol)        { $sets[] = 'mod_atk = ?';        $params[] = $modAtk; }
                    if ($hasModDefCol)        { $sets[] = 'mod_def = ?';        $params[] = $modDef; }
                    if ($hasModHpCol)         { $sets[] = 'mod_hp = ?';         $params[] = $modHp; }
                    if ($hasTerrainAtkCol)    { $sets[] = 'terrain_atk = ?';    $params[] = $terrainAtk; }
                    if ($hasTerrainDefCol)    { $sets[] = 'terrain_def = ?';    $params[] = $terrainDef; }
                    if ($hasTerrainHpCol)     { $sets[] = 'terrain_hp = ?';     $params[] = $terrainHp; }
                    if ($hasTerrainTargetCol) { $sets[] = 'terrain_target = ?'; $params[] = $terrainTarget; }

                    $params[] = $cardId;
                    $upd = $pdo->prepare("UPDATE cards SET " . implode(', ', $sets) . " WHERE id = ?");
                    $upd->execute($params);
                    $flashSuccess = "Karta „{$name}“ (#{$cardId}) je bila posodobljena (refund: +" . getRefundByRarity($rarity) . "g).";
                } else {
                    $colsIns = ['name', 'type', 'rarity', 'cost', 'health', 'attack', 'defence', 'ability_type', 'ability_name', 'image_url'];
                    $params = [$name, $type, $rarity, $cost, $hp, $atk, $def, $abType, $abName, $imgUrl];

                    if ($hasAbValCol)         { $colsIns[] = 'ability_value';  $params[] = $abVal; }
                    if ($hasAbDescCol)        { $colsIns[] = 'ability_desc';   $params[] = $abDesc; }
                    if ($hasPriceCol)         { $colsIns[] = 'price';          $params[] = $price; }
                    if ($hasModAtkCol)        { $colsIns[] = 'mod_atk';        $params[] = $modAtk; }
                    if ($hasModDefCol)        { $colsIns[] = 'mod_def';        $params[] = $modDef; }
                    if ($hasModHpCol)         { $colsIns[] = 'mod_hp';         $params[] = $modHp; }
                    if ($hasTerrainAtkCol)    { $colsIns[] = 'terrain_atk';    $params[] = $terrainAtk; }
                    if ($hasTerrainDefCol)    { $colsIns[] = 'terrain_def';    $params[] = $terrainDef; }
                    if ($hasTerrainHpCol)     { $colsIns[] = 'terrain_hp';     $params[] = $terrainHp; }
                    if ($hasTerrainTargetCol) { $colsIns[] = 'terrain_target'; $params[] = $terrainTarget; }

                    $placeholders = implode(', ', array_fill(0, count($colsIns), '?'));
                    $ins = $pdo->prepare("INSERT INTO cards (" . implode(', ', $colsIns) . ") VALUES ({$placeholders})");
                    $ins->execute($params);
                    $newId = (int)$pdo->lastInsertId();
                    $flashSuccess = "Nova karta „{$name}“ (#{$newId}) je bila dodana (refund: +" . getRefundByRarity($rarity) . "g).";
                }
            } elseif ($action === 'delete_card') {
                $activeAdminTab = 'tabCards';
                $cardId = (int)($_POST['card_id'] ?? 0);
                if ($cardId <= 0) {
                    $flashError = 'Neveljaven ID karte za brisanje.';
                } else {
                    $stmt = $pdo->prepare("SELECT id, name FROM cards WHERE id = ?");
                    $stmt->execute([$cardId]);
                    $targetCard = $stmt->fetch();

                    if (!$targetCard) {
                        $flashError = 'Izbrana karta ne obstaja.';
                    } else {
                        foreach (['user_deck', 'user_cards'] as $relTable) {
                            try {
                                $pdo->prepare("DELETE FROM {$relTable} WHERE card_id = ?")->execute([$cardId]);
                            } catch (Throwable $ignored) {
                            }
                        }
                        $del = $pdo->prepare("DELETE FROM cards WHERE id = ?");
                        $del->execute([$cardId]);
                        $flashSuccess = "Karta „{$targetCard['name']}“ (#{$cardId}) je bila trajno izbrisana.";
                    }
                }
            } elseif ($action === 'edit_account') {
                $activeAdminTab = 'tabUsers';
                $targetId = (int)($_POST['user_id'] ?? 0);
                $newUsername = trim(preg_replace('/\s+/', ' ', (string)($_POST['username'] ?? '')));

                if ($targetId <= 0) {
                    $flashError = 'Izbran račun ni veljaven.';
                } elseif ($newUsername === '') {
                    $flashError = 'Uporabniško ime ne sme biti prazno.';
                } else {
                    $uStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
                    $uStmt->execute([$targetId]);
                    $targetUser = $uStmt->fetch();

                    if (!$targetUser) {
                        $flashError = 'Uporabniški račun ni bil najden.';
                    } else {
                        $sets = ['username = ?'];
                        $params = [$newUsername];

                        if ($hasAvatarCol) {
                            $newAvatar = trim((string)($_POST['avatar'] ?? ''));
                            if ($newAvatar === '') {
                                $newAvatar = 'assets/images/avatars/default.png';
                            }
                            $sets[] = 'avatar = ?';
                            $params[] = $newAvatar;
                        }

                        if ($hasGoldCol) {
                            $newGold = max(0, (int)($_POST['gold'] ?? 0));
                            $sets[] = 'gold = ?';
                            $params[] = $newGold;
                        }

                        if ($hasWinsCol) {
                            $newWins = max(0, (int)($_POST['wins'] ?? 0));
                            $sets[] = 'wins = ?';
                            $params[] = $newWins;
                        }

                        if ($hasIsAiCol) {
                            $newIsAi = !empty($_POST['is_ai']) ? 1 : 0;
                            $sets[] = 'is_ai = ?';
                            $params[] = $newIsAi;
                        }

                        if ($hasIsAdminCol) {
                            $newIsAdmin = !empty($_POST['is_admin']) ? 1 : 0;
                            if ($targetId === (int)$user['id'] && $newIsAdmin === 0) {
                                $newIsAdmin = 1;
                            }
                            $sets[] = 'is_admin = ?';
                            $params[] = $newIsAdmin;
                        }

                        if ($hasActiveDeckSlotCol) {
                            $newSlot = max(1, min(3, (int)($_POST['active_deck_slot'] ?? 1)));
                            $sets[] = 'active_deck_slot = ?';
                            $params[] = $newSlot;
                        }

                        $extraPosted = $_POST['extra_fields'] ?? [];
                        if (is_array($extraPosted)) {
                            foreach ($extraEditableUserCols as $exCol) {
                                if (!array_key_exists($exCol, $extraPosted)) {
                                    continue;
                                }
                                $rawVal = $extraPosted[$exCol];
                                if (is_array($rawVal)) {
                                    continue;
                                }
                                $trimmedVal = trim((string)$rawVal);
                                if ($trimmedVal === '' && array_key_exists($exCol, $targetUser) && $targetUser[$exCol] === null) {
                                    $sets[] = "`{$exCol}` = NULL";
                                } elseif (is_numeric($trimmedVal) && preg_match('/^-?\d+$/', $trimmedVal)) {
                                    $sets[] = "`{$exCol}` = ?";
                                    $params[] = (int)$trimmedVal;
                                } elseif (is_numeric($trimmedVal)) {
                                    $sets[] = "`{$exCol}` = ?";
                                    $params[] = (float)$trimmedVal;
                                } else {
                                    $sets[] = "`{$exCol}` = ?";
                                    $params[] = $trimmedVal;
                                }
                            }
                        }

                        $params[] = $targetId;
                        $upd = $pdo->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?");
                        $upd->execute($params);

                        if ($targetId === (int)$user['id']) {
                            $user = getCurrentUser($pdo);
                        }
                        $flashSuccess = "Podatki za račun „{$newUsername}“ (#{$targetId}) so bili uspešno shranjeni.";
                    }
                }
            } elseif ($action === 'change_password') {
                $activeAdminTab = 'tabUsers';
                $targetId = (int)($_POST['user_id'] ?? 0);
                $newPassword = (string)($_POST['new_password'] ?? '');

                if ($targetId <= 0) {
                    $flashError = 'Izbran račun ne obstaja.';
                } elseif (mb_strlen($newPassword) < 4) {
                    $flashError = 'Novo geslo mora imeti vsaj 4 znake.';
                } else {
                    $stmt = $pdo->prepare("SELECT id, username FROM users WHERE id = ?");
                    $stmt->execute([$targetId]);
                    $targetUser = $stmt->fetch();

                    if (!$targetUser) {
                        $flashError = 'Uporabniški račun ni bil najden.';
                    } else {
                        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                        $upd = $pdo->prepare("UPDATE users SET {$passCol} = ? WHERE id = ?");
                        $upd->execute([$hash, $targetId]);
                        $flashSuccess = "Geslo za račun „{$targetUser['username']}“ (#{$targetId}) je bilo uspešno posodobljeno.";
                    }
                }
            } elseif ($action === 'delete_account') {
                $activeAdminTab = 'tabUsers';
                $targetId = (int)($_POST['user_id'] ?? 0);

                if ($targetId <= 0) {
                    $flashError = 'Izbran račun za brisanje ni veljaven.';
                } elseif ($targetId === (int)$user['id']) {
                    $flashError = 'Svojega trenutno prijavljenega admin računa ne moreš izbrisati.';
                } else {
                    $stmt = $pdo->prepare("SELECT id, username FROM users WHERE id = ?");
                    $stmt->execute([$targetId]);
                    $targetUser = $stmt->fetch();

                    if (!$targetUser) {
                        $flashError = 'Račun za brisanje ne obstaja.';
                    } else {
                        foreach (['user_deck', 'user_cards', 'user_deck_names'] as $relTable) {
                            try {
                                $pdo->prepare("DELETE FROM {$relTable} WHERE user_id = ?")->execute([$targetId]);
                            } catch (Throwable $ignored) {
                            }
                        }

                        $del = $pdo->prepare("DELETE FROM users WHERE id = ?");
                        $del->execute([$targetId]);
                        $flashSuccess = "Račun „{$targetUser['username']}“ (#{$targetId}) je bil trajno izbrisan.";
                    }
                }
            }
        } catch (Throwable $e) {
            $flashError = 'Napaka pri izvedbi dejanja: ' . $e->getMessage();
        }
    }
}

$cards = [];
try {
    $cq = $pdo->query("SELECT * FROM cards ORDER BY id DESC");
    $cards = $cq->fetchAll();
} catch (Throwable $e) {
    $flashError = $flashError ?: ('Napaka pri branju kart: ' . $e->getMessage());
}

$users = [];
try {
    $q = $pdo->query("SELECT * FROM users ORDER BY id ASC");
    $users = $q->fetchAll();
} catch (Throwable $e) {
    $flashError = $flashError ?: ('Napaka pri branju uporabnikov: ' . $e->getMessage());
}

$totalCards = count($cards);
$totalAccounts = count($users);
$aiCount = 0;
$adminCount = 0;
foreach ($users as $u) {
    if (!empty($u['is_ai']) || stripos((string)($u['username'] ?? ''), 'bot') !== false || stripos((string)($u['username'] ?? ''), 'ai') === 0) {
        $aiCount++;
    }
    if (!empty($u['is_admin'])) {
        $adminCount++;
    }
}

require_once 'includes/header.php';
?>
<style>
    :root {
        --bg-page: #060911;
        --bg-surface: #0c111d;
        --bg-subtle: #080b14;
        --bg-input: #05080f;
        --border-color: rgba(255, 255, 255, 0.09);
        --border-soft: rgba(255, 255, 255, 0.06);
        --text-primary: #f1f5f9;
        --text-secondary: #94a3b8;
        --text-muted: #64748b;
        --accent-amber: #fbbf24;
        --accent-amber-bg: rgba(251, 191, 36, 0.12);
        --accent-blue: #38bdf8;
        --accent-blue-hover: #0284c7;
        --accent-emerald: #34d399;
        --accent-rose: #f87171;
        --shadow-sm: 0 6px 18px rgba(0, 0, 0, 0.45);
        --shadow-md: 0 14px 34px rgba(0, 0, 0, 0.68);
    }

    body {
        background: var(--bg-page);
        color: var(--text-primary);
    }

    .admin-shell {
        max-width: 1380px;
        margin: 8px auto 48px;
        padding: 0 12px;
        box-sizing: border-box;
    }

    .admin-header-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        background: var(--bg-surface);
        border: 1px solid var(--border-color);
        border-radius: 18px;
        padding: 20px 24px;
        margin-bottom: 20px;
        box-shadow: var(--shadow-md);
    }

    .admin-title-group h1 {
        margin: 0 0 4px;
        font-family: 'Cinzel', serif;
        font-size: 1.55rem;
        color: var(--accent-amber);
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .admin-title-group p {
        margin: 0;
        font-size: 0.9rem;
        color: var(--text-secondary);
    }

    .btn-ui {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        padding: 9px 15px;
        border-radius: 10px;
        font-size: 0.86rem;
        font-weight: 700;
        text-decoration: none;
        border: 1px solid var(--border-color);
        background: #111827;
        color: var(--text-primary);
        cursor: pointer;
        transition: all 0.15s ease;
    }

    .btn-ui:hover {
        background: #1a2336;
        border-color: rgba(251, 191, 36, 0.35);
        transform: translateY(-1px);
    }

    .btn-ui.primary {
        background: rgba(56, 189, 248, 0.16);
        border-color: rgba(56, 189, 248, 0.45);
        color: #bae6fd;
    }

    .btn-ui.primary:hover {
        background: rgba(56, 189, 248, 0.28);
    }

    .btn-ui.amber {
        background: linear-gradient(135deg, #d97706, #b45309);
        border-color: rgba(251, 191, 36, 0.5);
        color: #fffbeb;
    }

    .btn-ui.amber:hover {
        filter: brightness(1.08);
    }

    .btn-ui.danger {
        background: rgba(239, 68, 68, 0.15);
        border-color: rgba(248, 113, 113, 0.4);
        color: #fca5a5;
    }

    .btn-ui.danger:hover:not(:disabled) {
        background: rgba(239, 68, 68, 0.32);
        border-color: var(--accent-rose);
        color: #ffffff;
    }

    .btn-ui:disabled {
        opacity: 0.4;
        cursor: not-allowed;
        transform: none;
    }

    .btn-sm {
        padding: 6px 11px;
        font-size: 0.8rem;
        border-radius: 8px;
    }

    .admin-stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 14px;
        margin-bottom: 20px;
    }

    .admin-stat-card {
        background: var(--bg-surface);
        border: 1px solid var(--border-soft);
        border-radius: 16px;
        padding: 16px 18px;
        display: flex;
        align-items: center;
        gap: 14px;
        box-shadow: var(--shadow-sm);
    }

    .admin-stat-icon {
        width: 46px;
        height: 46px;
        border-radius: 12px;
        display: grid;
        place-items: center;
        background: var(--accent-amber-bg);
        color: var(--accent-amber);
        font-size: 1.15rem;
        flex-shrink: 0;
    }

    .admin-stat-icon.blue {
        background: rgba(56, 189, 248, 0.14);
        color: var(--accent-blue);
    }

    .admin-stat-icon.emerald {
        background: rgba(52, 211, 153, 0.14);
        color: var(--accent-emerald);
    }

    .admin-stat-label {
        font-size: 0.76rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: var(--text-muted);
    }

    .admin-stat-value {
        font-size: 1.4rem;
        font-weight: 800;
        color: var(--text-primary);
        margin-top: 2px;
    }

    .admin-alert {
        padding: 13px 18px;
        border-radius: 12px;
        margin-bottom: 18px;
        font-size: 0.92rem;
        font-weight: 600;
        display: flex;
        align-items: center;
        gap: 10px;
        box-shadow: var(--shadow-sm);
    }

    .admin-alert.success {
        background: rgba(6, 78, 59, 0.45);
        border: 1px solid rgba(52, 211, 153, 0.45);
        color: #a7f3d0;
    }

    .admin-alert.error {
        background: rgba(127, 29, 29, 0.45);
        border: 1px solid rgba(248, 113, 113, 0.5);
        color: #fecaca;
    }

    .admin-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 18px;
    }

    .admin-tab-btn {
        padding: 10px 18px;
        border-radius: 12px;
        border: 1px solid var(--border-color);
        background: var(--bg-surface);
        color: var(--text-secondary);
        font-size: 0.9rem;
        font-weight: 700;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        box-shadow: var(--shadow-sm);
        transition: all 0.15s ease;
    }

    .admin-tab-btn:hover {
        color: var(--text-primary);
        border-color: rgba(251, 191, 36, 0.3);
    }

    .admin-tab-btn.active {
        background: rgba(251, 191, 36, 0.16);
        border-color: rgba(251, 191, 36, 0.55);
        color: #fde68a;
    }

    .tab-section {
        display: none;
    }

    .tab-section.active {
        display: block;
    }

    .cards-workspace,
    .users-workspace {
        display: grid;
        grid-template-columns: 400px minmax(0, 1fr);
        gap: 20px;
        align-items: start;
    }

    .admin-panel {
        background: var(--bg-surface);
        border: 1px solid var(--border-color);
        border-radius: 18px;
        overflow: hidden;
        box-shadow: var(--shadow-md);
        min-width: 0;
    }

    .admin-panel-sticky {
        position: sticky;
        top: 18px;
    }

    .admin-panel-head {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 16px 20px;
        background: var(--bg-subtle);
        border-bottom: 1px solid var(--border-soft);
    }

    .admin-panel-head h2 {
        margin: 0;
        font-size: 1.05rem;
        font-weight: 800;
        color: var(--text-primary);
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .panel-body {
        padding: 20px;
    }

    .form-grid-2 {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }

    .form-grid-3 {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 10px;
    }

    .form-field {
        display: flex;
        flex-direction: column;
        gap: 5px;
        margin-bottom: 12px;
    }

    .form-field label {
        font-size: 0.78rem;
        font-weight: 700;
        color: var(--text-secondary);
    }

    .checkbox-row {
        display: flex;
        flex-wrap: wrap;
        gap: 16px;
        margin-bottom: 14px;
    }

    .checkbox-label {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        font-size: 0.84rem;
        font-weight: 700;
        color: var(--text-primary);
        cursor: pointer;
    }

    .ability-subbox {
        background: var(--bg-subtle);
        border: 1px solid rgba(251, 191, 36, 0.22);
        border-radius: 12px;
        padding: 12px;
        margin-bottom: 14px;
    }

    .ability-subbox-title {
        font-size: 0.78rem;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: var(--accent-amber);
        margin-bottom: 10px;
        display: flex;
        align-items: center;
        gap: 6px;
    }

    .light-input {
        width: 100%;
        padding: 9px 11px;
        border-radius: 9px;
        border: 1px solid var(--border-color);
        background: var(--bg-input);
        color: var(--text-primary);
        font-family: inherit;
        font-size: 0.88rem;
        box-sizing: border-box;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }

    .light-input:focus {
        outline: none;
        border-color: var(--accent-amber);
        box-shadow: 0 0 0 3px rgba(251, 191, 36, 0.14);
    }

    .card-live-preview {
        display: flex;
        align-items: center;
        gap: 14px;
        padding: 12px;
        border-radius: 12px;
        background: var(--bg-subtle);
        border: 1px dashed rgba(251, 191, 36, 0.35);
        margin-bottom: 16px;
    }

    .card-live-preview img {
        width: 64px;
        height: 82px;
        border-radius: 10px;
        object-fit: cover;
        border: 1px solid var(--border-color);
        background: var(--bg-input);
        flex-shrink: 0;
    }

    .user-live-preview img {
        width: 56px;
        height: 56px;
        border-radius: 14px;
        object-fit: cover;
        border: 1px solid rgba(251, 191, 36, 0.4);
        background: var(--bg-input);
        flex-shrink: 0;
    }

    .preview-title {
        font-weight: 800;
        font-size: 0.96rem;
        color: var(--text-primary);
    }

    .preview-meta {
        font-size: 0.78rem;
        color: var(--text-secondary);
        margin-top: 2px;
    }

    .preview-stats {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 6px;
        font-size: 0.78rem;
        font-weight: 700;
    }

    .stat-chip {
        padding: 2px 8px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.08);
        color: var(--text-primary);
    }

    .filter-controls {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .admin-filter-input {
        min-width: 170px;
        padding: 8px 12px;
        border-radius: 10px;
        border: 1px solid var(--border-color);
        background: var(--bg-input);
        color: var(--text-primary);
        font-size: 0.85rem;
    }

    .admin-filter-input:focus {
        outline: none;
        border-color: var(--accent-amber);
    }

    .admin-table-wrap {
        width: 100%;
        overflow-x: auto;
    }

    table.admin-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.85rem;
    }

    table.admin-table th {
        text-align: left;
        padding: 11px 12px;
        font-size: 0.73rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: var(--text-secondary);
        background: var(--bg-subtle);
        border-bottom: 1px solid var(--border-color);
        white-space: nowrap;
    }

    table.admin-table td {
        padding: 10px 12px;
        border-bottom: 1px solid var(--border-soft);
        vertical-align: middle;
    }

    table.admin-table tbody tr:hover {
        background: rgba(255, 255, 255, 0.025);
    }

    .card-thumb {
        width: 42px;
        height: 54px;
        border-radius: 8px;
        object-fit: cover;
        border: 1px solid var(--border-color);
        background: var(--bg-input);
    }

    .badge-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 8px;
        border-radius: 999px;
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
        background: rgba(255, 255, 255, 0.07);
        color: #cbd5e1;
        border: 1px solid rgba(255, 255, 255, 0.12);
    }

    .badge-pill.gold {
        background: rgba(180, 83, 9, 0.28);
        color: #fde68a;
        border-color: rgba(251, 191, 36, 0.42);
    }

    .badge-pill.diamond {
        background: rgba(14, 116, 144, 0.28);
        color: #7dd3fc;
        border-color: rgba(56, 189, 248, 0.42);
    }

    .badge-pill.ai {
        background: rgba(14, 116, 144, 0.25);
        color: #7dd3fc;
        border-color: rgba(56, 189, 248, 0.35);
    }

    .badge-pill.admin {
        background: rgba(180, 83, 9, 0.28);
        color: #fde68a;
        border-color: rgba(251, 191, 36, 0.4);
    }

    .user-identity {
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .user-identity img {
        width: 36px;
        height: 36px;
        border-radius: 10px;
        object-fit: cover;
        border: 1px solid rgba(251, 191, 36, 0.35);
        background: var(--bg-input);
    }

    .row-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px;
    }

    .pw-form {
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .pw-input {
        width: 130px;
        padding: 6px 9px;
        border-radius: 8px;
        border: 1px solid var(--border-color);
        background: var(--bg-input);
        color: var(--text-primary);
        font-size: 0.8rem;
    }

    .pw-input:focus {
        outline: none;
        border-color: var(--accent-amber);
    }

    @media (max-width: 1024px) {
        .cards-workspace,
        .users-workspace {
            grid-template-columns: 1fr;
        }
        .admin-panel-sticky {
            position: static;
        }
    }
</style>

<div class="admin-shell">
    <div class="admin-header-bar">
        <div class="admin-title-group">
            <h1><i class="fa-solid fa-crown"></i> Admin Control Center</h1>
            <p>Upravljanje kart, igralcev, AI botov in gesel v Aether Clash</p>
        </div>
    </div>

    <div class="admin-stats-grid">
        <div class="admin-stat-card">
            <div class="admin-stat-icon"><i class="fa-solid fa-wand-sparkles"></i></div>
            <div>
                <div class="admin-stat-label">Skupaj kart</div>
                <div class="admin-stat-value"><?= (int)$totalCards ?></div>
            </div>
        </div>
        <div class="admin-stat-card">
            <div class="admin-stat-icon blue"><i class="fa-solid fa-users"></i></div>
            <div>
                <div class="admin-stat-label">Vsi računi</div>
                <div class="admin-stat-value"><?= (int)$totalAccounts ?></div>
            </div>
        </div>
        <div class="admin-stat-card">
            <div class="admin-stat-icon emerald"><i class="fa-solid fa-robot"></i></div>
            <div>
                <div class="admin-stat-label">AI Boti</div>
                <div class="admin-stat-value"><?= (int)$aiCount ?></div>
            </div>
        </div>
        <div class="admin-stat-card">
            <div class="admin-stat-icon"><i class="fa-solid fa-crown"></i></div>
            <div>
                <div class="admin-stat-label">Admini</div>
                <div class="admin-stat-value"><?= (int)$adminCount ?></div>
            </div>
        </div>
    </div>

    <?php if ($flashSuccess !== ''): ?>
        <div class="admin-alert success">
            <i class="fa-solid fa-circle-check"></i>
            <span><?= htmlspecialchars($flashSuccess) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($flashError !== ''): ?>
        <div class="admin-alert error">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <span><?= htmlspecialchars($flashError) ?></span>
        </div>
    <?php endif; ?>

    <div class="admin-tabs">
        <button type="button" class="admin-tab-btn <?= $activeAdminTab === 'tabCards' ? 'active' : '' ?>" data-tab="tabCards" onclick="switchAdminTab('tabCards', this)">
            <i class="fa-solid fa-wand-magic-sparkles"></i> Upravljanje kart (<?= (int)$totalCards ?>)
        </button>
        <button type="button" class="admin-tab-btn <?= $activeAdminTab === 'tabUsers' ? 'active' : '' ?>" data-tab="tabUsers" onclick="switchAdminTab('tabUsers', this)">
            <i class="fa-solid fa-user-gear"></i> Uporabniki &amp; AI Boti (<?= (int)$totalAccounts ?>)
        </button>
    </div>

    <!-- ZAVIHEK 1: UPRAVLJANJE KART -->
    <div id="tabCards" class="tab-section <?= $activeAdminTab === 'tabCards' ? 'active' : '' ?>">
        <div class="cards-workspace">
            <section class="admin-panel admin-panel-sticky">
                <div class="admin-panel-head">
                    <h2 id="cardEditorTitle"><i class="fa-solid fa-circle-plus"></i> Dodaj novo karto</h2>
                    <button type="button" class="btn-ui btn-sm" onclick="resetCardEditor()">
                        <i class="fa-solid fa-eraser"></i> Nova
                    </button>
                </div>

                <div class="panel-body">
                    <div class="card-live-preview">
                        <img id="prevCardImg" src="https://cdn-icons-png.flaticon.com/512/3819/3819284.png" alt="Predogled">
                        <div>
                            <div class="preview-title" id="prevCardName">Ime nove karte</div>
                            <div class="preview-meta" id="prevCardMeta">FIRE • BRONZE • Cena 2 • Refund +100g</div>
                            <div class="preview-stats">
                                <span class="stat-chip" id="prevCardHp">❤️ 12</span>
                                <span class="stat-chip" id="prevCardAtk">⚔️ 6</span>
                                <span class="stat-chip" id="prevCardDef">🛡️ 2</span>
                            </div>
                        </div>
                    </div>

                    <form method="POST" id="cardEditorForm">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" id="cardActionInput" value="add_card">
                        <input type="hidden" name="card_id" id="cardIdInput" value="0">
                        <input type="hidden" name="ability_value" id="cAbVal" value="0">

                        <div class="form-field">
                            <label for="cName">Ime karte</label>
                            <input type="text" name="name" id="cName" class="light-input" required placeholder="npr. Flame Warden">
                        </div>

                        <div class="form-grid-2">
                            <div class="form-field">
                                <label for="cType">Element / Tip</label>
                                <select name="type" id="cType" class="light-input">
                                    <?php foreach ($allowedTypes as $t): ?>
                                        <option value="<?= $t ?>" <?= $t === 'fire' ? 'selected' : '' ?>><?= strtoupper($t) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-field">
                                <label for="cRarity">Redkost</label>
                                <select name="rarity" id="cRarity" class="light-input">
                                    <?php foreach ($allowedRarities as $r): ?>
                                        <option value="<?= $r ?>" <?= $r === 'bronze' ? 'selected' : '' ?>><?= strtoupper($r) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="form-field">
                            <label for="cCost">Cena (Aether 0–10)</label>
                            <input type="number" name="cost" id="cCost" class="light-input" value="2" min="0" max="10" required>
                        </div>

                        <div class="form-grid-3">
                            <div class="form-field">
                                <label for="cHp">HP</label>
                                <input type="number" name="health" id="cHp" class="light-input" value="12" min="1" max="99" required>
                            </div>
                            <div class="form-field">
                                <label for="cAtk">ATK</label>
                                <input type="number" name="attack" id="cAtk" class="light-input" value="6" min="0" max="99" required>
                            </div>
                            <div class="form-field">
                                <label for="cDef">DEF</label>
                                <input type="number" name="defence" id="cDef" class="light-input" value="2" min="0" max="99" required>
                            </div>
                        </div>

                        <div class="form-grid-2">
                            <div class="form-field">
                                <label for="cAbType">Tip sposobnosti</label>
                                <select name="ability_type" id="cAbType" class="light-input">
                                    <option value="none">None (brez)</option>
                                    <option value="buff_same">Buff (isti tip na polju)</option>
                                    <option value="debuff_other">Debuff (drugi tipi na polju)</option>
                                    <option value="terrain">Terrain Shift (na začetku poteze)</option>
                                </select>
                            </div>
                            <div class="form-field">
                                <label for="cAbName">Ime sposobnosti</label>
                                <input type="text" name="ability_name" id="cAbName" class="light-input" placeholder="npr. Inferno Aura">
                            </div>
                        </div>

                        <div id="buffDebuffBox" class="ability-subbox" style="display:none;">
                            <div class="ability-subbox-title">
                                <i class="fa-solid fa-sliders"></i> Buff / Debuff na polju (trajno, tudi po uničenju)
                            </div>
                            <div class="form-grid-3">
                                <div class="form-field" style="margin-bottom:0;">
                                    <label for="cModAtk">Attack (+/-)</label>
                                    <input type="number" name="mod_atk" id="cModAtk" class="light-input" value="0" min="-99" max="99">
                                </div>
                                <div class="form-field" style="margin-bottom:0;">
                                    <label for="cModDef">Defence (+/-)</label>
                                    <input type="number" name="mod_def" id="cModDef" class="light-input" value="0" min="-99" max="99">
                                </div>
                                <div class="form-field" style="margin-bottom:0;">
                                    <label for="cModHp">Health (+/-)</label>
                                    <input type="number" name="mod_hp" id="cModHp" class="light-input" value="0" min="-99" max="99">
                                </div>
                            </div>
                        </div>

                        <div id="terrainShiftBox" class="ability-subbox" style="display:none;">
                            <div class="ability-subbox-title">
                                <i class="fa-solid fa-mountain-sun"></i> Terrain Shift — ob začetku vsake poteze
                            </div>
                            <div class="form-field">
                                <label for="cTerrainTarget">Na katere karte na polju vpliva?</label>
                                <select name="terrain_target" id="cTerrainTarget" class="light-input">
                                    <option value="all">Vse karte na polju</option>
                                    <option value="same_type">Samo karte istega tipa kot karta</option>
                                    <option value="other_type">Samo karte drugih tipov</option>
                                </select>
                            </div>
                            <div class="form-grid-3">
                                <div class="form-field" style="margin-bottom:0;">
                                    <label for="cTerrainHp">Health (+/-)</label>
                                    <input type="number" name="terrain_hp" id="cTerrainHp" class="light-input" value="0" min="-99" max="99">
                                </div>
                                <div class="form-field" style="margin-bottom:0;">
                                    <label for="cTerrainDef">Defence (+/-)</label>
                                    <input type="number" name="terrain_def" id="cTerrainDef" class="light-input" value="0" min="-99" max="99">
                                </div>
                                <div class="form-field" style="margin-bottom:0;">
                                    <label for="cTerrainAtk">Attack (+/-)</label>
                                    <input type="number" name="terrain_atk" id="cTerrainAtk" class="light-input" value="0" min="-99" max="99">
                                </div>
                            </div>
                        </div>

                        <div class="form-field">
                            <label for="cAbDesc">Opis sposobnosti</label>
                            <input type="text" name="ability_desc" id="cAbDesc" class="light-input" placeholder="Kratek opis učinka sposobnosti...">
                        </div>

                        <div class="form-field">
                            <label for="cImg">Slika karte (URL ali pot)</label>
                            <input type="text" name="image_url" id="cImg" class="light-input" value="https://cdn-icons-png.flaticon.com/512/3819/3819284.png" required>
                        </div>

                        <button type="submit" class="btn-ui amber" id="cardSaveBtn" style="width:100%; padding:11px;">
                            <i class="fa-solid fa-plus"></i> Dodaj karto v bazo
                        </button>
                    </form>
                </div>
            </section>

            <!-- Tabela vseh kart -->
            <section class="admin-panel">
                <div class="admin-panel-head">
                    <h2><i class="fa-solid fa-layer-group"></i> Vse karte v igri (<?= (int)$totalCards ?>)</h2>
                    <div class="filter-controls">
                        <input type="text" id="cardSearchInput" class="admin-filter-input" placeholder="Išči karto po imenu ali sposobnosti...">
                        <select id="cardTypeFilter" class="admin-filter-input" style="min-width:120px;">
                            <option value="all">Vsi tipi</option>
                            <?php foreach ($allowedTypes as $t): ?>
                                <option value="<?= $t ?>"><?= strtoupper($t) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select id="cardRarityFilter" class="admin-filter-input" style="min-width:130px;">
                            <option value="all">Vse redkosti</option>
                            <?php foreach ($allowedRarities as $r): ?>
                                <option value="<?= $r ?>"><?= strtoupper($r) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select id="cardAbilityFilter" class="admin-filter-input" style="min-width:140px;">
                            <option value="all">Ability: Vse</option>
                            <option value="has_ability">Ima ability</option>
                            <option value="no_ability">Brez ability</option>
                        </select>
                        <button type="button" class="btn-ui btn-sm" onclick="resetCardFilters()" title="Počisti filtre">
                            <i class="fa-solid fa-rotate-left"></i> Ponastavi
                        </button>
                    </div>
                </div>

                <div class="admin-table-wrap">
                    <table class="admin-table" id="cardsTable">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Slika</th>
                                <th>Karta &amp; Sposobnost</th>
                                <th>Tip</th>
                                <th>Redkost</th>
                                <th>Statistike</th>
                                <th>Dejanja</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($cards as $c): ?>
                            <?php
                                $cId = (int)$c['id'];
                                $cName = (string)($c['name'] ?? '');
                                $cType = strtolower((string)($c['type'] ?? 'neutral'));
                                $cRarity = strtolower((string)($c['rarity'] ?? 'bronze'));
                                $abType = (string)($c['ability_type'] ?? 'none');
                                $abName = (string)($c['ability_name'] ?? '');
                                $hasAbility = ($abType !== '' && strtolower($abType) !== 'none') ? '1' : '0';
                                $rowRefund = getRefundByRarity($cRarity);

                                $mAtk = (int)($c['mod_atk'] ?? 0);
                                $mDef = (int)($c['mod_def'] ?? 0);
                                $mHp  = (int)($c['mod_hp'] ?? 0);
                                $tAtk = (int)($c['terrain_atk'] ?? 0);
                                $tDef = (int)($c['terrain_def'] ?? 0);
                                $tHp  = (int)($c['terrain_hp'] ?? 0);
                                $tTgt = (string)($c['terrain_target'] ?? 'all');

                                $effectParts = [];
                                if (strtolower($abType) === 'terrain') {
                                    if ($tHp !== 0)  $effectParts[] = ($tHp > 0 ? "+{$tHp}" : "{$tHp}") . " HP/turn";
                                    if ($tDef !== 0) $effectParts[] = ($tDef > 0 ? "+{$tDef}" : "{$tDef}") . " DEF/turn";
                                    if ($tAtk !== 0) $effectParts[] = ($tAtk > 0 ? "+{$tAtk}" : "{$tAtk}") . " ATK/turn";
                                    $effectParts[] = "cilj: {$tTgt}";
                                } elseif ($hasAbility === '1') {
                                    if ($mAtk !== 0) $effectParts[] = ($mAtk > 0 ? "+{$mAtk}" : "{$mAtk}") . " ATK";
                                    if ($mDef !== 0) $effectParts[] = ($mDef > 0 ? "+{$mDef}" : "{$mDef}") . " DEF";
                                    if ($mHp !== 0)  $effectParts[] = ($mHp > 0 ? "+{$mHp}" : "{$mHp}") . " HP";
                                }

                                $cJson = htmlspecialchars(json_encode($c, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                $searchStr = strtolower($cId . ' ' . $cName . ' ' . $cType . ' ' . $cRarity . ' ' . $abName . ' ' . implode(' ', $effectParts));
                            ?>
                            <tr data-card-search="<?= htmlspecialchars($searchStr) ?>"
                                data-card-type="<?= htmlspecialchars($cType) ?>"
                                data-card-rarity="<?= htmlspecialchars($cRarity) ?>"
                                data-has-ability="<?= $hasAbility ?>">
                                <td><strong>#<?= $cId ?></strong></td>
                                <td>
                                    <img src="<?= htmlspecialchars($c['image_url'] ?? '') ?>" alt="<?= htmlspecialchars($cName) ?>" class="card-thumb">
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars($cName) ?></strong>
                                    <span style="font-size:0.75rem; color:#fde68a; margin-left:6px;">(5/5: +<?= $rowRefund ?>g)</span>
                                    <?php if ($hasAbility === '1'): ?>
                                        <div style="font-size:0.78rem; color:#7dd3fc; margin-top:2px;">
                                            ✨ <?= htmlspecialchars($abName) ?> (<?= htmlspecialchars($abType) ?>)
                                            <?php if (!empty($effectParts)): ?>
                                                <span style="color:#fde68a;">[<?= htmlspecialchars(implode(', ', $effectParts)) ?>]</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge-pill"><?= strtoupper(htmlspecialchars($cType)) ?></span></td>
                                <td>
                                    <span class="badge-pill <?= $cRarity === 'gold' ? 'gold' : ($cRarity === 'diamond' ? 'diamond' : '') ?>">
                                        <?= strtoupper(htmlspecialchars($cRarity)) ?>
                                    </span>
                                </td>
                                <td style="white-space:nowrap; font-weight:600;">
                                    ⚡ <?= (int)($c['cost'] ?? 0) ?> &nbsp;
                                    ❤️ <?= (int)($c['health'] ?? 0) ?> &nbsp;
                                    ⚔️ <?= (int)($c['attack'] ?? 0) ?> &nbsp;
                                    🛡️ <?= (int)($c['defence'] ?? 0) ?>
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <button type="button" class="btn-ui btn-sm" onclick='editCardRow(<?= $cJson ?>)'>
                                            <i class="fa-solid fa-pen"></i> Uredi
                                        </button>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Ali res želiš trajno izbrisati karto „<?= htmlspecialchars(addslashes($cName)) ?>“ (#<?= $cId ?>)?');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_card">
                                            <input type="hidden" name="card_id" value="<?= $cId ?>">
                                            <button type="submit" class="btn-ui danger btn-sm">
                                                <i class="fa-solid fa-trash"></i> Izbriši
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>

    <!-- ZAVIHEK 2: UPORABNIKI IN AI BOTI -->
    <div id="tabUsers" class="tab-section <?= $activeAdminTab === 'tabUsers' ? 'active' : '' ?>">
        <div class="users-workspace">
            <!-- Urejevalnik računa (uporabnik, AI bot, admin) -->
            <section class="admin-panel admin-panel-sticky">
                <div class="admin-panel-head">
                    <h2 id="userEditorTitle"><i class="fa-solid fa-user-pen"></i> Urejanje računa</h2>
                    <button type="button" class="btn-ui btn-sm" onclick="resetUserEditor()">
                        <i class="fa-solid fa-rotate-left"></i> Ponastavi
                    </button>
                </div>

                <div class="panel-body">
                    <div class="card-live-preview user-live-preview">
                        <img id="prevUserAvatar" src="assets/images/avatars/default.png" alt="Predogled avatarja">
                        <div>
                            <div class="preview-title" id="prevUserName">Izberi račun na desni</div>
                            <div class="preview-meta" id="prevUserMeta">Klikni „Uredi“ pri poljubnem uporabniku ali AI botu</div>
                            <div class="preview-stats">
                                <span class="stat-chip" id="prevUserGold">🪙 0 Gold</span>
                                <span class="stat-chip" id="prevUserWins">🏆 0 Zmag</span>
                            </div>
                        </div>
                    </div>

                    <form method="POST" id="userEditorForm">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="edit_account">
                        <input type="hidden" name="user_id" id="uIdInput" value="0">

                        <div class="form-field">
                            <label for="uUsername">Uporabniško ime</label>
                            <input type="text" name="username" id="uUsername" class="light-input" required placeholder="Izberi račun za urejanje...">
                        </div>

                        <?php if ($hasAvatarCol): ?>
                        <div class="form-field">
                            <label for="uAvatar">Slika računa / Avatar (URL ali pot)</label>
                            <input type="text" name="avatar" id="uAvatar" class="light-input" placeholder="assets/images/avatars/default.png">
                        </div>
                        <?php endif; ?>

                        <div class="form-grid-2">
                            <?php if ($hasGoldCol): ?>
                            <div class="form-field">
                                <label for="uGold">Gold</label>
                                <input type="number" name="gold" id="uGold" class="light-input" min="0" value="0">
                            </div>
                            <?php endif; ?>

                            <?php if ($hasWinsCol): ?>
                            <div class="form-field">
                                <label for="uWins">Zmage (Wins)</label>
                                <input type="number" name="wins" id="uWins" class="light-input" min="0" value="0">
                            </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($hasActiveDeckSlotCol): ?>
                        <div class="form-field">
                            <label for="uDeckSlot">Aktiven Deck Slot</label>
                            <select name="active_deck_slot" id="uDeckSlot" class="light-input">
                                <option value="1">Deck #1</option>
                                <option value="2">Deck #2</option>
                                <option value="3">Deck #3</option>
                            </select>
                        </div>
                        <?php endif; ?>

                        <?php if (!empty($extraEditableUserCols)): ?>
                        <div class="ability-subbox">
                            <div class="ability-subbox-title">
                                <i class="fa-solid fa-database"></i> Ostali podatki računa (tabela users)
                            </div>
                            <div class="form-grid-2">
                                <?php foreach ($extraEditableUserCols as $exCol): ?>
                                <div class="form-field" style="margin-bottom:0;">
                                    <label for="uExtra_<?= htmlspecialchars($exCol) ?>"><?= htmlspecialchars($exCol) ?></label>
                                    <input type="text"
                                           name="extra_fields[<?= htmlspecialchars($exCol) ?>]"
                                           id="uExtra_<?= htmlspecialchars($exCol) ?>"
                                           data-extra-col="<?= htmlspecialchars($exCol) ?>"
                                           class="light-input u-extra-input">
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="checkbox-row">
                            <?php if ($hasIsAiCol): ?>
                            <label class="checkbox-label">
                                <input type="checkbox" name="is_ai" id="uIsAi" value="1">
                                <span>AI Bot račun</span>
                            </label>
                            <?php endif; ?>

                            <?php if ($hasIsAdminCol): ?>
                            <label class="checkbox-label">
                                <input type="checkbox" name="is_admin" id="uIsAdmin" value="1">
                                <span>Admin pravice</span>
                            </label>
                            <?php endif; ?>
                        </div>

                        <button type="submit" class="btn-ui amber" id="userSaveBtn" style="width:100%; padding:11px;" disabled>
                            <i class="fa-solid fa-floppy-disk"></i> Shrani podatke računa
                        </button>
                    </form>
                </div>
            </section>

            <!-- Tabela vseh uporabnikov in AI botov -->
            <section class="admin-panel">
                <div class="admin-panel-head">
                    <h2><i class="fa-solid fa-user-gear"></i> All Registered Players &amp; AI Bots</h2>
                    <input type="text" id="accountSearch" class="admin-filter-input" placeholder="Išči po imenu, ID-ju ali vlogi...">
                </div>

                <div class="admin-table-wrap">
                    <table class="admin-table" id="accountsTable">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Račun</th>
                                <th>Vloga</th>
                                <th>Gold / Zmage</th>
                                <th>Spremeni geslo</th>
                                <th>Dejanja</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($users as $acc): ?>
                            <?php
                                $accId = (int)$acc['id'];
                                $accName = (string)($acc['username'] ?? 'User');
                                $accAvatar = (string)($acc['avatar'] ?? 'assets/images/avatars/default.png');
                                $isAi = !empty($acc['is_ai']) || stripos($accName, 'bot') !== false || stripos($accName, 'ai') === 0;
                                $isAdminAcc = !empty($acc['is_admin']);
                                $isSelf = ($accId === (int)$user['id']);
                                $goldVal = (int)($acc['gold'] ?? 0);
                                $winsVal = (int)($acc['wins'] ?? 0);
                                $searchBlob = strtolower($accId . ' ' . $accName . ' ' . ($isAi ? 'ai bot' : 'player') . ' ' . ($isAdminAcc ? 'admin' : ''));

                                $safeAcc = $acc;
                                unset($safeAcc['password'], $safeAcc['password_hash'], $safeAcc['pass_hash']);
                                $accJson = htmlspecialchars(json_encode($safeAcc, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                            ?>
                            <tr data-search="<?= htmlspecialchars($searchBlob) ?>">
                                <td><strong>#<?= $accId ?></strong></td>
                                <td>
                                    <div class="user-identity">
                                        <img src="<?= htmlspecialchars($accAvatar) ?>" alt="<?= htmlspecialchars($accName) ?>">
                                        <span><strong><?= htmlspecialchars($accName) ?></strong></span>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($isAdminAcc): ?>
                                        <span class="badge-pill admin"><i class="fa-solid fa-crown"></i> Admin</span>
                                    <?php endif; ?>
                                    <?php if ($isAi): ?>
                                        <span class="badge-pill ai"><i class="fa-solid fa-robot"></i> AI Bot</span>
                                    <?php elseif (!$isAdminAcc): ?>
                                        <span class="badge-pill"><i class="fa-solid fa-user"></i> Player</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span><i class="fa-solid fa-coins" style="color:#fbbf24;"></i> <?= $goldVal ?></span>
                                    &nbsp;&bull;&nbsp;
                                    <span><i class="fa-solid fa-trophy" style="color:#34d399;"></i> <?= $winsVal ?></span>
                                </td>
                                <td>
                                    <form method="POST" class="pw-form">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="change_password">
                                        <input type="hidden" name="user_id" value="<?= $accId ?>">
                                        <input type="password" name="new_password" class="pw-input" placeholder="Novo geslo" minlength="4" required>
                                        <button type="submit" class="btn-ui btn-sm" title="Shrani novo geslo">
                                            <i class="fa-solid fa-key"></i> Shrani
                                        </button>
                                    </form>
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <button type="button" class="btn-ui btn-sm" onclick='editAccountRow(<?= $accJson ?>)'>
                                            <i class="fa-solid fa-pen"></i> Uredi
                                        </button>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Ali res želiš trajno izbrisati račun „<?= htmlspecialchars(addslashes($accName)) ?>“ (#<?= $accId ?>)?');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_account">
                                            <input type="hidden" name="user_id" value="<?= $accId ?>">
                                            <button type="submit" class="btn-ui danger btn-sm" <?= $isSelf ? 'disabled title="Svojega računa ne moreš izbrisati"' : 'title="Izbriši račun"' ?>>
                                                <i class="fa-solid fa-trash"></i> Izbriši
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</div>

<script>
const CARD_FILTER_STORAGE_KEY = 'aether_admin_card_filters_v1';

const RARITY_REFUND_MAP = {
    basic: 50,
    bronze: 100,
    silver: 150,
    gold: 250,
    diamond: 500
};

function getRefundForRarityJs(rarity) {
    const r = String(rarity || 'bronze').toLowerCase().trim();
    return RARITY_REFUND_MAP[r] ?? 100;
}

function switchAdminTab(tabId, btnEl) {
    document.querySelectorAll('.tab-section').forEach(sec => sec.classList.remove('active'));
    document.querySelectorAll('.admin-tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById(tabId)?.classList.add('active');
    btnEl?.classList.add('active');
}

const cInputs = {
    action: document.getElementById('cardActionInput'),
    id: document.getElementById('cardIdInput'),
    name: document.getElementById('cName'),
    type: document.getElementById('cType'),
    rarity: document.getElementById('cRarity'),
    cost: document.getElementById('cCost'),
    hp: document.getElementById('cHp'),
    atk: document.getElementById('cAtk'),
    def: document.getElementById('cDef'),
    abVal: document.getElementById('cAbVal'),
    abType: document.getElementById('cAbType'),
    abName: document.getElementById('cAbName'),
    abDesc: document.getElementById('cAbDesc'),
    img: document.getElementById('cImg'),
    modAtk: document.getElementById('cModAtk'),
    modDef: document.getElementById('cModDef'),
    modHp: document.getElementById('cModHp'),
    terrainTarget: document.getElementById('cTerrainTarget'),
    terrainHp: document.getElementById('cTerrainHp'),
    terrainDef: document.getElementById('cTerrainDef'),
    terrainAtk: document.getElementById('cTerrainAtk')
};

function syncAbilitySectionsVisibility() {
    const t = (cInputs.abType?.value || 'none').toLowerCase();
    const buffBox = document.getElementById('buffDebuffBox');
    const terrBox = document.getElementById('terrainShiftBox');
    if (buffBox) buffBox.style.display = (t === 'buff_same' || t === 'debuff_other') ? 'block' : 'none';
    if (terrBox) terrBox.style.display = (t === 'terrain') ? 'block' : 'none';
}

function updateCardLivePreview() {
    const rarityVal = (cInputs.rarity?.value || 'bronze').toLowerCase();
    const refundVal = getRefundForRarityJs(rarityVal);

    document.getElementById('prevCardName').textContent = cInputs.name.value.trim() || 'Ime nove karte';
    document.getElementById('prevCardMeta').textContent =
        `${cInputs.type.value.toUpperCase()} • ${rarityVal.toUpperCase()} • Cena ${cInputs.cost.value || 0} • Refund +${refundVal}g`;
    document.getElementById('prevCardHp').textContent = `❤️ ${cInputs.hp.value || 0}`;
    document.getElementById('prevCardAtk').textContent = `⚔️ ${cInputs.atk.value || 0}`;
    document.getElementById('prevCardDef').textContent = `🛡️ ${cInputs.def.value || 0}`;
    if (cInputs.img.value.trim()) {
        document.getElementById('prevCardImg').src = cInputs.img.value.trim();
    }
    syncAbilitySectionsVisibility();
}

Object.values(cInputs).forEach(el => {
    if (!el) return;
    el.addEventListener('input', updateCardLivePreview);
    el.addEventListener('change', updateCardLivePreview);
});

function saveCardFiltersState() {
    const state = {
        search: document.getElementById('cardSearchInput')?.value || '',
        type: document.getElementById('cardTypeFilter')?.value || 'all',
        rarity: document.getElementById('cardRarityFilter')?.value || 'all',
        ability: document.getElementById('cardAbilityFilter')?.value || 'all'
    };
    try {
        sessionStorage.setItem(CARD_FILTER_STORAGE_KEY, JSON.stringify(state));
    } catch (e) {}
}

function restoreCardFiltersState() {
    try {
        const raw = sessionStorage.getItem(CARD_FILTER_STORAGE_KEY);
        if (!raw) return;
        const state = JSON.parse(raw);
        if (state && typeof state === 'object') {
            if (document.getElementById('cardSearchInput') && typeof state.search === 'string') {
                document.getElementById('cardSearchInput').value = state.search;
            }
            if (document.getElementById('cardTypeFilter') && state.type) {
                document.getElementById('cardTypeFilter').value = state.type;
            }
            if (document.getElementById('cardRarityFilter') && state.rarity) {
                document.getElementById('cardRarityFilter').value = state.rarity;
            }
            if (document.getElementById('cardAbilityFilter') && state.ability) {
                document.getElementById('cardAbilityFilter').value = state.ability;
            }
        }
    } catch (e) {}
}

function resetCardFilters() {
    if (document.getElementById('cardSearchInput')) document.getElementById('cardSearchInput').value = '';
    if (document.getElementById('cardTypeFilter')) document.getElementById('cardTypeFilter').value = 'all';
    if (document.getElementById('cardRarityFilter')) document.getElementById('cardRarityFilter').value = 'all';
    if (document.getElementById('cardAbilityFilter')) document.getElementById('cardAbilityFilter').value = 'all';
    saveCardFiltersState();
    filterCardsTable();
}

function editCardRow(card) {
    if (!card) return;
    saveCardFiltersState();

    cInputs.action.value = 'edit_card';
    cInputs.id.value = card.id;
    cInputs.name.value = card.name || '';
    cInputs.type.value = (card.type || 'fire').toLowerCase();
    cInputs.rarity.value = (card.rarity || 'bronze').toLowerCase();
    cInputs.cost.value = card.cost ?? 2;
    cInputs.hp.value = card.health ?? 10;
    cInputs.atk.value = card.attack ?? 5;
    cInputs.def.value = card.defence ?? 2;
    cInputs.abVal.value = card.ability_value ?? 0;
    cInputs.abType.value = (card.ability_type || 'none').toLowerCase();
    cInputs.abName.value = card.ability_name || '';
    cInputs.abDesc.value = card.ability_desc || '';
    cInputs.img.value = card.image_url || '';

    const fallbackAb = Number(card.ability_value || 0);
    if (cInputs.modAtk) cInputs.modAtk.value = card.mod_atk ?? ((cInputs.abType.value === 'buff_same') ? fallbackAb : ((cInputs.abType.value === 'debuff_other') ? -fallbackAb : 0));
    if (cInputs.modDef) cInputs.modDef.value = card.mod_def ?? 0;
    if (cInputs.modHp)  cInputs.modHp.value  = card.mod_hp ?? 0;

    if (cInputs.terrainTarget) cInputs.terrainTarget.value = (card.terrain_target || 'all').toLowerCase();
    if (cInputs.terrainHp)     cInputs.terrainHp.value     = card.terrain_hp ?? 0;
    if (cInputs.terrainDef)    cInputs.terrainDef.value    = card.terrain_def ?? 0;
    if (cInputs.terrainAtk)    cInputs.terrainAtk.value    = card.terrain_atk ?? 0;

    document.getElementById('cardEditorTitle').innerHTML = `<i class="fa-solid fa-pen-to-square"></i> Uredi karto #${card.id}`;
    document.getElementById('cardSaveBtn').innerHTML = `<i class="fa-solid fa-floppy-disk"></i> Shrani spremembe karte`;
    updateCardLivePreview();
    filterCardsTable();
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetCardEditor() {
    cInputs.action.value = 'add_card';
    cInputs.id.value = '0';
    cInputs.name.value = '';
    cInputs.type.value = 'fire';
    cInputs.rarity.value = 'bronze';
    cInputs.cost.value = '2';
    cInputs.hp.value = '12';
    cInputs.atk.value = '6';
    cInputs.def.value = '2';
    cInputs.abVal.value = '0';
    cInputs.abType.value = 'none';
    cInputs.abName.value = '';
    cInputs.abDesc.value = '';
    cInputs.img.value = 'https://cdn-icons-png.flaticon.com/512/3819/3819284.png';
    if (cInputs.modAtk) cInputs.modAtk.value = '0';
    if (cInputs.modDef) cInputs.modDef.value = '0';
    if (cInputs.modHp)  cInputs.modHp.value  = '0';
    if (cInputs.terrainTarget) cInputs.terrainTarget.value = 'all';
    if (cInputs.terrainHp)     cInputs.terrainHp.value     = '0';
    if (cInputs.terrainDef)    cInputs.terrainDef.value    = '0';
    if (cInputs.terrainAtk)    cInputs.terrainAtk.value    = '0';

    document.getElementById('cardEditorTitle').innerHTML = `<i class="fa-solid fa-circle-plus"></i> Dodaj novo karto`;
    document.getElementById('cardSaveBtn').innerHTML = `<i class="fa-solid fa-plus"></i> Dodaj karto v bazo`;
    updateCardLivePreview();
}

function filterCardsTable() {
    const term = (document.getElementById('cardSearchInput')?.value || '').trim().toLowerCase();
    const typeFilter = (document.getElementById('cardTypeFilter')?.value || 'all').toLowerCase();
    const rarityFilter = (document.getElementById('cardRarityFilter')?.value || 'all').toLowerCase();
    const abilityFilter = (document.getElementById('cardAbilityFilter')?.value || 'all').toLowerCase();

    saveCardFiltersState();

    document.querySelectorAll('#cardsTable tbody tr').forEach(tr => {
        const hay = tr.dataset.cardSearch || '';
        const rowType = (tr.dataset.cardType || '').toLowerCase();
        const rowRarity = (tr.dataset.cardRarity || '').toLowerCase();
        const hasAbility = tr.dataset.hasAbility === '1';

        const matchText = !term || hay.includes(term);
        const matchType = typeFilter === 'all' || rowType === typeFilter;
        const matchRarity = rarityFilter === 'all' || rowRarity === rarityFilter;
        const matchAbility =
            abilityFilter === 'all' ||
            (abilityFilter === 'has_ability' && hasAbility) ||
            (abilityFilter === 'no_ability' && !hasAbility);

        tr.style.display = (matchText && matchType && matchRarity && matchAbility) ? '' : 'none';
    });
}

// Urejevalnik uporabnikov in AI botov
const uInputs = {
    id: document.getElementById('uIdInput'),
    username: document.getElementById('uUsername'),
    avatar: document.getElementById('uAvatar'),
    gold: document.getElementById('uGold'),
    wins: document.getElementById('uWins'),
    deckSlot: document.getElementById('uDeckSlot'),
    isAi: document.getElementById('uIsAi'),
    isAdmin: document.getElementById('uIsAdmin'),
    saveBtn: document.getElementById('userSaveBtn')
};

function updateUserLivePreview() {
    const uid = Number(uInputs.id?.value || 0);
    const uname = uInputs.username?.value.trim() || (uid > 0 ? `Račun #${uid}` : 'Izberi račun na desni');
    const av = uInputs.avatar?.value.trim() || 'assets/images/avatars/default.png';
    const gold = Number(uInputs.gold?.value || 0);
    const wins = Number(uInputs.wins?.value || 0);
    const isAi = Boolean(uInputs.isAi?.checked);
    const isAdmin = Boolean(uInputs.isAdmin?.checked);

    document.getElementById('prevUserName').textContent = uid > 0 ? `${uname} (#${uid})` : uname;
    const roles = [];
    if (isAdmin) roles.push('ADMIN');
    if (isAi) roles.push('AI BOT');
    if (!isAdmin && !isAi && uid > 0) roles.push('PLAYER');
    document.getElementById('prevUserMeta').textContent = roles.length > 0
        ? `Vloga: ${roles.join(' • ')}`
        : 'Klikni „Uredi“ pri poljubnem uporabniku ali AI botu';
    document.getElementById('prevUserGold').textContent = `🪙 ${gold} Gold`;
    document.getElementById('prevUserWins').textContent = `🏆 ${wins} Zmag`;
    if (document.getElementById('prevUserAvatar')) {
        document.getElementById('prevUserAvatar').src = av;
    }
}

[uInputs.username, uInputs.avatar, uInputs.gold, uInputs.wins, uInputs.isAi, uInputs.isAdmin].forEach(el => {
    if (!el) return;
    el.addEventListener('input', updateUserLivePreview);
    el.addEventListener('change', updateUserLivePreview);
});

function editAccountRow(acc) {
    if (!acc) return;
    switchAdminTab('tabUsers', document.querySelector('[data-tab="tabUsers"]'));

    if (uInputs.id) uInputs.id.value = acc.id ?? 0;
    if (uInputs.username) uInputs.username.value = acc.username ?? '';
    if (uInputs.avatar) uInputs.avatar.value = acc.avatar ?? 'assets/images/avatars/default.png';
    if (uInputs.gold) uInputs.gold.value = acc.gold ?? 0;
    if (uInputs.wins) uInputs.wins.value = acc.wins ?? 0;
    if (uInputs.deckSlot && acc.active_deck_slot !== undefined) {
        uInputs.deckSlot.value = String(acc.active_deck_slot || 1);
    }
    if (uInputs.isAi) uInputs.isAi.checked = Boolean(Number(acc.is_ai || 0));
    if (uInputs.isAdmin) uInputs.isAdmin.checked = Boolean(Number(acc.is_admin || 0));

    document.querySelectorAll('.u-extra-input').forEach(inp => {
        const colName = inp.getAttribute('data-extra-col');
        if (colName && Object.prototype.hasOwnProperty.call(acc, colName)) {
            inp.value = acc[colName] ?? '';
        }
    });

    if (uInputs.saveBtn) uInputs.saveBtn.disabled = false;
    document.getElementById('userEditorTitle').innerHTML = `<i class="fa-solid fa-user-pen"></i> Uredi račun #${acc.id}`;
    updateUserLivePreview();
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetUserEditor() {
    if (uInputs.id) uInputs.id.value = '0';
    if (uInputs.username) uInputs.username.value = '';
    if (uInputs.avatar) uInputs.avatar.value = 'assets/images/avatars/default.png';
    if (uInputs.gold) uInputs.gold.value = '0';
    if (uInputs.wins) uInputs.wins.value = '0';
    if (uInputs.deckSlot) uInputs.deckSlot.value = '1';
    if (uInputs.isAi) uInputs.isAi.checked = false;
    if (uInputs.isAdmin) uInputs.isAdmin.checked = false;
    document.querySelectorAll('.u-extra-input').forEach(inp => { inp.value = ''; });
    if (uInputs.saveBtn) uInputs.saveBtn.disabled = true;
    document.getElementById('userEditorTitle').innerHTML = `<i class="fa-solid fa-user-pen"></i> Urejanje računa`;
    updateUserLivePreview();
}

document.getElementById('cardEditorForm')?.addEventListener('submit', saveCardFiltersState);
document.getElementById('cardSearchInput')?.addEventListener('input', filterCardsTable);
document.getElementById('cardTypeFilter')?.addEventListener('change', filterCardsTable);
document.getElementById('cardRarityFilter')?.addEventListener('change', filterCardsTable);
document.getElementById('cardAbilityFilter')?.addEventListener('change', filterCardsTable);

document.getElementById('accountSearch')?.addEventListener('input', function () {
    const term = this.value.trim().toLowerCase();
    document.querySelectorAll('#accountsTable tbody tr').forEach(tr => {
        const hay = tr.dataset.search || '';
        tr.style.display = (!term || hay.includes(term)) ? '' : 'none';
    });
});

restoreCardFiltersState();
updateCardLivePreview();
filterCardsTable();
updateUserLivePreview();
</script>
<?php require_once 'includes/footer.php'; ?>