<?php
/** @var array $post */
$author = $post['author'];
$initial = mb_strtoupper(mb_substr((string) $author['display_name'], 0, 1));
?>
<li class="feed-entry">
    <article class="feed-item post-card">
        <header class="feed-item__head">
            <?php if ($author['avatar_url']): ?>
                <img class="avatar avatar--img" src="<?= e($author['avatar_url']) ?>" alt="" width="36" height="36" loading="lazy">
            <?php else: ?>
                <span class="avatar" aria-hidden="true"><?= e($initial) ?></span>
            <?php endif; ?>
            <p><strong><?= e($author['display_name']) ?></strong>
                <span><?= $post['club'] ? e($post['club']['name']) . ' · ' : '' ?><time datetime="<?= e($post['created_at']) ?>"><?= e(\Cityrova\Support\Dates::friendly($post['created_at'])) ?></time></span></p>
        </header>
        <?php if ($post['type'] === 'club_announcement'): ?><p class="post-card__flag"><?= e(__('public.announcement')) ?></p><?php endif; ?>
        <?php if ($post['type'] === 'achievement' && !empty($post['achievement'])): ?><p class="post-card__flag">🏅 <?= e(__('public.achievement', ['name' => __('achievement.' . $post['achievement'])])) ?></p><?php endif; ?>
        <?php if ($post['text'] !== null): ?><p class="post-card__text"><?= nl2br(e($post['text'])) ?></p><?php endif; ?>
        <?php if ($post['type'] === 'walk_invitation' && !empty($post['walk_event'])): $walk = $post['walk_event']; ?>
            <p class="post-card__flag"><?= e(__('public.walk_invitation')) ?></p>
            <a class="post-card__walk" href="<?= e($walk['web_url']) ?>">
                <b><?= e(\Cityrova\Support\Dates::local($walk['starts_at'], $walk['timezone'] ?? null)->format('j')) ?></b>
                <span><strong><?= e($walk['title']) ?></strong>
                    <small><?= e(\Cityrova\Support\Dates::full($walk['starts_at'], $walk['timezone'] ?? null)) ?> · <?= e($walk['meeting_point_label']) ?></small></span>
            </a>
        <?php endif; ?>
        <?php if (!empty($post['recap'])): $recap = $post['recap']; ?>
            <p class="post-card__flag"><?= e(__('public.recap', ['title' => $recap['title']])) ?></p>
            <p class="post-card__text"><small><?= e(implode(' · ', array_filter([
                \Cityrova\Support\Dates::full($recap['date'], $recap['timezone'] ?? null),
                $recap['city'] ? city_name($recap['city']) : null,
                $recap['more'] ? __('public.recap_people', ['n' => $recap['more']]) : null,
            ]))) ?></small></p>
        <?php endif; ?>
        <?php if (!empty($post['poll'])): ?>
            <ul class="post-card__poll"><?php foreach ($post['poll']['options'] as $o): ?><li><?= e($o['label']) ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
        <?php if (!empty($post['place'])): ?><p class="post-card__text"><small>📍 <?= e($post['place']['name']) ?></small></p><?php endif; ?>
        <?php $photos = array_values(array_filter($post['media'], static fn ($m) => $m['status'] === 'ready')); ?>
        <?php if ($photos): ?>
            <div class="post-card__photos post-card__photos--<?= min(count($photos), 3) ?>">
                <?php foreach (array_slice($photos, 0, 3) as $photo): ?>
                    <img src="<?= e($photo['thumb_url']) ?>" alt="" width="<?= (int) $photo['width'] ?>" height="<?= (int) $photo['height'] ?>" loading="lazy">
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <p class="feed-item__stats">
            <span><strong><?= (int) $post['reaction_count'] ?></strong> <?= e(__('public.reactions')) ?></span>
            <span><strong><?= (int) $post['comment_count'] ?></strong> <?= e(__('public.comments')) ?></span>
        </p>
    </article>
</li>
