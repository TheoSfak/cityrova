<?php
/**
 * <option>s for a city <select>, grouped by country (about 1,150 cities).
 * @var list<array> $cities CityService::active() rows (country_name, then name order)
 * @var string $selected the selected city id, '' for none
 */
$group = null;
foreach ($cities as $c):
    if ($c['country_name'] !== $group):
        if ($group !== null): ?></optgroup><?php endif;
        $group = $c['country_name']; ?><optgroup label="<?= e($group) ?>"><?php
    endif; ?>
    <option value="<?= (int) $c['id'] ?>"<?= $selected === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
<?php endforeach;
if ($group !== null): ?></optgroup><?php endif;
