<?php
require_once 'includes/db.php';

// Nastavi podatke za novega administratorja
$username = 'SuperAdmin2';
$email    = 'superadmin2@aetherclash.local';
$plainPass = 'AdminNova2026!'; // Tukaj nastavi svoje geslo
$avatar   = 'https://api.dicebear.com/7.x/bottts/svg?seed=' . urlencode($username);
$gold     = 99999;

$hash = password_hash($plainPass, PASSWORD_DEFAULT);

$sql = "
    INSERT INTO `users` (`username`, `email`, `password`, `avatar`, `gold`, `is_admin`, `is_ai`, `ai_difficulty`)
    VALUES (?, ?, ?, ?, ?, 1, 0, 'none')
    ON DUPLICATE KEY UPDATE
        `email` = VALUES(`email`),
        `password` = VALUES(`password`),
        `is_admin` = 1,
        `is_ai` = 0,
        `ai_difficulty` = 'none'
";

$stmt = $pdo->prepare($sql);
$stmt->execute([$username, $email, $hash, $avatar, $gold]);

echo "<h2>Admin uporabnik je pripravljen!</h2>";
echo "<p><strong>Uporabniško ime:</strong> " . htmlspecialchars($username) . "</p>";
echo "<p><strong>E-pošta:</strong> " . htmlspecialchars($email) . "</p>";
echo "<p><strong>Geslo:</strong> " . htmlspecialchars($plainPass) . "</p>";
echo "<p><strong>Generiran hash:</strong> <code>" . htmlspecialchars($hash) . "</code></p>";
echo "<p style='color:#d97706;'><strong>Pomembno:</strong> Po uspešni prijavi izbriši datoteko <code>create_admin.php</code>!</p>";