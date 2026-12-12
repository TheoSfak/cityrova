<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

use Cityrova\Modules\Walk\WalkProcessor;

/** GPS filtering, distance/pace, privacy masking and Encoded Polyline for a finished walk. */
final class WalkProcessJob implements Job
{
    public function handle(array $payload): void
    {
        ini_set('memory_limit', '512M');
        WalkProcessor::process((int) $payload['session_id']);
        // Challenges count only processed, validated walks: recount the walker's running ones.
        $session = \Cityrova\Modules\Walk\WalkSessionService::find((int) $payload['session_id']);
        if ($session && $session['status'] === 'completed') {
            \Cityrova\Modules\Challenge\ChallengeService::recomputeForUser((int) $session['user_id']);
            // Squads pool their members' validated walks of the week.
            \Cityrova\Modules\Squad\SquadService::walkChanged((int) $session['user_id']);
            // New streets cleared from the fog, and the neighbourhoods the walk went through.
            \Cityrova\Modules\Explore\ExploreService::walkProcessed((int) $session['id']);
            // Landmarks the walk passed join the person's album of place cards.
            \Cityrova\Modules\Explore\PlaceService::walkProcessed((int) $session['id']);
            // Today's mission, measured once the fog and the place cards are in.
            \Cityrova\Modules\Points\MissionService::walkProcessed((int) $session['id']);
        }
    }
}
