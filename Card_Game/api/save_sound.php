<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
requireLogin();

$user = getCurrentUser($pdo);
$userId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

$soundEnabled = isset($_POST['sound_enabled']) && (string)$_POST['sound_enabled'] === '1' ? 1 : 0;
$soundVolume = isset($_POST['sound_volume']) ? (int)$_POST['sound_volume'] : (int)($user['sound_volume'] ?? 80);
$soundVolume = max(0, min(100, $soundVolume));

$stmt = $pdo->prepare("UPDATE users SET sound_enabled = ?, sound_volume = ? WHERE id = ?");
$stmt->execute([$soundEnabled, $soundVolume, $userId]);

if (!empty($_POST['ajax'])) {
    header('Content-Type: application/json');
    echo json_encode([
        'ok' => true,
        'sound_enabled' => $soundEnabled,
        'sound_volume' => $soundVolume
    ]);
    exit;
}

header("Location: ../profile.php?msg=" . urlencode("Sound settings saved!"));
exit;