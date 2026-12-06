/* Norway transfer: order list and order screen (CWOT plugin) */
document.addEventListener('click', function (event) {
    var target = event.target.closest ? event.target : event.target.parentElement;

    // The greyed-out list icon only carries the tooltip, and a control that
    // already fired its request must not fire another one.
    if (target.closest('.wc-action-button-cwot-norway-transfer-done, .cwot-busy')) {
        event.preventDefault();
        return;
    }

    var mistake = target.closest('.cwot-norway-transfer-mistake');
    if (mistake && !window.confirm(mistake.getAttribute('data-confirm'))) {
        event.preventDefault();
        return;
    }

    // Each request records a transfer and may email the customer: let the
    // first click navigate, then block the control until the page reloads.
    var control = mistake || target.closest('.wc-action-button-cwot-norway-transfer, .cwot-norway-transfer-record');
    if (control) {
        control.classList.add('cwot-busy');
        control.setAttribute('aria-disabled', 'true');
    }
});
