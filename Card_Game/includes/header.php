<?php
$currentUser = getCurrentUser($pdo);
$currentPage = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AetherClash TCG</title>
    <link rel="icon" href="https://cdn-icons-png.flaticon.com/512/2085/2085841.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@700;900&family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<?php if ($currentUser): ?>
<nav class="navbar">
    <a href="index.php" class="nav-brand">
        <i class="fa-solid fa-dragon"></i> AETHER<span>CLASH</span>
    </a>
    <div class="nav-links">
        <a href="index.php" class="<?= $currentPage === 'index.php' ? 'active' : '' ?>"><i class="fa-solid fa-user-shield"></i> Profile</a>
        <a href="shop.php" class="<?= $currentPage === 'shop.php' ? 'active' : '' ?>"><i class="fa-solid fa-store"></i> Card Shop</a>
        <a href="deck.php" class="<?= $currentPage === 'deck.php' ? 'active' : '' ?>"><i class="fa-solid fa-layer-group"></i> Deck Builder</a>
        <a href="lobby.php" class="nav-play <?= in_array($currentPage, ['lobby.php','game.php']) ? 'active' : '' ?>"><i class="fa-solid fa-swords"></i> Play Arena</a>
        <?php if ($currentUser['is_admin']): ?>
            <a href="admin.php" class="nav-admin <?= $currentPage === 'admin.php' ? 'active' : '' ?>"><i class="fa-solid fa-crown"></i> Admin</a>
        <?php endif; ?>
    </div>
    <div class="nav-user">
        <div class="gold-pill"><i class="fa-solid fa-coins"></i> <span id="nav-gold"><?= number_format($currentUser['gold']) ?></span></div>
        <img src="<?= htmlspecialchars($currentUser['avatar']) ?>" alt="Avatar" class="nav-avatar">
        <span class="nav-username"><?= htmlspecialchars($currentUser['username']) ?></span>
        <a href="logout.php" class="btn-logout" title="Logout"><i class="fa-solid fa-right-from-bracket"></i></a>
    </div>
</nav>
<?php endif; ?>
<main class="main-container">