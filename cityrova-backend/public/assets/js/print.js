// Printable pages (a tour's QR codes): the Print button.
document.querySelectorAll('[data-print]').forEach(function (b) {
    b.addEventListener('click', function () { window.print(); });
});
