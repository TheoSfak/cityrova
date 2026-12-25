<?php /** Tries out an iPhone's GPS from a web page, before the web app records walks. Greek only, linked from nowhere, sends nothing. */ ?>
<!DOCTYPE html>
<html lang="el">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="GPS test">
    <meta name="theme-color" content="#14324A">
    <title>Δοκιμή GPS | CITYROVA</title>
    <link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset('css/gps-test.css')) ?>">
    <script src="<?= e(asset('js/gps-test.js')) ?>" defer></script>
</head>
<body>
<main>
    <h1>Δοκιμή GPS</h1>
    <p>Δείχνει αν αυτό το κινητό μπορεί να καταγράψει μια βόλτα από τον browser. Τίποτα δεν στέλνεται: όλα μένουν στο κινητό σου.</p>

    <section>
        <h2>Τι δοκιμάζουμε</h2>
        <ol>
            <li>Άνοιξε τη σελίδα στο Safari και πάτα «Ξεκίνα». Περπάτα 2 με 3 λεπτά με την οθόνη ανοιχτή και πάτα «Τέλος».</li>
            <li>Πάτα Κοινοποίηση, «Προσθήκη στην οθόνη Αφετηρίας», και άνοιξέ τη από το εικονίδιο. Ξεκίνα ξανά, πάτα «Οθόνη τσέπης», βάλε το κινητό στην τσέπη και περπάτα τουλάχιστον 20 λεπτά.</li>
            <li>Κάπου στη μέση κλείδωσε την οθόνη για 2 λεπτά και ξεκλείδωσέ τη. Θα φανεί ως κενό.</li>
            <li>Στο τέλος κάθε δοκιμής πάτα «Αντιγραφή» και στείλε μας το κείμενο.</li>
        </ol>
    </section>

    <section>
        <h2>Το κινητό</h2>
        <dl id="device"></dl>
    </section>

    <section aria-live="polite">
        <h2>Η καταγραφή</h2>
        <p id="message" class="message" role="status">Δεν έχει ξεκινήσει.</p>
        <dl id="live"></dl>
        <div class="row">
            <button type="button" id="start">Ξεκίνα</button>
            <button type="button" id="pocket" class="quiet" disabled>Οθόνη τσέπης</button>
            <button type="button" id="stop" class="quiet" disabled>Τέλος</button>
        </div>
    </section>

    <section id="result" hidden>
        <h2>Το αποτέλεσμα</h2>
        <pre id="report"></pre>
        <div class="row"><button type="button" id="copy">Αντιγραφή</button></div>
        <p class="small">Το κείμενο έχει μόνο αριθμούς, όχι το πού ήσουν.</p>
    </section>
</main>
<div id="dark" hidden><p id="dark-time">0:00</p><p>Κράτα πατημένο για 2 δευτερόλεπτα για να βγεις.</p></div>
</body>
</html>
