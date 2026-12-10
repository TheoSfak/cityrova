<?php

declare(strict_types=1);

// Fog of war: fills user_heatmap_visits.area_cell_id (0027) for walks recorded before it: the neighbourhood
// each cell's centre lies in (ExploreService::areaOf). One update per distinct cell.

return static function (): void {
    foreach (\Cityrova\Core\Database::fetchAll('SELECT DISTINCT h3_cell_id FROM user_heatmap_visits WHERE area_cell_id = 0') as $r) {
        \Cityrova\Core\Database::execute(
            'UPDATE user_heatmap_visits SET area_cell_id = :a WHERE h3_cell_id = :c AND area_cell_id = 0',
            ['a' => \Cityrova\Modules\Explore\ExploreService::areaOf((int) $r['h3_cell_id']), 'c' => $r['h3_cell_id']]
        );
    }
};
