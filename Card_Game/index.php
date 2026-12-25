<?php
require_once 'includes/db.php';
require_once 'includes/functions.php';
requireLogin();

$user = getCurrentUser($pdo);
$avatars = getPresetAvatars();
$msg = '';
$err = '';

if (isset($_GET['welcome'])) {
    $msg = "Account created! You received 1,000 Gold and 30 Basic Cards in your collection & deck.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $newUsername = trim($_POST['username'] ?? '');
    $newEmail = trim($_POST['email'] ?? '');
    $newAvatar = $_POST['avatar'] ?? $user['avatar'];
    $newPass = $_POST['new_password'] ?? '';

    if (!in_array($newAvatar, $avatars)) {
        $newAvatar = $user['avatar'];
    }

    if (strlen($newUsername) < 3 || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        $err = "Please provide a valid username (min 3 chars) and email.";
    } else {
        $check = $pdo->prepare("SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ?");
        $check->execute([$newUsername, $newEmail, $user['id']]);
        if ($check->fetch()) {
            $err = "Username or email is already used by another player.";
        } else {
            if (!empty($newPass)) {
                $hash = password_hash($newPass, PASSWORD_DEFAULT);
                $upd = $pdo->prepare("UPDATE users SET username = ?, email = ?, avatar = ?, password = ? WHERE id = ?");
                $upd->execute([$newUsername, $newEmail, $newAvatar, $hash, $user['id']]);
            } else {
                $upd = $pdo->prepare("UPDATE users SET username = ?, email = ?, avatar = ? WHERE id = ?");
                $upd->execute([$newUsername, $newEmail, $newAvatar, $user['id']]);
            }
            $msg = "Profile updated successfully!";
            $user = getCurrentUser($pdo);
        }
    }
}

$stmtOwned = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM user_cards WHERE user_id = ?");
$stmtOwned->execute([$user['id']]);
$totalOwned = $stmtOwned->fetchColumn();

$stmtDeck = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM user_deck WHERE user_id = ?");
$stmtDeck->execute([$user['id']]);
$totalDeck = $stmtDeck->fetchColumn();

include 'includes/header.php';
?>
<div class="page-header">
    <h1><i class="fa-solid fa-id-card"></i> Commander Profile</h1>
    <p>Manage your identity, inspect your statistics, and customize your avatar.</p>
</div>

<?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= htmlspecialchars($err) ?></div><?php endif; ?>

<div class="profile-grid">
    <div class="glass-panel profile-summary">
        <img src="<?= htmlspecialchars($user['avatar']) ?>" alt="Avatar" class="profile-big-avatar">
        <h2><?= htmlspecialchars($user['username']) ?></h2>
        <span class="role-badge"><?= $user['is_admin'] ? 'Administrator' : 'Duelist' ?></span>
        <div class="stats-row">
            <div class="stat-pill"><span class="val gold-text"><?= number_format($user['gold']) ?></span><span class="lbl">Gold</span></div>
            <div class="stat-pill"><span class="val"><?= $totalOwned ?></span><span class="lbl">Cards Owned</span></div>
            <div class="stat-pill"><span class="val"><?= $totalDeck ?></span><span class="lbl">Deck Size</span></div>
        </div>
        <div class="record-box">
            <div class="rec win"><strong><?= $user['wins'] ?></strong> Wins</div>
            <div class="rec loss"><strong><?= $user['losses'] ?></strong> Losses</div>
            <div class="rec draw"><strong><?= $user['draws'] ?></strong> Draws</div>
        </div>
        <div class="quick-actions">
            <a href="lobby.php" class="btn btn-primary btn-block"><i class="fa-solid fa-swords"></i> Enter Battle Arena</a>
            <a href="shop.php" class="btn btn-secondary btn-block"><i class="fa-solid fa-store"></i> Visit Card Shop</a>
        </div>
    </div>

    <div class="glass-panel profile-edit">
        <h3><i class="fa-solid fa-pen-to-square"></i> Edit Profile Details</h3>
        <form method="POST" class="auth-form">
            <div class="form-group">
                <label>Username</label>
                <input type="text" name="username" value="<?= htmlspecialchars($user['username']) ?>" required>
            </div>
            <div class="form-group">
                <label>Email Address</label>
                <input type="email" name="email" value="<?= htmlspecialchars($user['email']) ?>" required>
            </div>
            <div class="form-group">
                <label>New Password <small>(leave blank to keep current)</small></label>
                <input type="password" name="new_password" placeholder="••••••••">
            </div>
            <div class="form-group">
                <label>Choose Avatar</label>
                <div class="avatar-grid">
                    <?php foreach ($avatars as $av): ?>
                        <label class="avatar-option">
                            <input type="radio" name="avatar" value="<?= htmlspecialchars($av) ?>" <?= $user['avatar'] === $av ? 'checked' : '' ?>>
                            <img src="<?= htmlspecialchars($av) ?>" alt="Avatar">
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Save Changes</button>
        </form>
    </div>
</div>
<?php include 'includes/footer.php'; ?>