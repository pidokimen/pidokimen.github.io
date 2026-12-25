<?php
function requireLogin() {
    if (!isset($_SESSION['user_id'])) {
        header("Location: login.php");
        exit;
    }
}

function getCurrentUser($pdo) {
    if (!isset($_SESSION['user_id'])) return null;
    $stmt =$pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch();
}

function getPresetAvatars() {
    return [
        'https://cdn-icons-png.flaticon.com/512/4439/4439947.png',
        'https://cdn-icons-png.flaticon.com/512/11107/11107554.png',
        'https://cdn-icons-png.flaticon.com/512/9339/9339216.png',
        'https://cdn-icons-png.flaticon.com/512/2701/2701700.png',
        'https://cdn-icons-png.flaticon.com/512/1071/1071164.png',
        'https://cdn-icons-png.flaticon.com/512/4439/4439968.png',
        'https://cdn-icons-png.flaticon.com/512/3943/3943592.png',
        'https://cdn-icons-png.flaticon.com/512/2793/2793230.png'
    ];
}

function grantStarterPack($pdo, $userId) {
    $stmt = $pdo->query("SELECT id FROM cards WHERE rarity = 'basic'");
    $basicIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (empty($basicIds)) return;

    $maxPerCard = 5; // Nikoli več kot 5 istih kart v decku
    $targetTotal = min(30, count($basicIds) * $maxPerCard);

    $counts = [];
    $total = 0;
    $guard = 0;

    while ($total < $targetTotal && $guard < 500) {
        $guard++;
        $cid = $basicIds[array_rand($basicIds)];
        if (($counts[$cid] ?? 0) < $maxPerCard) {
            $counts[$cid] = ($counts[$cid] ?? 0) + 1;
            $total++;
        }
    }

    $insCard = $pdo->prepare("INSERT INTO user_cards (user_id, card_id, quantity) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE quantity = LEAST(5, quantity + VALUES(quantity))");
    $insDeck = $pdo->prepare("INSERT INTO user_deck (user_id, card_id, quantity) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE quantity = LEAST(5, quantity + VALUES(quantity))");

    foreach ($counts as $cid => $qty) {
        $insCard->execute([$userId, $cid, $qty]);
        $insDeck->execute([$userId, $cid, $qty]);
    }
}

function renderCardHTML($card, $extraClass = '',$showPrice = false) {
    $type = htmlspecialchars($card['type']);
    $rarity = htmlspecialchars($card['rarity']);
    $name = htmlspecialchars($card['name']);
    $cost = (int)$card['cost'];
    $hp = (int)$card['health'];
    $atk = (int)$card['attack'];
    $def = (int)$card['defence'];
    $img = htmlspecialchars($card['image_url']);
    $abType =$card['ability_type'] ?? 'none';
    $abName = htmlspecialchars($card['ability_name'] ?? 'None');
    $abDesc = htmlspecialchars($card['ability_desc'] ?? '');
    $price = (int)($card['price'] ?? 0);

    $typeIcons = [ 'fire' => 'fa-fire', 'water' => 'fa-droplet', 'space' => 'fa-meteor', 'nature' => 'fa-leaf', 'mech' => 'fa-robot', 'medieval' => 'fa-chess-rook' ];$icon = $typeIcons[$type] ?? 'fa-star';

    $abBadge = '<span class="ab-none"><i class="fa-solid fa-ban"></i> No Ability</span>';
    if ($abType !== 'none') {$abBadge = "<span class=\"ab-active\" title=\"$abDesc\"><i class=\"fa-solid fa-sparkles\"></i> $abName</span>";
    }

    $priceTag =$showPrice ? "<div class=\"card-price-tag\"><i class=\"fa-solid fa-coins\"></i> $price</div>" : "";

    return "
    <div class=\"tcg-card type-{$type} rarity-{$rarity} {$extraClass}\" 
         data-id=\"{$card['id']}\" 
         data-name=\"{$name}\" 
         data-type=\"{$type}\" 
         data-rarity=\"{$rarity}\"
         data-cost=\"{$cost}\"
         data-hp=\"{$hp}\"
         data-atk=\"{$atk}\"
         data-def=\"{$def}\"
         data-abtype=\"{$abType}\"
         data-abname=\"{$abName}\"
         data-abdesc=\"{$abDesc}\"
         data-img=\"{$img}\">
        <div class=\"card-cost-gem\" title=\"Credit Cost\">{$cost}</div>
        <div class=\"card-rarity-pill\">{$rarity}</div>
        <div class=\"card-header\">
            <i class=\"fa-solid {$icon} type-icon\"></i>
            <span class=\"card-title\">{$name}</span>
        </div>
        <div class=\"card-art-frame\">
            <img src=\"{$img}\" alt=\"{$name}\" loading=\"lazy\">
            <span class=\"card-type-badge\">{$type}</span>
        </div>
        <div class=\"card-stats-grid\">
            <div class=\"stat-box stat-hp\" title=\"Health\"><i class=\"fa-solid fa-heart\"></i> <span>{$hp}</span></div>
            <div class=\"stat-box stat-atk\" title=\"Attack\"><i class=\"fa-solid fa-khanda\"></i> <span>{$atk}</span></div>
            <div class=\"stat-box stat-def\" title=\"Defence\"><i class=\"fa-solid fa-shield-halved\"></i> <span>{$def}</span></div>
        </div>
        <div class=\"card-ability-box\">
            {$abBadge}
        </div>
        {$priceTag}
    </div>";
}