<?php if (isset($user) && is_array($user)): ?>
<script>
window.AETHER_SOUND_CONFIG = {
    enabled: <?= ((int)($user['sound_enabled'] ?? 1) === 1) ? 'true' : 'false' ?>,
    volume: <?= (int)($user['sound_volume'] ?? 80) ?>,
    saveUrl: 'api/save_sound.php'
};
</script>
<script src="assets/js/sound.js"></script>
<?php endif; ?>