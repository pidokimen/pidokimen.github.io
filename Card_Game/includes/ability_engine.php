<?php
// includes/ability_engine.php

function ensureCardFieldStats(array $card): array {
    if (!isset($card['attack']))  $card['attack'] = 0;
    if (!isset($card['defence'])) $card['defence'] = 0;
    if (!isset($card['health']))  $card['health'] = 1;

    if (!isset($card['cur_atk'])) $card['cur_atk'] = (int)$card['attack'];
    if (!isset($card['cur_def'])) $card['cur_def'] = (int)$card['defence'];
    if (!isset($card['cur_hp']))  $card['cur_hp']  = (int)$card['health'];

    return $card;
}

function resolveCardElementType(array $card): string {
    $raw = $card['type'] ?? ($card['card_type'] ?? ($card['element'] ?? ''));
    $clean = trim(strtolower((string)$raw));
    return $clean !== '' ? $clean : 'neutral';
}

/**
 * Trajno spremeni ATK, DEF in/ali HP izbrani karti na polju.
 */
function applyPermanentStatDelta(array $card, int $dAtk = 0, int $dDef = 0, int $dHp = 0): array {
    $card = ensureCardFieldStats($card);

    $card['attack']  = max(0, (int)$card['attack'] + $dAtk);
    $card['defence'] = max(0, (int)$card['defence'] + $dDef);
    $card['health']  = max(0, (int)$card['health'] + $dHp);

    $card['cur_atk'] = max(0, (int)$card['cur_atk'] + $dAtk);
    $card['cur_def'] = max(0, (int)$card['cur_def'] + $dDef);
    $card['cur_hp']  = max(0, (int)$card['cur_hp'] + $dHp);

    return $card;
}

/**
 * Sproži buff_same ali debuff_other na kartah na polju.
 * buff_same -> velja IZKLJUČNO za karte istega tipa kot vir (npr. medieval -> samo medieval).
 * debuff_other -> velja IZKLJUČNO za karte drugačnega tipa kot vir.
 */
function triggerBoardBuffDebuff(array $sourceCard, array &$p1Board, array &$p2Board, array &$events, array &$logs): void {
    $abType = trim(strtolower((string)($sourceCard['ability_type'] ?? 'none')));
    if ($abType !== 'buff_same' && $abType !== 'debuff_other') {
        return;
    }

    $srcType = resolveCardElementType($sourceCard);
    $abName  = (string)($sourceCard['ability_name'] ?? 'Ability');

    $fallbackVal = (int)($sourceCard['ability_value'] ?? 0);
    $rawAtk = isset($sourceCard['mod_atk']) ? (int)$sourceCard['mod_atk'] : ($abType === 'buff_same' ? $fallbackVal : -$fallbackVal);
    $rawDef = isset($sourceCard['mod_def']) ? (int)$sourceCard['mod_def'] : 0;
    $rawHp  = isset($sourceCard['mod_hp'])  ? (int)$sourceCard['mod_hp']  : 0;

    if ($rawAtk === 0 && $rawDef === 0 && $rawHp === 0) {
        return;
    }

    $dAtk = ($abType === 'buff_same') ? abs($rawAtk) : -abs($rawAtk);
    $dDef = ($abType === 'buff_same') ? abs($rawDef) : -abs($rawDef);
    $dHp  = ($abType === 'buff_same') ? abs($rawHp)  : -abs($rawHp);

    $affectedCount = 0;

    foreach ([&$p1Board, &$p2Board] as &$boardRef) {
        foreach ($boardRef as $slot => &$targetCard) {
            if (!is_array($targetCard)) continue;
            $tType = resolveCardElementType($targetCard);

            if ($abType === 'buff_same') {
                $matches = ($srcType !== '' && $tType === $srcType);
            } else {
                $matches = ($srcType !== '' && $tType !== $srcType);
            }

            if ($matches) {
                $targetCard = applyPermanentStatDelta($targetCard, $dAtk, $dDef, $dHp);
                $affectedCount++;
            }
        }
        unset($targetCard);
    }
    unset($boardRef);

    $parts = [];
    if ($dHp  !== 0) $parts[] = ($dHp  > 0 ? "+{$dHp}"  : "{$dHp}")  . " HP";
    if ($dAtk !== 0) $parts[] = ($dAtk > 0 ? "+{$dAtk}" : "{$dAtk}") . " ATK";
    if ($dDef !== 0) $parts[] = ($dDef > 0 ? "+{$dDef}" : "{$dDef}") . " DEF";
    $deltaSummary = implode(', ', $parts);

    $events[] = [
        'type'        => $abType,
        'source'      => $sourceCard['name'] ?? 'Card',
        'ability'     => $abName,
        'card_type'   => $srcType,
        'source_type' => $srcType,
        'd_atk'       => $dAtk,
        'd_def'       => $dDef,
        'd_hp'        => $dHp,
        'affected'    => $affectedCount
    ];

    $logs[] = htmlspecialchars((string)($sourceCard['name'] ?? 'Card'))
        . " (" . htmlspecialchars($abName) . " — " . strtoupper($srcType) . ") permanently applies ["
        . htmlspecialchars($deltaSummary) . "] to " . (int)$affectedCount . " matching field card(s).";
}

/**
 * Izvede učinek aktivnega terena na začetku vsake poteze za karte na polju.
 */
function applyStartOfTurnTerrainEffects(array $terrainConfig, array &$p1Board, array &$p2Board, array &$events, array &$logs): void {
    if (empty($terrainConfig)) return;

    $tAtk = (int)($terrainConfig['terrain_atk'] ?? 0);
    $tDef = (int)($terrainConfig['terrain_def'] ?? 0);
    $tHp  = (int)($terrainConfig['terrain_hp'] ?? 0);
    $targetScope = trim(strtolower((string)($terrainConfig['terrain_target'] ?? 'all')));
    if ($targetScope === '') $targetScope = 'all';

    $elemType = trim(strtolower((string)($terrainConfig['type'] ?? 'neutral')));
    $terrainName = (string)($terrainConfig['name'] ?? 'Terrain');

    if ($tAtk === 0 && $tDef === 0 && $tHp === 0) return;

    $hitCount = 0;
    foreach ([&$p1Board, &$p2Board] as &$boardRef) {
        foreach ($boardRef as &$card) {
            if (!is_array($card)) continue;
            $cType = resolveCardElementType($card);

            $applies = false;
            if ($targetScope === 'all') {
                $applies = true;
            } elseif ($targetScope === 'same_type') {
                $applies = ($elemType !== '' && $cType === $elemType);
            } elseif ($targetScope === 'other_type') {
                $applies = ($elemType !== '' && $cType !== $elemType);
            }

            if ($applies) {
                $card = applyPermanentStatDelta($card, $tAtk, $tDef, $tHp);
                $hitCount++;
            }
        }
        unset($card);
    }
    unset($boardRef);

    $parts = [];
    if ($tHp  !== 0) $parts[] = ($tHp  > 0 ? "+{$tHp}"  : "{$tHp}")  . " HP";
    if ($tAtk !== 0) $parts[] = ($tAtk > 0 ? "+{$tAtk}" : "{$tAtk}") . " ATK";
    if ($tDef !== 0) $parts[] = ($tDef > 0 ? "+{$tDef}" : "{$tDef}") . " DEF";

    if (!empty($parts) && $hitCount > 0) {
        $events[] = [
            'type'           => 'terrain_turn_tick',
            'terrain'        => $terrainName,
            'terrain_type'   => $elemType,
            'terrain_target' => $targetScope,
            'd_atk'          => $tAtk,
            'd_def'          => $tDef,
            'd_hp'           => $tHp,
            'affected'       => $hitCount
        ];
        $logs[] = "Start of Turn (" . htmlspecialchars($terrainName) . " — target: " . htmlspecialchars($targetScope) . "): "
            . htmlspecialchars(implode(', ', $parts)) . " on " . (int)$hitCount . " field card(s).";
    }
}