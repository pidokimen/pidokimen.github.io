function inspectCardElement(cardEl) {
    if (!cardEl) return;
    const modal = document.getElementById('cardInspectModal');
    const container = document.getElementById('modalCardContainer');
    container.innerHTML = '';

    const clone = cardEl.cloneNode(true);
    clone.style.transform = 'none';
    clone.style.margin = '0';
    container.appendChild(clone);

    document.getElementById('modalCardName').textContent = cardEl.dataset.name || '';
    const rarity = (cardEl.dataset.rarity || '').toUpperCase();
    const type = (cardEl.dataset.type || '').toUpperCase();
    const cost = cardEl.dataset.cost || '0';
    document.getElementById('modalCardMeta').textContent = `${rarity} • ${type} • Cost: ${cost} Credits`;

    const abName = cardEl.dataset.abname || 'None';
    const abDesc = cardEl.dataset.abdesc || 'This unit relies on raw combat stats.';
    document.getElementById('modalCardAbilityDesc').textContent =
        abName === 'None' ? 'No special ability.' : `${abName}: ${abDesc}`;

    modal.classList.add('open');
}

function closeInspectModal(e) {
    if (!e || e.target.id === 'cardInspectModal') {
        document.getElementById('cardInspectModal').classList.remove('open');
    }
}