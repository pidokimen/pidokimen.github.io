</main>
<!-- Card Inspection Modal -->
<div id="cardInspectModal" class="modal-overlay" onclick="closeInspectModal(event)">
    <div class="modal-card-preview" onclick="event.stopPropagation()">
        <button class="modal-close" onclick="closeInspectModal()">&times;</button>
        <div id="modalCardContainer"></div>
        <div class="modal-card-details">
            <h3 id="modalCardName"></h3>
            <p id="modalCardMeta" class="meta-tags"></p>
            <div class="modal-ability-detail">
                <h4><i class="fa-solid fa-wand-magic-sparkles"></i> Special Ability</h4>
                <p id="modalCardAbilityDesc"></p>
            </div>
        </div>
    </div>
</div>
<script src="assets/js/main.js"></script>
</body>
</html>