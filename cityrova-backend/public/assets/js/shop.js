// The partner shop's page: scans a customer's coupon QR with the phone's back camera, in the page, where the
// browser can read QR codes itself (BarcodeDetector). Elsewhere the button stays hidden and the phone's own
// camera app does the same: the QR is a link to /m/c/{code}, which opens on this page's check.
(function () {
    'use strict';
    var button = document.querySelector('[data-scan]');
    if (!button) return;
    var box = document.querySelector('[data-scanner]');
    var video = box.querySelector('video');
    var stopButton = box.querySelector('[data-scan-stop]');
    var error = document.querySelector('[data-scan-error]');
    var base = button.getAttribute('data-base') || '';
    var stream = null;
    var timer = null;

    if (!('BarcodeDetector' in window) || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return;
    button.hidden = false;

    // A coupon's code: from its link (…/m/c/K7MP2XQA) or the bare 8 characters.
    function codeOf(text) {
        var m = /\/m\/c\/([A-Za-z0-9]{8})(?:[?#].*)?$/.exec(text) || /^\s*([A-Za-z0-9]{8})\s*$/.exec(text);
        return m ? m[1].toUpperCase() : null;
    }

    function stop() {
        if (timer) clearTimeout(timer);
        timer = null;
        if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
        stream = null;
        box.hidden = true;
        button.hidden = false;
    }

    button.addEventListener('click', function () {
        var detector;
        try { detector = new window.BarcodeDetector({ formats: ['qr_code'] }); } catch (e) { error.hidden = false; return; }
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false }).then(function (s) {
            stream = s;
            video.srcObject = s;
            box.hidden = false;
            button.hidden = true;
            error.hidden = true;
            video.play();
            var look = function () {
                if (!stream) return;
                detector.detect(video).then(function (found) {
                    for (var i = 0; i < found.length; i++) {
                        var code = codeOf(found[i].rawValue || '');
                        if (code) {
                            stop();
                            window.location.href = base + code;
                            return;
                        }
                    }
                    timer = setTimeout(look, 250);
                }, function () { timer = setTimeout(look, 500); });
            };
            look();
        }, function () { error.hidden = false; });
    });
    stopButton.addEventListener('click', stop);
    window.addEventListener('pagehide', stop);
})();
