<?php
require_once 'includes/db.php';
require_once 'includes/functions.php';

if (isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$avatars = getPresetAvatars();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $avatar = $_POST['avatar'] ?? $avatars[0];

    if (!in_array($avatar, $avatars)) {
        $avatar = $avatars[0];
    }

    if (strlen($username) < 3 || strlen($password) < 4 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid username (min 3 chars), email, and password (min 4 chars).";
    } else {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
        $stmt->execute([$username, $email]);
        if ($stmt->fetch()) {
            $error = "Username or email is already taken.";
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $ins = $pdo->prepare("INSERT INTO users (username, email, password, avatar, gold) VALUES (?, ?, ?, ?, 3000)");
            $ins->execute([$username, $email, $hash, $avatar]);
            $newUserId = $pdo->lastInsertId();

            grantStarterPack($pdo, $newUserId);

            $_SESSION['user_id'] = $newUserId;
            header("Location: index.php?welcome=1");
            exit;
        }
    }
}
include 'includes/header.php';
?>
<div class="auth-wrapper">
    <div class="auth-card">
        <div class="auth-header">
            <i class="fa-solid fa-dragon auth-logo"></i>
            <h1>Create Account</h1>
            <p>Join AetherClash & claim <strong>3,000 Gold</strong> + <strong>30 Basic Cards</strong>!</p>
        </div>
        <?php if ($error): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form method="POST" class="auth-form">
            <div class="form-group">
                <label>Username</label>
                <input type="text" name="username" required placeholder="Choose your Commander name">
            </div>
            <div class="form-group">
                <label>Email Address</label>
                <input type="email" name="email" required placeholder="commander@example.com">
            </div>
            <div class="form-group">
                <label>Password</label>
                <input type="password" name="password" required placeholder="Min. 4 characters">
            </div>
            <div class="form-group">
                <label>Select Your Avatar</label>
                <div class="avatar-grid">
                    <?php foreach ($avatars as $idx => $av): ?>
                        <label class="avatar-option">
                            <input type="radio" name="avatar" value="<?= htmlspecialchars($av) ?>" <?= $idx === 0 ? 'checked' : '' ?>>
                            <img src="<?= htmlspecialchars($av) ?>" alt="Avatar">
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-user-plus"></i> Register & Claim Starter Pack</button>
        </form>
        <p class="auth-footer">Already have an account? <a href="login.php">Sign In here</a></p>
    </div>
</div>
<?php include 'includes/footer.php'; ?>