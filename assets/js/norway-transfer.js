/* Norway transfer: order list and order screen (CWOT plugin) */
document.addEventListener('click', function (event) {
    var target = event.target.closest ? event.target : event.target.parentElement;

    // The greyed-out list icon only carries the tooltip.
    if (target.closest('.wc-action-button-cwot-norway-transfer-done')) {
        event.preventDefault();
        return;
    }

    var mistake = target.closest('.cwot-norway-transfer-mistake');
    if (mistake && !window.confirm(mistake.getAttribute('data-confirm'))) {
        event.preventDefault();
    }
});
