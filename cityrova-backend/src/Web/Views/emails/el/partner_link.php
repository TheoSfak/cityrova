<h1 style="font-size:22px;margin:0 0 12px;">Καλώς ήρθες στο CITYROVA, <?= e($name) ?>!</h1>
<p>Αυτή είναι η σελίδα του καταστήματός σου. Από εκεί:</p>
<ul>
    <li><strong>φτιάχνεις τις προσφορές σου:</strong> τι κερδίζει ο πελάτης, σε ποιο προϊόν, πόσα κουπόνια και για πόσο καιρό,</li>
    <li><strong>εξαργυρώνεις τα κουπόνια</strong> στο ταμείο, με τον κωδικό ή σαρώνοντας το QR του πελάτη,</li>
    <li><strong>βλέπεις</strong> πόσα κουπόνια δόθηκαν και πόσα εξαργυρώθηκαν.</li>
</ul>
<p><a href="<?= e($url) ?>" style="display:inline-block;background:#14324A;color:#ffffff;padding:12px 20px;border-radius:10px;text-decoration:none;font-weight:600;">Άνοιξε τη σελίδα του καταστήματος</a></p>
<p>Άνοιξέ τη μία φορά στο κινητό που κρατάς στο ταμείο. Από εκεί και πέρα, όταν σαρώνεις με την κάμερα το QR ενός πελάτη, θα ανοίγει κατευθείαν η εξαργύρωση.</p>
<?php if (!empty($free_until)): ?><p>🎉 Η συμμετοχή σου είναι δωρεάν έως τις <strong><?= e(date('d/m/Y', strtotime((string) $free_until))) ?></strong>.</p><?php endif; ?>
<p style="color:#6b6b6b;font-size:13px;">Ο σύνδεσμος λειτουργεί σαν κωδικός: μην τον προωθήσεις εκτός καταστήματος. Αν χαθεί, γράψε μας και θα σου στείλουμε νέο.</p>
<p style="color:#6b6b6b;font-size:13px;"><?= e($url) ?></p>
