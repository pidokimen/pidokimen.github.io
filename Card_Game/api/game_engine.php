<?php
require_once '../includes/db.php';
require_once '../includes/functions.php';
require_once '../includes/ability_engine.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$action = $_POST['action'] ?? $_GET['action'] ?? '';

function getAIRarityLimit(string $rarity): int {
    return match (strtolower(trim($rarity))) {
        'basic'   => 5,
        'bronze'  => 4,
        'silver'  => 3,
        'gold'    => 2,
        'diamond' => 1,
        default   => 4
    };
}

function normalizeCardRuntimeStats(array $card): array {
    $hp  = isset($card['health']) ? (int)$card['health'] : 1;
    $atk = isset($card['attack']) ? (int)$card['attack'] : 0;
    $def = isset($card['defence']) ? (int)$card['defence'] : 0;

    $card['health']  = max(0, $hp);
    $card['attack']  = max(0, $atk);
    $card['defence'] = max(0, $def);

    if (!isset($card['max_hp']))  $card['max_hp']  = $card['health'];
    if (!isset($card['cur_hp']))  $card['cur_hp']  = $card['health'];
    if (!isset($card['cur_atk'])) $card['cur_atk'] = $card['attack'];
    if (!isset($card['cur_def'])) $card['cur_def'] = $card['defence'];

    $card['mod_atk'] = (int)($card['mod_atk'] ?? 0);
    $card['mod_def'] = (int)($card['mod_def'] ?? 0);
    $card['mod_hp']  = (int)($card['mod_hp'] ?? 0);

    $card['terrain_atk']    = (int)($card['terrain_atk'] ?? 0);
    $card['terrain_def']    = (int)($card['terrain_def'] ?? 0);
    $card['terrain_hp']     = (int)($card['terrain_hp'] ?? 0);
    $rawTarget = trim(strtolower((string)($card['terrain_target'] ?? '')));
    $card['terrain_target'] = $rawTarget !== '' ? $rawTarget : 'all';

    return $card;
}

function buildUserDeckCards($pdo, $uid) {
    $slotStmt = $pdo->prepare("SELECT active_deck_slot FROM users WHERE id = ?");
    $slotStmt->execute([$uid]);
    $activeSlot = (int)$slotStmt->fetchColumn();
    if ($activeSlot < 1 || $activeSlot > 3) {
        $activeSlot = 1;
    }

    $stmt = $pdo->prepare("
        SELECT c.*, ud.quantity
        FROM user_deck ud
        JOIN cards c ON c.id = ud.card_id
        WHERE ud.user_id = ? AND ud.deck_slot = ?
    ");
    $stmt->execute([$uid, $activeSlot]);
    $rows = $stmt->fetchAll();
    $deck = [];
    $uidCounter = 1;
    foreach ($rows as $r) {
        $qty = (int)$r['quantity'];
        unset($r['quantity']);
        for ($i = 0; $i < $qty; $i++) {
            $cardCopy = normalizeCardRuntimeStats($r);
            $cardCopy['uid'] = 'c_' . $uid . '_' . ($uidCounter++);
            $deck[] = $cardCopy;
        }
    }
    shuffle($deck);
    return $deck;
}

function pickFromBucket(array $bucket, array &$counts, string $prefix, int &$uidCounter): ?array {
    if (empty($bucket)) {
        return null;
    }
    $shuffled = $bucket;
    shuffle($shuffled);
    foreach ($shuffled as $c) {
        $cid = $c['id'];
        $maxCopies = getAIRarityLimit((string)($c['rarity'] ?? 'basic'));
        if (($counts[$cid] ?? 0) < $maxCopies) {
            $counts[$cid] = ($counts[$cid] ?? 0) + 1;
            $copy = normalizeCardRuntimeStats($c);
            $copy['uid'] = $prefix . ($uidCounter++);
            return $copy;
        }
    }
    return null;
}

function buildAIDeckCards($pdo, $difficulty, ?string &$chosenTheme = null) {
    $diffKey = strtolower(trim((string)$difficulty));
    $rarities = match($diffKey) {
        'easy'   => ['basic'],
        'medium' => ['basic', 'bronze', 'silver'],
        'hard'   => ['bronze', 'silver', 'gold'],
        'boss'   => ['silver', 'gold', 'diamond'],
        default  => ['basic']
    };

    $allCards = $pdo->query("SELECT * FROM cards")->fetchAll();
    if (empty($allCards)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($rarities), '?'));
    $stmt = $pdo->prepare("SELECT * FROM cards WHERE LOWER(TRIM(rarity)) IN ($placeholders)");
    $stmt->execute($rarities);
    $pool = $stmt->fetchAll();
    if (empty($pool)) {
        $pool = $allCards;
    }

    // Za Boss stopnjo vedno izberi en tip in uporabi SAMO karte tega tipa (30 kart istega tipa)
    $sameTypeAllCards = [];
    if ($diffKey === 'boss') {
        $preferredThemes = ['water', 'medieval', 'fire', 'space', 'nature', 'mech'];
        $availableThemes = [];
        foreach ($preferredThemes as $t) {
            foreach ($allCards as $ac) {
                if (strtolower(trim((string)($ac['type'] ?? ''))) === $t) {
                    $availableThemes[] = $t;
                    break;
                }
            }
        }
        $themePool = !empty($availableThemes) ? $availableThemes : $preferredThemes;
        $chosenTheme = $themePool[array_rand($themePool)];

        $sameTypeAllCards = array_values(array_filter($allCards, function ($c) use ($chosenTheme) {
            return strtolower(trim((string)($c['type'] ?? ''))) === $chosenTheme;
        }));

        $themedRarityPool = array_values(array_filter($pool, function ($c) use ($chosenTheme) {
            return strtolower(trim((string)($c['type'] ?? ''))) === $chosenTheme;
        }));

        if (!empty($themedRarityPool)) {
            $pool = $themedRarityPool;
        } elseif (!empty($sameTypeAllCards)) {
            $pool = $sameTypeAllCards;
        }
    }

    $lowCost = [];
    $midCost = [];
    $highCost = [];
    $synergyCards = [];

    foreach ($pool as $c) {
        $cost = (int)($c['cost'] ?? 2);
        $ab = strtolower(trim((string)($c['ability_type'] ?? 'none')));
        if (in_array($ab, ['terrain', 'buff_same', 'debuff_other'], true)) {
            $synergyCards[] = $c;
        }
        if ($cost <= 2) {
            $lowCost[] = $c;
        } elseif ($cost <= 4) {
            $midCost[] = $c;
        } else {
            $highCost[] = $c;
        }
    }

    $deck = [];
    $counts = [];
    $uidCounter = 1;

    if ($diffKey === 'boss') {
        $targets = [
            ['bucket' => !empty($lowCost) ? $lowCost : $pool, 'count' => 10],
            ['bucket' => !empty($midCost) ? $midCost : $pool, 'count' => 11],
            ['bucket' => !empty($highCost) ? $highCost : $pool, 'count' => 9],
        ];
        foreach ($targets as $grp) {
            for ($k = 0; $k < $grp['count'] && count($deck) < 30; $k++) {
                $useSynergy = (!empty($synergyCards) && ($k % 2 === 0));
                $picked = pickFromBucket($useSynergy ? $synergyCards : $grp['bucket'], $counts, 'ai_', $uidCounter);
                if ($picked === null) {
                    $picked = pickFromBucket($pool, $counts, 'ai_', $uidCounter);
                }
                if ($picked === null && !empty($sameTypeAllCards)) {
                    $picked = pickFromBucket($sameTypeAllCards, $counts, 'ai_', $uidCounter);
                }
                if ($picked !== null) {
                    $deck[] = $picked;
                }
            }
        }
    } elseif ($diffKey === 'hard' || $diffKey === 'medium') {
        $lowTarget  = ($diffKey === 'hard') ? 9 : 10;
        $midTarget  = ($diffKey === 'hard') ? 12 : 12;
        $highTarget = 30 - $lowTarget - $midTarget;

        $targets = [
            ['bucket' => !empty($lowCost) ? $lowCost : $pool, 'count' => $lowTarget],
            ['bucket' => !empty($midCost) ? $midCost : $pool, 'count' => $midTarget],
            ['bucket' => !empty($highCost) ? $highCost : $pool, 'count' => $highTarget],
        ];
        foreach ($targets as $grp) {
            for ($k = 0; $k < $grp['count'] && count($deck) < 30; $k++) {
                $picked = pickFromBucket($grp['bucket'], $counts, 'ai_', $uidCounter);
                if ($picked === null) {
                    $picked = pickFromBucket($pool, $counts, 'ai_', $uidCounter);
                }
                if ($picked === null) {
                    $picked = pickFromBucket($allCards, $counts, 'ai_', $uidCounter);
                }
                if ($picked !== null) {
                    $deck[] = $picked;
                }
            }
        }
    } else {
        $maxAttempts = 300;
        $attempts = 0;
        while (count($deck) < 30 && $attempts < $maxAttempts) {
            $attempts++;
            $picked = pickFromBucket($pool, $counts, 'ai_', $uidCounter);
            if ($picked !== null) {
                $deck[] = $picked;
            }
        }
    }

    // Dopolnitev do 30 kart: pri Bossu strogo samo iz izbranega tipa
    $fallbackBuckets = ($diffKey === 'boss')
        ? [$pool, $sameTypeAllCards]
        : [$pool, $allCards];

    foreach ($fallbackBuckets as $fbPool) {
        if (empty($fbPool)) continue;
        $guard = 0;
        while (count($deck) < 30 && $guard < 500) {
            $guard++;
            $picked = pickFromBucket($fbPool, $counts, 'ai_', $uidCounter);
            if ($picked !== null) {
                $deck[] = $picked;
            }
        }
    }

    if (in_array($diffKey, ['medium', 'hard', 'boss'], true)) {
        shuffle($deck);
        $hasCheapInOpening = false;
        for ($i = 0; $i < min(6, count($deck)); $i++) {
            if ((int)($deck[$i]['cost'] ?? 99) <= 2) {
                $hasCheapInOpening = true;
                break;
            }
        }
        if (!$hasCheapInOpening) {
            foreach ($deck as $idx => $dCard) {
                if ((int)($dCard['cost'] ?? 99) <= 2) {
                    $tmp = $deck[0];
                    $deck[0] = $deck[$idx];
                    $deck[$idx] = $tmp;
                    break;
                }
            }
        }
    } else {
        shuffle($deck);
    }

    return $deck;
}

function drawCardForPlayer(&$pState, &$hp, &$log, $playerLabel) {
    if (empty($pState['deck'])) {
        $hp -= 1;
        $log[] = "⚠️ {$playerLabel} has no cards left in deck and loses 1 HP! (HP: {$hp})";
        return ['type' => 'deck_out', 'player' => $playerLabel];
    }
    $card = normalizeCardRuntimeStats(array_shift($pState['deck']));
    if (count($pState['hand']) >= 8) {
        $log[] = "🗑️ {$playerLabel}'s hand is full (8/8)! Drawn card '{$card['name']}' was automatically discarded.";
        return ['type' => 'discard', 'player' => $playerLabel, 'card' => $card];
    }
    $pState['hand'][] = $card;
    return ['type' => 'draw', 'player' => $playerLabel, 'card' => $card];
}

function scoreCardForAI(array $card, string $diffKey, array $board): int {
    $cost = max(0, (int)($card['cost'] ?? 0));
    $atk  = (int)($card['attack'] ?? 0);
    $hp   = (int)($card['health'] ?? 0);
    $def  = (int)($card['defence'] ?? 0);
    $ab   = strtolower(trim((string)($card['ability_type'] ?? 'none')));
    $type = strtolower(trim((string)($card['type'] ?? '')));

    $score = ($atk * 2) + $hp + ($def * 2);

    if ($diffKey === 'easy') {
        return $score + random_int(0, 10);
    }

    $sameTypeOnBoard = 0;
    foreach ($board as $bCard) {
        if (is_array($bCard) && strtolower(trim((string)($bCard['type'] ?? ''))) === $type) {
            $sameTypeOnBoard++;
        }
    }

    if ($ab === 'terrain') {
        $score += ($diffKey === 'boss') ? 14 : 9;
    } elseif ($ab === 'buff_same') {
        $score += ($diffKey === 'boss') ? (10 + $sameTypeOnBoard * 6) : (6 + $sameTypeOnBoard * 3);
    } elseif ($ab === 'debuff_other') {
        $score += ($diffKey === 'boss') ? 11 : 7;
    }

    if ($cost > 0) {
        $score += (int)round((($atk + $hp + $def) / $cost) * 2);
    }

    return $score;
}

function getCardUpgradeValue(array $card): int {
    $rarityRank = match (strtolower(trim((string)($card['rarity'] ?? 'basic')))) {
        'basic'   => 1,
        'bronze'  => 2,
        'silver'  => 3,
        'gold'    => 4,
        'diamond' => 5,
        default   => 1
    };
    $cost = max(0, (int)($card['cost'] ?? 0));
    $atk  = max(0, (int)($card['cur_atk'] ?? $card['attack'] ?? 0));
    $hp   = max(0, (int)($card['cur_hp'] ?? $card['health'] ?? 0));
    $def  = max(0, (int)($card['cur_def'] ?? $card['defence'] ?? 0));

    // Redkost in cena imata glavno težo, statistika pa služi za ločevanje znotraj iste ravni
    return ($rarityRank * 1000) + ($cost * 100) + ($atk * 15) + ($hp * 8) + ($def * 12);
}

function planAITurn(&$p2State, $p2Credits, string $diffKey = 'easy') {
    $p2State['staged'] = [];
    $emptySlots = [];
    $occupiedSlots = [];

    for ($i = 0; $i < 5; $i++) {
        if ($p2State['board'][$i] === null) {
            $emptySlots[] = $i;
        } else {
            $occupiedSlots[] = $i;
        }
    }

    shuffle($emptySlots);
    shuffle($occupiedSlots);

    $remCredits = $p2Credits;
    $diffLower = strtolower(trim($diffKey));

    $candidates = [];
    foreach ($p2State['hand'] as $idx => $card) {
        $candidates[] = [
            'idx'   => $idx,
            'card'  => $card,
            'score' => scoreCardForAI($card, $diffLower, $p2State['board'])
        ];
    }

    if ($diffLower === 'easy') {
        shuffle($candidates);
    } else {
        foreach ($candidates as &$cand) {
            $cand['score'] += random_int(0, 6);
        }
        unset($cand);

        usort($candidates, function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });
    }

    $usedIndices = [];
    $emptyCursor = 0;

    foreach ($candidates as $cand) {
        $card = $cand['card'];
        $cost = (int)($card['cost'] ?? 0);
        if ($cost > $remCredits) {
            continue;
        }

        // 1. Najprej zapolni proste slote
        if ($emptyCursor < count($emptySlots)) {
            $slot = $emptySlots[$emptyCursor++];
            $remCredits -= $cost;
            $p2State['staged'][(string)$slot] = $card;
            $usedIndices[] = $cand['idx'];
            continue;
        }

        // 2. Če so vsi sloti polni, povozi obstoječo karto SAMO, če je nova boljša (višja redkost, višja cena ali močnejša)
        $bestReplaceKey = null;
        $bestReplaceSlot = null;
        $newCardVal = getCardUpgradeValue($card);

        foreach ($occupiedSlots as $occKey => $occSlot) {
            $existingCard = $p2State['board'][$occSlot];
            if (!is_array($existingCard)) {
                continue;
            }

            $existingRarityRank = match (strtolower(trim((string)($existingCard['rarity'] ?? 'basic')))) {
                'basic'   => 1,
                'bronze'  => 2,
                'silver'  => 3,
                'gold'    => 4,
                'diamond' => 5,
                default   => 1
            };
            $newRarityRank = match (strtolower(trim((string)($card['rarity'] ?? 'basic')))) {
                'basic'   => 1,
                'bronze'  => 2,
                'silver'  => 3,
                'gold'    => 4,
                'diamond' => 5,
                default   => 1
            };

            $isHigherRarity = $newRarityRank > $existingRarityRank;
            $isHigherCost   = (int)($card['cost'] ?? 0) > (int)($existingCard['cost'] ?? 0);
            $isStrongerCard = $newCardVal > (getCardUpgradeValue($existingCard) + 120);

            if ($isHigherRarity || $isHigherCost || $isStrongerCard) {
                $bestReplaceKey = $occKey;
                $bestReplaceSlot = $occSlot;
                break;
            }
        }

        if ($bestReplaceSlot !== null) {
            unset($occupiedSlots[$bestReplaceKey]);
            $remCredits -= $cost;
            $p2State['staged'][(string)$bestReplaceSlot] = $card;
            $usedIndices[] = $cand['idx'];
        }
    }

    rsort($usedIndices);
    foreach ($usedIndices as $idx) {
        array_splice($p2State['hand'], $idx, 1);
    }
    $p2State['credits_spent'] = $p2Credits - $remCredits;
}

function collectDestroyedCards(array &$board, string $side, array &$events, array &$log, string $reasonLabel): void {
    for ($slot = 0; $slot < 5; $slot++) {
        $card = $board[$slot];
        if (is_array($card) && (int)($card['cur_hp'] ?? 0) <= 0) {
            $deadName = $card['name'] ?? 'Card';
            $board[$slot] = null;
            $events[] = [
                'type'   => 'card_destroyed',
                'side'   => $side,
                'slot'   => $slot,
                'card'   => $card,
                'reason' => $reasonLabel
            ];
            $log[] = "💀 <strong>{$deadName}</strong> was destroyed ({$reasonLabel}).";
        }
    }
}

function buildTerrainConfigFromCard(array $card, string $newTerrain): array {
    $rawTarget = trim(strtolower((string)($card['terrain_target'] ?? '')));
    if ($rawTarget === '') {
        $rawTarget = 'all';
    }
    return [
        'name'           => $card['ability_name'] ?? ($card['name'] ?? 'Terrain'),
        'card_name'      => $card['name'] ?? 'Terrain',
        'ability_desc'   => $card['ability_desc'] ?? '',
        'type'           => $newTerrain,
        'terrain_target' => $rawTarget,
        'terrain_hp'     => (int)($card['terrain_hp'] ?? 0),
        'terrain_def'    => (int)($card['terrain_def'] ?? 0),
        'terrain_atk'    => (int)($card['terrain_atk'] ?? 0),
    ];
}

function resolveSimultaneousTurn($pdo, &$match) {
    $state = json_decode($match['state_json'], true);
    if (!isset($state['p1']['board']) || !is_array($state['p1']['board'])) {
        $state['p1']['board'] = [null, null, null, null, null];
    }
    if (!isset($state['p2']['board']) || !is_array($state['p2']['board'])) {
        $state['p2']['board'] = [null, null, null, null, null];
    }
    if (!isset($state['active_terrain_config'])) {
        $state['active_terrain_config'] = null;
    }

    for ($i = 0; $i < 5; $i++) {
        if (is_array($state['p1']['board'][$i])) {
            $state['p1']['board'][$i] = normalizeCardRuntimeStats($state['p1']['board'][$i]);
        }
        if (is_array($state['p2']['board'][$i])) {
            $state['p2']['board'][$i] = normalizeCardRuntimeStats($state['p2']['board'][$i]);
        }
    }

    $log = json_decode($match['battle_log_json'], true);
    if (!is_array($log)) $log = [];

    $turn = (int)$match['turn_number'];
    $events = [];

    $p1Name = $state['p1']['username'];
    $p2Name = $state['p2']['username'];

    $log[] = "=== TURN {$turn} RESOLUTION ===";

    $p1Terrains = [];
    $p2Terrains = [];

    foreach ($state['p1']['staged'] as $slotStr => $card) {
        $slot = (int)$slotStr;
        $normCard = normalizeCardRuntimeStats($card);

        if (is_array($state['p1']['board'][$slot])) {
            $replacedCard = $state['p1']['board'][$slot];
            $events[] = [
                'type'   => 'card_destroyed',
                'side'   => 'p1',
                'slot'   => $slot,
                'card'   => $replacedCard,
                'reason' => 'replaced by ' . $normCard['name']
            ];
            $log[] = "♻️ {$p1Name} replaced <strong>{$replacedCard['name']}</strong> in Lane " . ($slot + 1) . " with <strong>{$normCard['name']}</strong>.";
        }

        $state['p1']['board'][$slot] = $normCard;
        $events[] = ['type' => 'reveal', 'side' => 'p1', 'slot' => $slot, 'card' => $normCard];
        $log[] = "🟦 {$p1Name} summoned <strong>{$normCard['name']}</strong> in Lane " . ($slot + 1) . ".";
        if (trim(strtolower((string)($normCard['ability_type'] ?? 'none'))) === 'terrain') {
            $p1Terrains[] = $normCard;
        }
    }
    foreach ($state['p2']['staged'] as $slotStr => $card) {
        $slot = (int)$slotStr;
        $normCard = normalizeCardRuntimeStats($card);

        if (is_array($state['p2']['board'][$slot])) {
            $replacedCard = $state['p2']['board'][$slot];
            $events[] = [
                'type'   => 'card_destroyed',
                'side'   => 'p2',
                'slot'   => $slot,
                'card'   => $replacedCard,
                'reason' => 'replaced by ' . $normCard['name']
            ];
            $log[] = "♻️ {$p2Name} replaced <strong>{$replacedCard['name']}</strong> in Lane " . ($slot + 1) . " with <strong>{$normCard['name']}</strong>.";
        }

        $state['p2']['board'][$slot] = $normCard;
        $events[] = ['type' => 'reveal', 'side' => 'p2', 'slot' => $slot, 'card' => $normCard];
        $log[] = "🟥 {$p2Name} summoned <strong>{$normCard['name']}</strong> in Lane " . ($slot + 1) . ".";
        if (trim(strtolower((string)($normCard['ability_type'] ?? 'none'))) === 'terrain') {
            $p2Terrains[] = $normCard;
        }
    }

    $state['p1']['staged'] = [];
    $state['p2']['staged'] = [];

    if (!empty($p1Terrains) && !empty($p2Terrains)) {
        $match['field_terrain'] = 'neutral';
        $state['active_terrain_config'] = null;
        $events[] = ['type' => 'terrain_cancel', 'terrain' => 'neutral'];
        $log[] = "⚡ Both players played a Terrain card this turn! Effects canceled out — arena stays NEUTRAL.";
    } elseif (!empty($p1Terrains)) {
        $chosenTerrainCard = end($p1Terrains);
        $newTerrain = resolveCardElementType($chosenTerrainCard);
        $match['field_terrain'] = $newTerrain;
        $state['active_terrain_config'] = buildTerrainConfigFromCard($chosenTerrainCard, $newTerrain);
        $events[] = ['type' => 'terrain_change', 'terrain' => $newTerrain, 'by' => $p1Name, 'config' => $state['active_terrain_config']];
        $log[] = "💎 {$p1Name} shifted the Arena Terrain to <strong>" . strtoupper($newTerrain) . "</strong>!";
    } elseif (!empty($p2Terrains)) {
        $chosenTerrainCard = end($p2Terrains);
        $newTerrain = resolveCardElementType($chosenTerrainCard);
        $match['field_terrain'] = $newTerrain;
        $state['active_terrain_config'] = buildTerrainConfigFromCard($chosenTerrainCard, $newTerrain);
        $events[] = ['type' => 'terrain_change', 'terrain' => $newTerrain, 'by' => $p2Name, 'config' => $state['active_terrain_config']];
        $log[] = "💎 {$p2Name} shifted the Arena Terrain to <strong>" . strtoupper($newTerrain) . "</strong>!";
    }

    // 1. Najprej izvedi vse BUFF (buff_same) učinke na polju
    foreach (['p1', 'p2'] as $side) {
        for ($slot = 0; $slot < 5; $slot++) {
            $sourceCard = $state[$side]['board'][$slot];
            if (!is_array($sourceCard)) continue;

            $abType = trim(strtolower((string)($sourceCard['ability_type'] ?? 'none')));
            if ($abType === 'buff_same') {
                triggerBoardBuffDebuff($sourceCard, $state['p1']['board'], $state['p2']['board'], $events, $log);
            }
        }
    }

    // 2. Nato izvedi vse DEBUFF (debuff_other) učinke in takoj preveri uničenje (cur_hp <= 0)
    foreach (['p1', 'p2'] as $side) {
        for ($slot = 0; $slot < 5; $slot++) {
            $sourceCard = $state[$side]['board'][$slot];
            if (!is_array($sourceCard)) continue;

            $abType = trim(strtolower((string)($sourceCard['ability_type'] ?? 'none')));
            if ($abType === 'debuff_other') {
                triggerBoardBuffDebuff($sourceCard, $state['p1']['board'], $state['p2']['board'], $events, $log);
                collectDestroyedCards($state['p1']['board'], 'p1', $events, $log, 'Debuff / Aura');
                collectDestroyedCards($state['p2']['board'], 'p2', $events, $log, 'Debuff / Aura');
            }
        }
    }

    collectDestroyedCards($state['p1']['board'], 'p1', $events, $log, 'Debuff / Aura');
    collectDestroyedCards($state['p2']['board'], 'p2', $events, $log, 'Debuff / Aura');

    if (!empty($state['active_terrain_config']) && is_array($state['active_terrain_config'])) {
        applyStartOfTurnTerrainEffects(
            $state['active_terrain_config'],
            $state['p1']['board'],
            $state['p2']['board'],
            $events,
            $log
        );

        collectDestroyedCards($state['p1']['board'], 'p1', $events, $log, 'Terrain Shift');
        collectDestroyedCards($state['p2']['board'], 'p2', $events, $log, 'Terrain Shift');
    }

    foreach (['p1', 'p2'] as $side) {
        for ($i = 0; $i < 5; $i++) {
            if (is_array($state[$side]['board'][$i])) {
                $c = &$state[$side]['board'][$i];
                $c['max_hp'] = max((int)$c['max_hp'], (int)$c['health']);
                $c['cur_hp'] = max(0, min((int)$c['cur_hp'], (int)$c['health']));
                unset($c);
            }
        }
    }

    $p1Hp = (int)$match['p1_hp'];
    $p2Hp = (int)$match['p2_hp'];

    for ($lane = 0; $lane < 5; $lane++) {
        $c1 = $state['p1']['board'][$lane];
        $c2 = $state['p2']['board'][$lane];

        if ($c1 === null && $c2 === null) {
            $events[] = ['type' => 'lane_empty', 'lane' => $lane];
            continue;
        }

        if ($c1 !== null && $c2 === null) {
            $dmg = max(0, (int)$c1['cur_atk']);
            $p2Hp -= $dmg;
            $events[] = [
                'type' => 'direct_attack',
                'lane' => $lane,
                'attacker' => 'p1',
                'card' => $c1,
                'damage' => $dmg,
                'p1_hp' => $p1Hp,
                'p2_hp' => $p2Hp
            ];
            $log[] = "⚔️ Lane " . ($lane + 1) . ": <strong>{$c1['name']}</strong> directly strikes {$p2Name} for <strong>{$dmg}</strong> damage! ({$p2Name} HP: {$p2Hp})";
        } elseif ($c1 === null && $c2 !== null) {
            $dmg = max(0, (int)$c2['cur_atk']);
            $p1Hp -= $dmg;
            $events[] = [
                'type' => 'direct_attack',
                'lane' => $lane,
                'attacker' => 'p2',
                'card' => $c2,
                'damage' => $dmg,
                'p1_hp' => $p1Hp,
                'p2_hp' => $p2Hp
            ];
            $log[] = "⚔️ Lane " . ($lane + 1) . ": <strong>{$c2['name']}</strong> directly strikes {$p1Name} for <strong>{$dmg}</strong> damage! ({$p1Name} HP: {$p1Hp})";
        } else {
            $c1Before = $c1;
            $c2Before = $c2;

            $dmgTo1 = max(0, (int)$c2['cur_atk'] - (int)$c1['cur_def']);
            $dmgTo2 = max(0, (int)$c1['cur_atk'] - (int)$c2['cur_def']);

            $c1['cur_hp'] = max(0, (int)$c1['cur_hp'] - $dmgTo1);
            $c2['cur_hp'] = max(0, (int)$c2['cur_hp'] - $dmgTo2);

            $c1Died = $c1['cur_hp'] <= 0;
            $c2Died = $c2['cur_hp'] <= 0;

            $events[] = [
                'type' => 'card_duel',
                'lane' => $lane,
                'c1_before' => $c1Before,
                'c2_before' => $c2Before,
                'c1' => $c1,
                'c2' => $c2,
                'dmg_to_1' => $dmgTo1,
                'dmg_to_2' => $dmgTo2,
                'c1_died' => $c1Died,
                'c2_died' => $c2Died
            ];

            $log[] = "💥 Lane " . ($lane + 1) . ": <strong>{$c1['name']}</strong> ({$c1['cur_atk']} ATK / {$c1['cur_def']} DEF) vs <strong>{$c2['name']}</strong> ({$c2['cur_atk']} ATK / {$c2['cur_def']} DEF) → {$c1['name']} took {$dmgTo1} dmg ({$c1['cur_hp']} HP), {$c2['name']} took {$dmgTo2} dmg ({$c2['cur_hp']} HP).";

            $state['p1']['board'][$lane] = $c1Died ? null : $c1;
            $state['p2']['board'][$lane] = $c2Died ? null : $c2;
        }
    }

    $p1Dead = $p1Hp <= 0;
    $p2Dead = $p2Hp <= 0;

    if ($p1Dead || $p2Dead) {
        $match['status'] = 'finished';
        if ($p1Dead && $p2Dead) {
            $match['winner_id'] = null;
            $match['result_text'] = 'DRAW! Both Commanders fell in battle!';
            $log[] = "🤝 MATCH OVER: DRAW! Both players dropped below 0 HP.";
            $pdo->prepare("UPDATE users SET draws = draws + 1 WHERE id IN (?, ?)")->execute([$match['player1_id'], $match['player2_id']]);
        } elseif ($p2Dead) {
            $match['winner_id'] = $match['player1_id'];
            $match['result_text'] = "{$p1Name} WINS!";
            $log[] = "🏆 MATCH OVER: {$p1Name} is Victorious!";
            $reward = match($match['ai_difficulty']) {
                'easy' => 50, 'medium' => 100, 'hard' => 180, 'boss' => 300, default => 200
            };
            $pdo->prepare("UPDATE users SET wins = wins + 1, gold = gold + ? WHERE id = ?")->execute([$reward, $match['player1_id']]);
            if (!$match['is_ai_match']) {
                $pdo->prepare("UPDATE users SET losses = losses + 1 WHERE id = ?")->execute([$match['player2_id']]);
            }
        } else {
            $match['winner_id'] = $match['player2_id'];
            $match['result_text'] = "{$p2Name} WINS!";
            $log[] = "🏆 MATCH OVER: {$p2Name} is Victorious!";
            $pdo->prepare("UPDATE users SET losses = losses + 1 WHERE id = ?")->execute([$match['player1_id']]);
            if (!$match['is_ai_match']) {
                $pdo->prepare("UPDATE users SET wins = wins + 1, gold = gold + 200 WHERE id = ?")->execute([$match['player2_id']]);
            }
        }
    } else {
        $nextTurn = $turn + 1;
        $nextCredits = min(10, $nextTurn);
        $match['turn_number'] = $nextTurn;
        $match['p1_credits'] = $nextCredits;
        $match['p2_credits'] = $nextCredits;
        $match['p1_ready'] = 0;
        $match['p2_ready'] = 0;
        $match['turn_started_at'] = time();

        drawCardForPlayer($state['p1'], $p1Hp, $log, $p1Name);
        drawCardForPlayer($state['p2'], $p2Hp, $log, $p2Name);

        if ($p1Hp <= 0 || $p2Hp <= 0) {
            $match['status'] = 'finished';
            if ($p1Hp <= 0 && $p2Hp <= 0) {
                $match['result_text'] = 'DRAW by Fatigue!';
            } elseif ($p2Hp <= 0) {
                $match['winner_id'] = $match['player1_id'];
                $match['result_text'] = "{$p1Name} WINS by Opponent Fatigue!";
                $pdo->prepare("UPDATE users SET wins = wins + 1, gold = gold + 100 WHERE id = ?")->execute([$match['player1_id']]);
            } else {
                $match['winner_id'] = $match['player2_id'];
                $match['result_text'] = "{$p2Name} WINS by Opponent Fatigue!";
                $pdo->prepare("UPDATE users SET losses = losses + 1 WHERE id = ?")->execute([$match['player1_id']]);
            }
        }
    }

    $match['p1_hp'] = $p1Hp;
    $match['p2_hp'] = $p2Hp;
    $match['state_json'] = json_encode($state);
    $match['battle_log_json'] = json_encode($log);
    $match['last_turn_events_json'] = json_encode([
        'turn' => $turn,
        'events' => $events
    ]);

    $upd = $pdo->prepare("
        UPDATE matches SET
            status = ?, turn_number = ?, turn_started_at = ?, field_terrain = ?,
            p1_hp = ?, p2_hp = ?, p1_credits = ?, p2_credits = ?,
            p1_ready = ?, p2_ready = ?, state_json = ?, battle_log_json = ?,
            last_turn_events_json = ?, winner_id = ?, result_text = ?
        WHERE id = ?
    ");
    $upd->execute([
        $match['status'], $match['turn_number'], $match['turn_started_at'], $match['field_terrain'],
        $match['p1_hp'], $match['p2_hp'], $match['p1_credits'], $match['p2_credits'],
        $match['p1_ready'], $match['p2_ready'], $match['state_json'], $match['battle_log_json'],
        $match['last_turn_events_json'], $match['winner_id'], $match['result_text'],
        $match['id']
    ]);
}

if ($action === 'create_ai') {
    $aiId = (int)($_POST['ai_id'] ?? 2);
    $aiStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND is_ai = 1");
    $aiStmt->execute([$aiId]);
    $aiUser = $aiStmt->fetch();
    if (!$aiUser) die("Invalid AI opponent.");

    $p1User = getCurrentUser($pdo);
    $p1Deck = buildUserDeckCards($pdo, $userId);
    $chosenBossTheme = null;
    $p2Deck = buildAIDeckCards($pdo, $aiUser['ai_difficulty'], $chosenBossTheme);

    $p1Hand = array_splice($p1Deck, 0, 4);
    $p2Hand = array_splice($p2Deck, 0, 4);

    $state = [
        'p1' => [
            'id' => $p1User['id'],
            'username' => $p1User['username'],
            'avatar' => $p1User['avatar'],
            'deck' => $p1Deck,
            'hand' => $p1Hand,
            'board' => [null, null, null, null, null],
            'staged' => [],
            'credits_spent' => 0
        ],
        'p2' => [
            'id' => $aiUser['id'],
            'username' => $aiUser['username'],
            'avatar' => $aiUser['avatar'],
            'deck' => $p2Deck,
            'hand' => $p2Hand,
            'board' => [null, null, null, null, null],
            'staged' => [],
            'credits_spent' => 0
        ],
        'active_terrain_config' => null,
        'ai_theme' => $chosenBossTheme
    ];

    $startMsg = "⚔️ Match started: {$p1User['username']} vs {$aiUser['username']}!";
    if ($chosenBossTheme !== null) {
        $startMsg .= " (Boss deck: " . strtoupper($chosenBossTheme) . ")";
    }
    $log = [$startMsg];

    $ins = $pdo->prepare("
        INSERT INTO matches (
            player1_id, player2_id, is_ai_match, ai_difficulty, status,
            turn_number, turn_started_at, field_terrain, p1_hp, p2_hp,
            p1_credits, p2_credits, p1_mulligan_done, p2_mulligan_done,
            state_json, battle_log_json, last_turn_events_json
        ) VALUES (?, ?, 1, ?, 'mulligan', 1, ?, 'neutral', 100, 100, 1, 1, 0, 1, ?, ?, '{}')
    ");
    $ins->execute([
        $userId, $aiUser['id'], $aiUser['ai_difficulty'], time(),
        json_encode($state), json_encode($log)
    ]);
    $mid = $pdo->lastInsertId();
    header("Location: ../game.php?match_id=" . $mid);
    exit;
}

if ($action === 'create_pvp') {
    $p1User = getCurrentUser($pdo);
    $p1Deck = buildUserDeckCards($pdo, $userId);
    $p1Hand = array_splice($p1Deck, 0, 4);

    $state = [
        'p1' => [
            'id' => $p1User['id'],
            'username' => $p1User['username'],
            'avatar' => $p1User['avatar'],
            'deck' => $p1Deck,
            'hand' => $p1Hand,
            'board' => [null, null, null, null, null],
            'staged' => [],
            'credits_spent' => 0
        ],
        'p2' => null,
        'active_terrain_config' => null
    ];

    $ins = $pdo->prepare("
        INSERT INTO matches (
            player1_id, is_ai_match, status, turn_number, turn_started_at,
            state_json, battle_log_json, last_turn_events_json
        ) VALUES (?, 0, 'waiting', 1, ?, ?, ?, '{}')
    ");
    $ins->execute([
        $userId, time(), json_encode($state),
        json_encode(["🌐 Room created by {$p1User['username']}. Waiting for opponent..."])
    ]);
    header("Location: ../game.php?match_id=" . $pdo->lastInsertId());
    exit;
}

if ($action === 'join_pvp') {
    $matchId = (int)($_POST['match_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM matches WHERE id = ? AND status = 'waiting' AND player1_id != ?");
    $stmt->execute([$matchId, $userId]);
    $match = $stmt->fetch();
    if (!$match) {
        header("Location: ../lobby.php");
        exit;
    }

    $p2User = getCurrentUser($pdo);
    $p2Deck = buildUserDeckCards($pdo, $userId);
    $p2Hand = array_splice($p2Deck, 0, 4);

    $state = json_decode($match['state_json'], true);
    $state['p2'] = [
        'id' => $p2User['id'],
        'username' => $p2User['username'],
        'avatar' => $p2User['avatar'],
        'deck' => $p2Deck,
        'hand' => $p2Hand,
        'board' => [null, null, null, null, null],
        'staged' => [],
        'credits_spent' => 0
    ];
    if (!isset($state['active_terrain_config'])) {
        $state['active_terrain_config'] = null;
    }

    $log = json_decode($match['battle_log_json'], true);
    $log[] = "⚔️ {$p2User['username']} joined the duel! Choose your opening mulligan.";

    $upd = $pdo->prepare("
        UPDATE matches SET player2_id = ?, status = 'mulligan', turn_started_at = ?, state_json = ?, battle_log_json = ?
        WHERE id = ?
    ");
    $upd->execute([$userId, time(), json_encode($state), json_encode($log), $matchId]);
    header("Location: ../game.php?match_id=" . $matchId);
    exit;
}

if ($action === 'forfeit') {
    $matchId = (int)($_POST['match_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM matches WHERE id = ? AND (player1_id = ? OR player2_id = ?)");
    $stmt->execute([$matchId, $userId, $userId]);
    $match = $stmt->fetch();
    if ($match && $match['status'] !== 'finished') {
        $winnerId = ($match['player1_id'] == $userId) ? $match['player2_id'] : $match['player1_id'];
        $upd = $pdo->prepare("UPDATE matches SET status = 'finished', winner_id = ?, result_text = 'Match Forfeited' WHERE id = ?");
        $upd->execute([$winnerId, $matchId]);
    }
    header("Location: ../lobby.php");
    exit;
}

header('Content-Type: application/json');
$matchId = (int)($_POST['match_id'] ?? $_GET['match_id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM matches WHERE id = ? AND (player1_id = ? OR player2_id = ?)");
$stmt->execute([$matchId, $userId, $userId]);
$match = $stmt->fetch();

if (!$match) {
    echo json_encode(['error' => 'Match not found']);
    exit;
}

$mySide = ($match['player1_id'] == $userId) ? 'p1' : 'p2';
$oppSide = ($mySide === 'p1') ? 'p2' : 'p1';
$state = json_decode($match['state_json'], true);

if ($action === 'mulligan') {
    $swapIndices = json_decode($_POST['swap_indices'] ?? '[]', true);
    if (!is_array($swapIndices)) $swapIndices = [];

    if ($match['status'] === 'mulligan' && !$match[$mySide . '_mulligan_done']) {
        $hand = &$state[$mySide]['hand'];
        $deck = &$state[$mySide]['deck'];

        $returnedCards = [];
        foreach ($swapIndices as $idx) {
            $idx = (int)$idx;
            if (isset($hand[$idx]) && !empty($deck)) {
                $returnedCards[] = $hand[$idx];
                $randKey = array_rand($deck);
                $hand[$idx] = normalizeCardRuntimeStats($deck[$randKey]);
                array_splice($deck, $randKey, 1);
            }
        }
        foreach ($returnedCards as $rc) {
            $deck[] = $rc;
        }
        shuffle($deck);

        $match[$mySide . '_mulligan_done'] = 1;
        $log = json_decode($match['battle_log_json'], true);
        $log[] = "🔄 {$state[$mySide]['username']} swapped " . count($returnedCards) . " starting card(s).";

        if ($match['p1_mulligan_done'] && $match['p2_mulligan_done']) {
            $match['status'] = 'active';
            $match['turn_started_at'] = time();
            $log[] = "🔥 Turn 1 begins! Both players have 60 seconds to play cards secretly.";
        }

        $upd = $pdo->prepare("
            UPDATE matches SET status = ?, turn_started_at = ?, p1_mulligan_done = ?, p2_mulligan_done = ?, state_json = ?, battle_log_json = ?
            WHERE id = ?
        ");
        $upd->execute([
            $match['status'], $match['turn_started_at'],
            $match['p1_mulligan_done'], $match['p2_mulligan_done'],
            json_encode($state), json_encode($log), $matchId
        ]);
    }
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'stage_card') {
    if ($match['status'] !== 'active' || $match[$mySide . '_ready']) {
        echo json_encode(['error' => 'Cannot place card right now']);
        exit;
    }

    $handIndex = (int)($_POST['hand_index'] ?? -1);
    $slot = (int)($_POST['slot'] ?? -1);

    if ($slot < 0 || $slot > 4 || !isset($state[$mySide]['hand'][$handIndex])) {
        echo json_encode(['error' => 'Invalid card or slot']);
        exit;
    }
    if (isset($state[$mySide]['staged'][(string)$slot])) {
        echo json_encode(['error' => 'A card is already staged in this lane slot!']);
        exit;
    }

    $card = normalizeCardRuntimeStats($state[$mySide]['hand'][$handIndex]);
    $availCredits = (int)$match[$mySide . '_credits'] - (int)$state[$mySide]['credits_spent'];

    if ((int)$card['cost'] > $availCredits) {
        echo json_encode(['error' => 'Not enough Credits to play this card!']);
        exit;
    }

    if ($state[$mySide]['board'][$slot] !== null) {
        $state[$mySide]['board'][$slot] = null;
    }

    array_splice($state[$mySide]['hand'], $handIndex, 1);
    $state[$mySide]['staged'][(string)$slot] = $card;
    $state[$mySide]['credits_spent'] += (int)$card['cost'];

    $upd = $pdo->prepare("UPDATE matches SET state_json = ? WHERE id = ?");
    $upd->execute([json_encode($state), $matchId]);
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'unstage_card') {
    if ($match['status'] !== 'active' || $match[$mySide . '_ready']) {
        echo json_encode(['error' => 'Cannot undo staged card now']);
        exit;
    }
    $slot = (string)(int)($_POST['slot'] ?? -1);
    if (isset($state[$mySide]['staged'][$slot])) {
        $card = $state[$mySide]['staged'][$slot];
        unset($state[$mySide]['staged'][$slot]);
        $state[$mySide]['hand'][] = $card;
        $state[$mySide]['credits_spent'] = max(0, (int)$state[$mySide]['credits_spent'] - (int)$card['cost']);

        $upd = $pdo->prepare("UPDATE matches SET state_json = ? WHERE id = ?");
        $upd->execute([json_encode($state), $matchId]);
    }
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'end_turn') {
    if ($match['status'] === 'active') {
        $match[$mySide . '_ready'] = 1;
        $state[$mySide]['credits_spent'] = 0;

        if ($match['is_ai_match']) {
            planAITurn($state['p2'], (int)$match['p2_credits'], (string)($match['ai_difficulty'] ?? 'easy'));
            $state['p2']['credits_spent'] = 0;
            $match['p2_ready'] = 1;
            $match['state_json'] = json_encode($state);
            resolveSimultaneousTurn($pdo, $match);
        } else {
            $match['state_json'] = json_encode($state);
            if ($match['p1_ready'] && $match['p2_ready']) {
                resolveSimultaneousTurn($pdo, $match);
            } else {
                $upd = $pdo->prepare("UPDATE matches SET p1_ready = ?, p2_ready = ?, state_json = ? WHERE id = ?");
                $upd->execute([$match['p1_ready'], $match['p2_ready'], $match['state_json'], $matchId]);
            }
        }
    }
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'poll') {
    if ($match['status'] === 'active') {
        $elapsed = time() - (int)$match['turn_started_at'];
        if ($elapsed >= 60) {
            $state['p1']['credits_spent'] = 0;
            $state['p2']['credits_spent'] = 0;
            if ($match['is_ai_match']) {
                planAITurn($state['p2'], (int)$match['p2_credits'], (string)($match['ai_difficulty'] ?? 'easy'));
            }
            $match['state_json'] = json_encode($state);
            resolveSimultaneousTurn($pdo, $match);
            $stmt->execute([$matchId, $userId, $userId]);
            $match = $stmt->fetch();
            $state = json_decode($match['state_json'], true);
        }
    }

    $timeLeft = ($match['status'] === 'active') ? max(0, 60 - (time() - (int)$match['turn_started_at'])) : 60;

    $oppData = null;
    if ($state[$oppSide] !== null) {
        $oppData = [
            'username' => $state[$oppSide]['username'],
            'avatar' => $state[$oppSide]['avatar'],
            'deck_count' => count($state[$oppSide]['deck']),
            'hand_count' => count($state[$oppSide]['hand']),
            'board' => $state[$oppSide]['board'],
            'ready' => (bool)$match[$oppSide . '_ready']
        ];
    }

    $myData = [
        'username' => $state[$mySide]['username'],
        'avatar' => $state[$mySide]['avatar'],
        'deck_count' => count($state[$mySide]['deck']),
        'hand' => $state[$mySide]['hand'],
        'board' => $state[$mySide]['board'],
        'staged' => $state[$mySide]['staged'],
        'credits_total' => (int)$match[$mySide . '_credits'],
        'credits_avail' => (int)$match[$mySide . '_credits'] - (int)$state[$mySide]['credits_spent'],
        'ready' => (bool)$match[$mySide . '_ready'],
        'mulligan_done' => (bool)$match[$mySide . '_mulligan_done']
    ];

    echo json_encode([
        'match_id' => (int)$match['id'],
        'status' => $match['status'],
        'turn_number' => (int)$match['turn_number'],
        'time_left' => $timeLeft,
        'field_terrain' => $match['field_terrain'],
        'active_terrain_config' => $state['active_terrain_config'] ?? null,
        'my_side' => $mySide,
        'my_hp' => (int)$match[$mySide . '_hp'],
        'opp_hp' => (int)$match[$oppSide . '_hp'],
        'opp_credits' => (int)$match[$oppSide . '_credits'],
        'me' => $myData,
        'opp' => $oppData,
        'battle_log' => json_decode($match['battle_log_json'], true),
        'last_turn_events' => json_decode($match['last_turn_events_json'], true),
        'winner_id' => $match['winner_id'],
        'result_text' => $match['result_text']
    ]);
    exit;
}
