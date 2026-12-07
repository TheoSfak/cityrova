<?php

declare(strict_types=1);

// Phase 10 step 1: fills user_search_terms (0012) for every existing profile.
// A PHP migration returns a callable; the Migrator runs it once, in file order, like an SQL file.

return static function (): void {
    \Cityrova\Modules\Social\PeopleSearch::rebuildAll();
};
