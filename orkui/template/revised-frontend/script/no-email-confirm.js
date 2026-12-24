/* Asked when someone tries to create a player with no email address. Declining
 * here is the second time they have said no; only then does onDecline run.
 * Standalone, because the ORK admin page does not load revised.js.
 * opts: { self: bool (they are registering themselves), onAdd: function, onDecline: function } */
window.orkConfirmNoEmail = function(opts) {
    var old = document.getElementById('ork-noemail-overlay');
    if (old) old.remove();

    var overlay = document.createElement('div');
    overlay.id = 'ork-noemail-overlay';
    overlay.className = 'pn-overlay pn-open';
    overlay.style.zIndex = '10200';
    overlay.innerHTML =
        '<div class="pn-modal-box" role="alertdialog" aria-modal="true" aria-labelledby="ork-noemail-title" aria-describedby="ork-noemail-text" style="width:420px;max-width:calc(100vw - 40px)">'
        + '<div class="pn-modal-header"><h3 class="pn-modal-title" id="ork-noemail-title">Continue without an email address?</h3></div>'
        + '<div class="pn-modal-body"><p class="pn-confirm-message" id="ork-noemail-text" style="text-align:left"></p></div>'
        + '<div class="pn-modal-footer">'
        + '<button type="button" class="pn-btn pn-btn-secondary" id="ork-noemail-decline">Continue without email</button>'
        + '<button type="button" class="pn-btn pn-btn-primary" id="ork-noemail-add">Add an email</button>'
        + '</div></div>';
    overlay.querySelector('#ork-noemail-text').textContent = opts.self
        ? 'An email address is strongly recommended for account recovery. Without one, we can\'t send you a new password if you forget yours.'
        : 'An email address is strongly recommended for account recovery. Without one, this player can\'t reset a forgotten password by email.';

    function close() {
        document.removeEventListener('keydown', onKey, true);
        overlay.remove();
    }
    function add() { close(); opts.onAdd(); }
    function onKey(e) {
        if (e.key === 'Escape') { e.stopPropagation(); add(); return; }
        if (e.key !== 'Tab') return;
        // Two buttons: keep Tab moving between them.
        e.preventDefault();
        var a = overlay.querySelector('#ork-noemail-add');
        var d = overlay.querySelector('#ork-noemail-decline');
        (document.activeElement === a ? d : a).focus();
    }
    overlay.querySelector('#ork-noemail-add').addEventListener('click', add);
    overlay.querySelector('#ork-noemail-decline').addEventListener('click', function() { close(); opts.onDecline(); });
    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(overlay);
    overlay.querySelector('#ork-noemail-add').focus();
};
