<?php /** @var string $content */ /** @var string $subject */ ?><!DOCTYPE html>
<html lang="el">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title><?= e($subject) ?></title></head>
<body style="margin:0;padding:0;background:#EEF2EF;font-family:'Segoe UI',Roboto,Arial,sans-serif;color:#14324A;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#EEF2EF;padding:32px 12px;">
<tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:18px;">
<tr><td style="padding:28px 32px 8px;font-weight:800;letter-spacing:2px;font-size:16px;color:#14324A;">CITYROVA</td></tr>
<tr><td style="padding:8px 32px 32px;font-size:16px;line-height:1.55;">
<?= $content ?>
</td></tr>
</table>
<p style="max-width:520px;font-size:12px;color:#46606F;line-height:1.5;margin:16px auto 0;">
Λαμβάνεις αυτό το email επειδή κάποιος χρησιμοποίησε αυτή τη διεύθυνση στο CITYROVA. Αν δεν ήσουν εσύ, αγνόησέ το.
</p>
</td></tr>
</table>
</body>
</html>
