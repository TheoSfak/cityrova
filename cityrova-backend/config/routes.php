<?php

declare(strict_types=1);

use Cityrova\Api\V1\AccountController;
use Cityrova\Api\V1\AuthController;
use Cityrova\Api\V1\BatchController;
use Cityrova\Api\V1\LinkController;
use Cityrova\Api\V1\ChallengeController;
use Cityrova\Api\V1\ClubController;
use Cityrova\Api\V1\EventController;
use Cityrova\Api\V1\MapController;
use Cityrova\Api\V1\MediaController as ApiMediaController;
use Cityrova\Api\V1\LiveLocationController;
use Cityrova\Api\V1\LocationShareController;
use Cityrova\Api\V1\PlannedRouteController;
use Cityrova\Api\V1\TourController;
use Cityrova\Api\V1\MessageController;
use Cityrova\Api\V1\MetaController;
use Cityrova\Api\V1\NotificationController;
use Cityrova\Api\V1\PingController;
use Cityrova\Api\V1\PointsController;
use Cityrova\Api\V1\LeaderboardController;
use Cityrova\Api\V1\MonthController;
use Cityrova\Api\V1\SquadController;
use Cityrova\Api\V1\BingoController;
use Cityrova\Api\V1\MissionController;
use Cityrova\Api\V1\RewardController;
use Cityrova\Api\V1\FogController;
use Cityrova\Api\V1\PlaceController;
use Cityrova\Api\V1\PostController;
use Cityrova\Api\V1\ProfileController;
use Cityrova\Api\V1\SocialController;
use Cityrova\Api\V1\SocialWalkController;
use Cityrova\Api\V1\WalkController;
use Cityrova\Core\Http\Router;
use Cityrova\Core\Middleware\AdminAuth;
use Cityrova\Core\Middleware\ApiAuth;
use Cityrova\Core\Middleware\Cors;
use Cityrova\Core\Middleware\ThrottleRequests;
use Cityrova\Core\Middleware\VerifyCsrf;
use Cityrova\Web\Controllers\AccountDeletionController;
use Cityrova\Web\Controllers\Admin\AdminAuthController;
use Cityrova\Web\Controllers\Admin\AuditController;
use Cityrova\Web\Controllers\Admin\ChallengeAdminController;
use Cityrova\Web\Controllers\Admin\CityAdminController;
use Cityrova\Web\Controllers\Admin\ClubAdminController;
use Cityrova\Web\Controllers\Admin\CuratedController;
use Cityrova\Web\Controllers\Admin\DashboardController;
use Cityrova\Web\Controllers\Admin\EventAdminController;
use Cityrova\Web\Controllers\Admin\JobController;
use Cityrova\Web\Controllers\Admin\MerchantAdminController;
use Cityrova\Web\Controllers\Admin\ModerationController;
use Cityrova\Web\Controllers\Admin\PostAdminController;
use Cityrova\Web\Controllers\Admin\SettingsController;
use Cityrova\Web\Controllers\Admin\TourAdminController;
use Cityrova\Web\Controllers\Admin\UserController;
use Cityrova\Web\Controllers\Admin\WalkAdminController;
use Cityrova\Web\Controllers\AuthPagesController;
use Cityrova\Web\Controllers\ExploreController;
use Cityrova\Web\Controllers\OgImageController;
use Cityrova\Web\Controllers\ExportDownloadController;
use Cityrova\Web\Controllers\HomeController;
use Cityrova\Web\Controllers\MediaController;
use Cityrova\Web\Controllers\PageController;
use Cityrova\Web\Controllers\ShopController;
use Cityrova\Web\Controllers\PublicProfileController;
use Cityrova\Web\Controllers\WebAppController;
use Cityrova\Web\Controllers\WellKnownController;

return static function (Router $r): void {
    // ---------------------------------------------------------------- REST API /api/v1 (JSON)
    $r->group('/api/v1', [new Cors(), new ThrottleRequests('api', 300, 60)], static function (Router $r): void {
        $r->get('/health', [MetaController::class, 'health']);
        $r->get('/meta/announcement', [MetaController::class, 'announcement']);
        $r->get('/countries', [MetaController::class, 'countries']);
        $r->get('/cities', [MetaController::class, 'cities']);
        $r->get('/cities/ranking', [MetaController::class, 'ranking']);
        $r->get('/cities/{id:\d+}', [MetaController::class, 'city']);
        $r->get('/map/config', [MapController::class, 'config']);

        $r->post('/auth/register', [AuthController::class, 'register']);
        $r->post('/auth/login', [AuthController::class, 'login']);
        $r->post('/auth/google', [AuthController::class, 'google']);
        $r->post('/auth/google/web', [AuthController::class, 'googleWeb']);
        $r->post('/auth/refresh', [AuthController::class, 'refresh']);
        $r->delete('/auth/session', [AuthController::class, 'endSession']);
        $r->post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
        $r->post('/auth/reset-password', [AuthController::class, 'resetPassword']);
        $r->post('/auth/resend-verification', [AuthController::class, 'resendVerification']);
        $r->get('/auth/username-available', [AuthController::class, 'usernameAvailable']);

        $r->group('', [new ApiAuth()], static function (Router $r): void {
            $r->post('/auth/logout', [AuthController::class, 'logout']);
            $r->post('/auth/logout-all', [AuthController::class, 'logoutAll']);

            // Several small reads at once
            $r->get('/batch', [BatchController::class, 'index']);

            $r->get('/profile/me', [ProfileController::class, 'me']);
            $r->get('/profile/me/eligibility', [ProfileController::class, 'eligibility']);
            $r->patch('/profile/me', [ProfileController::class, 'update']);
            $r->patch('/profile/me/privacy', [ProfileController::class, 'updatePrivacy']);
            $r->post('/profile/me/password', [ProfileController::class, 'changePassword']);

            $r->post('/account/deletion-request', [AccountController::class, 'requestDeletion']);
            $r->delete('/account/deletion-request', [AccountController::class, 'cancelDeletion']);
            $r->post('/account/export-request', [AccountController::class, 'requestExport']);

            // Media
            $r->post('/media', [ApiMediaController::class, 'upload']);
            $r->get('/media/{id:\d+}', [ApiMediaController::class, 'show']);

            // People & graph
            $r->get('/users/search', [SocialController::class, 'search']);
            $r->get('/users/suggested', [SocialController::class, 'suggested']);
            $r->get('/users/discover', [SocialController::class, 'discover']);
            $r->get('/users/by-username/{username:[a-z0-9._]{3,30}}', [SocialController::class, 'showByUsername']);
            $r->get('/users/{id:\d+}', [SocialController::class, 'show']);
            $r->get('/users/{id:\d+}/posts', [SocialController::class, 'posts']);
            $r->get('/users/{id:\d+}/followers', [SocialController::class, 'followers']);
            $r->get('/users/{id:\d+}/following', [SocialController::class, 'following']);
            $r->post('/users/{id:\d+}/follow', [SocialController::class, 'follow']);
            $r->delete('/users/{id:\d+}/follow', [SocialController::class, 'unfollow']);
            $r->post('/users/{id:\d+}/block', [SocialController::class, 'block']);
            $r->delete('/users/{id:\d+}/block', [SocialController::class, 'unblock']);
            $r->post('/users/{id:\d+}/mute', [SocialController::class, 'mute']);
            $r->delete('/users/{id:\d+}/mute', [SocialController::class, 'unmute']);
            $r->delete('/me/followers/{id:\d+}', [SocialController::class, 'removeFollower']);
            $r->get('/me/follow-requests', [SocialController::class, 'requests']);
            $r->post('/me/follow-requests/{id:\d+}/accept', [SocialController::class, 'acceptRequest']);
            $r->delete('/me/follow-requests/{id:\d+}', [SocialController::class, 'declineRequest']);
            $r->get('/me/buddies', [SocialController::class, 'buddies']);
            $r->get('/me/buddies/follow-back', [SocialController::class, 'followBack']);
            $r->get('/me/buddy-invite', [SocialController::class, 'myInvite']);
            $r->post('/me/buddy-invite/reset', [SocialController::class, 'resetInvite']);
            $r->get('/buddy-invites/{code:[a-z0-9]{10}}', [SocialController::class, 'showInvite']);
            $r->post('/buddy-invites/{code:[a-z0-9]{10}}/accept', [SocialController::class, 'acceptInvite']);
            $r->get('/me/blocked', [SocialController::class, 'blocked']);
            $r->get('/me/muted', [SocialController::class, 'muted']);
            $r->get('/me/saved-posts', [PostController::class, 'saved']);

            // Posts & feeds
            $r->get('/feed', [PostController::class, 'home']);
            $r->get('/feed/public', [PostController::class, 'public']);
            $r->get('/feed/city', [PostController::class, 'city']);
            $r->get('/me/memories', [PostController::class, 'memories']);
            $r->get('/me/can-poll', [PostController::class, 'canPoll']);
            $r->get('/themes/current', [PostController::class, 'theme']);
            $r->get('/themes/{week:20\d{2}-W\d{2}}/posts', [PostController::class, 'themePosts']);
            $r->get('/mentions/suggest', [PostController::class, 'mentionable']);
            $r->post('/posts', [PostController::class, 'create']);
            $r->get('/posts/{id:\d+}', [PostController::class, 'show']);
            $r->patch('/posts/{id:\d+}', [PostController::class, 'update']);
            $r->delete('/posts/{id:\d+}', [PostController::class, 'delete']);
            $r->put('/posts/{id:\d+}/reaction', [PostController::class, 'react']);
            $r->delete('/posts/{id:\d+}/reaction', [PostController::class, 'unreact']);
            $r->get('/posts/{id:\d+}/reactions', [PostController::class, 'reactors']);
            $r->put('/posts/{id:\d+}/vote', [PostController::class, 'vote']);
            $r->get('/posts/{id:\d+}/comments', [PostController::class, 'comments']);
            $r->post('/posts/{id:\d+}/comments', [PostController::class, 'comment']);
            $r->patch('/comments/{id:\d+}', [PostController::class, 'updateComment']);
            $r->delete('/comments/{id:\d+}', [PostController::class, 'deleteComment']);
            $r->get('/comments/{id:\d+}/replies', [PostController::class, 'replies']);
            $r->put('/comments/{id:\d+}/heart', [PostController::class, 'heart']);
            $r->delete('/comments/{id:\d+}/heart', [PostController::class, 'unheart']);
            $r->post('/posts/{id:\d+}/save', [PostController::class, 'save']);
            $r->delete('/posts/{id:\d+}/save', [PostController::class, 'unsave']);

            // Walking clubs
            $r->get('/clubs', [ClubController::class, 'index']);
            $r->post('/clubs', [ClubController::class, 'create']);
            $r->get('/clubs/{id:\d+}', [ClubController::class, 'show']);
            $r->patch('/clubs/{id:\d+}', [ClubController::class, 'update']);
            $r->delete('/clubs/{id:\d+}', [ClubController::class, 'destroy']);
            $r->get('/clubs/{id:\d+}/deletion', [ClubController::class, 'deletion']);
            $r->get('/clubs/{id:\d+}/posts', [ClubController::class, 'posts']);
            $r->post('/clubs/{id:\d+}/join', [ClubController::class, 'join']);
            $r->delete('/clubs/{id:\d+}/membership', [ClubController::class, 'leave']);
            $r->get('/clubs/{id:\d+}/members', [ClubController::class, 'members']);
            $r->post('/clubs/{id:\d+}/members/{userId:\d+}/approve', [ClubController::class, 'approve']);
            $r->patch('/clubs/{id:\d+}/members/{userId:\d+}', [ClubController::class, 'setRole']);
            $r->delete('/clubs/{id:\d+}/members/{userId:\d+}', [ClubController::class, 'removeMember']);

            // «Πάμε μια βόλτα;»
            $r->get('/pings', [PingController::class, 'index']);
            $r->post('/pings', [PingController::class, 'create']);
            $r->get('/pings/pulse', [PingController::class, 'pulse']);
            $r->get('/pings/{id:\d+}', [PingController::class, 'show']);
            $r->delete('/pings/{id:\d+}', [PingController::class, 'cancel']);
            $r->put('/pings/{id:\d+}/response', [PingController::class, 'respond']);
            $r->post('/pings/{id:\d+}/seen', [PingController::class, 'seen']);
            $r->get('/pings/{id:\d+}/messages', [PingController::class, 'messages']);
            $r->post('/pings/{id:\d+}/messages', [PingController::class, 'postMessage']);
            $r->delete('/pings/{id:\d+}/messages/{messageId:\d+}', [PingController::class, 'deleteMessage']);

            // Group walks, event chat (smart polling) and after-party album
            $r->get('/walk-events', [EventController::class, 'index']);
            $r->post('/walk-events', [EventController::class, 'create']);
            $r->get('/walk-events/{id:\d+}', [EventController::class, 'show']);
            $r->patch('/walk-events/{id:\d+}', [EventController::class, 'update']);
            $r->post('/walk-events/{id:\d+}/repeat', [EventController::class, 'repeat']);
            $r->post('/walk-events/{id:\d+}/cancel', [EventController::class, 'cancel']);
            $r->post('/walk-events/{id:\d+}/join-requests', [EventController::class, 'join']);
            $r->get('/walk-events/{id:\d+}/join-requests', [EventController::class, 'requests']);
            $r->post('/walk-events/{id:\d+}/join-requests/{userId:\d+}', [EventController::class, 'decide']);
            $r->delete('/walk-events/{id:\d+}/participation', [EventController::class, 'leave']);
            $r->get('/walk-events/{id:\d+}/participants', [EventController::class, 'participants']);
            $r->delete('/walk-events/{id:\d+}/participants/{userId:\d+}', [EventController::class, 'removeParticipant']);
            $r->post('/walk-events/{id:\d+}/invites', [EventController::class, 'invite']);
            $r->post('/walk-events/{id:\d+}/thanks', [EventController::class, 'thank']);
            $r->post('/walk-events/{id:\d+}/recap', [EventController::class, 'recap']);
            $r->put('/walk-events/{id:\d+}/recap/name', [EventController::class, 'recapName']);
            $r->put('/walk-events/{id:\d+}/again', [EventController::class, 'again']);
            $r->delete('/walk-events/{id:\d+}/again', [EventController::class, 'notAgain']);
            $r->get('/walk-events/{id:\d+}/messages', [EventController::class, 'messages']);
            $r->post('/walk-events/{id:\d+}/messages', [EventController::class, 'postMessage']);
            $r->delete('/walk-events/{id:\d+}/messages/{messageId:\d+}', [EventController::class, 'deleteMessage']);
            $r->get('/walk-events/{id:\d+}/album', [EventController::class, 'album']);
            $r->post('/walk-events/{id:\d+}/album', [EventController::class, 'addPhotos']);

            // GPS engine: recorded walks (owner only), routes, privacy zones
            $r->get('/walk-sessions', [WalkController::class, 'index']);
            $r->post('/walk-sessions', [WalkController::class, 'start']);
            $r->get('/walk-sessions/{id:\d+}', [WalkController::class, 'show']);
            $r->delete('/walk-sessions/{id:\d+}', [WalkController::class, 'delete']);
            $r->post('/walk-sessions/{id:\d+}/points:batch', [WalkController::class, 'points']);
            $r->post('/walk-sessions/{id:\d+}/pause', [WalkController::class, 'pause']);
            $r->post('/walk-sessions/{id:\d+}/resume', [WalkController::class, 'resume']);
            $r->post('/walk-sessions/{id:\d+}/finish', [WalkController::class, 'finish']);
            $r->post('/walk-sessions/{id:\d+}/cancel', [WalkController::class, 'cancel']);
            $r->get('/routes/{id:\d+}', [WalkController::class, 'route']);
            $r->patch('/routes/{id:\d+}', [WalkController::class, 'updateRoute']);
            $r->get('/safety/privacy-zones', [WalkController::class, 'zones']);
            $r->post('/safety/privacy-zones', [WalkController::class, 'createZone']);
            $r->delete('/safety/privacy-zones/{id:\d+}', [WalkController::class, 'deleteZone']);

            // Walks meet the social graph: live cheers, co-walking, moments, publishing, co-walk album
            $r->patch('/walk-sessions/{id:\d+}', [SocialWalkController::class, 'updateSession']);
            $r->get('/live-walks', [SocialWalkController::class, 'liveWalks']);
            $r->post('/walk-sessions/{id:\d+}/cheers', [SocialWalkController::class, 'cheer']);
            $r->get('/walk-sessions/{id:\d+}/companions', [SocialWalkController::class, 'companions']);
            $r->post('/walk-sessions/{id:\d+}/companions', [SocialWalkController::class, 'tag']);
            $r->get('/walk-sessions/{id:\d+}/companions/suggestions', [SocialWalkController::class, 'suggestions']);
            $r->put('/walk-sessions/{id:\d+}/companions/me', [SocialWalkController::class, 'respond']);
            $r->delete('/walk-sessions/{id:\d+}/companions/{userId:\d+}', [SocialWalkController::class, 'untag']);
            $r->get('/me/cowalk-tags', [SocialWalkController::class, 'myTags']);
            $r->get('/walk-sessions/{id:\d+}/together', [SocialWalkController::class, 'together']);
            $r->get('/walk-sessions/{id:\d+}/moments', [SocialWalkController::class, 'moments']);
            $r->post('/walk-sessions/{id:\d+}/moments', [SocialWalkController::class, 'addMoment']);
            $r->delete('/walk-sessions/{id:\d+}/moments/{momentId:\d+}', [SocialWalkController::class, 'deleteMoment']);
            $r->post('/routes/{id:\d+}/publish', [SocialWalkController::class, 'publish']);
            $r->post('/routes/{id:\d+}/unpublish', [SocialWalkController::class, 'unpublish']);
            $r->post('/posts/{id:\d+}/album', [SocialWalkController::class, 'addAlbumPhotos']);
            $r->delete('/posts/{id:\d+}/album/{mediaId:\d+}', [SocialWalkController::class, 'removeAlbumPhoto']);
            $r->delete('/walk-events/{id:\d+}/album/{photoId:\d+}', [EventController::class, 'removePhoto']);
            $r->patch('/walk-events/{id:\d+}/album/{photoId:\d+}', [EventController::class, 'recapPhoto']);

            // Map: personal heatmap (owner only), city heatmap (aggregated), curated routes, discovery
            $r->get('/heatmap/personal', [MapController::class, 'personal']);
            $r->get('/heatmap/city', [MapController::class, 'city']);
            $r->get('/routes/curated', [MapController::class, 'curated']);
            $r->get('/routes/curated/{id:\d+}', [MapController::class, 'curatedShow']);
            $r->get('/routes/discover', [MapController::class, 'discover']);

            // Direct Messages (Phase 8)
            $r->get('/conversations', [MessageController::class, 'index']);
            $r->post('/conversations', [MessageController::class, 'open']);
            $r->get('/conversations/unread-count', [MessageController::class, 'unread']);
            $r->get('/conversations/{id:\d+}', [MessageController::class, 'show']);
            $r->patch('/conversations/{id:\d+}', [MessageController::class, 'update']);
            $r->delete('/conversations/{id:\d+}', [MessageController::class, 'clear']);
            $r->get('/conversations/{id:\d+}/messages', [MessageController::class, 'messages']);
            $r->post('/conversations/{id:\d+}/messages', [MessageController::class, 'post']);
            $r->delete('/conversations/{id:\d+}/messages/{messageId:\d+}', [MessageController::class, 'delete']);

            // Live Location Sharing (Phase 8): the walker picks buddies; viewers see the latest position
            $r->get('/walk-sessions/{id:\d+}/live-location', [LiveLocationController::class, 'viewers']);
            $r->put('/walk-sessions/{id:\d+}/live-location', [LiveLocationController::class, 'share']);
            $r->get('/live-locations', [LiveLocationController::class, 'index']);
            $r->get('/live-locations/{id:\d+}', [LiveLocationController::class, 'show']);
            $r->delete('/live-locations/{id:\d+}', [LiveLocationController::class, 'dismiss']);

            // "Show where I am" outside a walk (Stage B): to friends for a while, or to an invite's people until they meet
            $r->get('/location-shares', [LocationShareController::class, 'mine']);
            $r->put('/location-shares', [LocationShareController::class, 'share']);
            $r->delete('/location-shares', [LocationShareController::class, 'stopAll']);
            $r->post('/me/position', [LocationShareController::class, 'report']);
            $r->get('/shared-locations', [LocationShareController::class, 'index']);
            $r->delete('/shared-locations/{userId:\d+}', [LocationShareController::class, 'dismiss']);
            $r->get('/pings/{id:\d+}/meet', [LocationShareController::class, 'meet']);
            $r->post('/pings/{id:\d+}/meet', [LocationShareController::class, 'startMeet']);
            $r->delete('/pings/{id:\d+}/meet', [LocationShareController::class, 'stopMeet']);
            // Stage C: drawn routes, walking them, times and challenges.
            $r->post('/routes/plan', [PlannedRouteController::class, 'plan']);
            $r->get('/planned-routes', [PlannedRouteController::class, 'index']);
            $r->post('/planned-routes', [PlannedRouteController::class, 'create']);
            $r->get('/planned-routes/walked', [PlannedRouteController::class, 'walked']);
            $r->get('/planned-routes/{id:\d+}', [PlannedRouteController::class, 'show']);
            $r->patch('/planned-routes/{id:\d+}', [PlannedRouteController::class, 'update']);
            $r->delete('/planned-routes/{id:\d+}', [PlannedRouteController::class, 'delete']);
            $r->post('/planned-routes/{id:\d+}/challenge', [PlannedRouteController::class, 'challenge']);
            $r->put('/walk-sessions/{id:\d+}/planned-route', [PlannedRouteController::class, 'follow']);
            $r->delete('/planned-route-attempts/{id:\d+}', [PlannedRouteController::class, 'removeAttempt']);
            // Walking tours: guides write them on their drawn routes; stops open where they are.
            $r->get('/tours', [TourController::class, 'index']);
            $r->get('/tours/mine', [TourController::class, 'mine']);
            $r->post('/tours', [TourController::class, 'create']);
            $r->get('/tours/{id:\d+}', [TourController::class, 'show']);
            $r->patch('/tours/{id:\d+}', [TourController::class, 'update']);
            $r->delete('/tours/{id:\d+}', [TourController::class, 'delete']);
            $r->post('/tours/{id:\d+}/stops', [TourController::class, 'addStop']);
            $r->put('/tours/{id:\d+}/stops/order', [TourController::class, 'reorder']);
            $r->patch('/tours/{id:\d+}/stops/{stop:\d+}', [TourController::class, 'updateStop']);
            $r->delete('/tours/{id:\d+}/stops/{stop:\d+}', [TourController::class, 'deleteStop']);
            $r->post('/tours/{id:\d+}/stops/{stop:\d+}/unlock', [TourController::class, 'unlock']);
            $r->post('/tours/{id:\d+}/stops/{stop:\d+}/answer', [TourController::class, 'answer']);
            $r->put('/tours/{id:\d+}/rating', [TourController::class, 'rate']);
            $r->post('/guide-applications', [TourController::class, 'applyGuide']);

            // Challenges (Phase 8)
            $r->get('/challenges', [ChallengeController::class, 'index']);
            $r->post('/challenges', [ChallengeController::class, 'create']);
            $r->get('/challenges/{id:\d+}', [ChallengeController::class, 'show']);
            $r->patch('/challenges/{id:\d+}', [ChallengeController::class, 'update']);
            $r->post('/challenges/{id:\d+}/cancel', [ChallengeController::class, 'cancel']);
            $r->post('/challenges/{id:\d+}/join', [ChallengeController::class, 'join']);
            $r->patch('/challenges/{id:\d+}/participation', [ChallengeController::class, 'updateParticipation']);
            $r->delete('/challenges/{id:\d+}/participation', [ChallengeController::class, 'leave']);
            $r->post('/challenges/{id:\d+}/invites', [ChallengeController::class, 'invite']);

            // Points and achievements (Phase 9): the owner's own only
            $r->get('/points', [PointsController::class, 'points']);
            $r->get('/achievements', [PointsController::class, 'achievements']);
            $r->post('/achievements/{code:[a-z0-9_]+}/post', [PointsController::class, 'share']);
            $r->get('/achievements/new', [PointsController::class, 'fresh']);
            $r->post('/achievements/seen', [PointsController::class, 'seen']);
            $r->put('/achievements/pins', [PointsController::class, 'pin']);
            $r->get('/leaderboard', [LeaderboardController::class, 'show']);
            $r->get('/me/month', [MonthController::class, 'show']);

            // Squads: a few Walking Buddies, one weekly goal, a streak; and the weekly bingo card
            $r->get('/squads', [SquadController::class, 'index']);
            $r->post('/squads', [SquadController::class, 'create']);
            $r->get('/squads/{id:\d+}', [SquadController::class, 'show']);
            $r->patch('/squads/{id:\d+}', [SquadController::class, 'update']);
            $r->post('/squads/{id:\d+}/join', [SquadController::class, 'join']);
            $r->delete('/squads/{id:\d+}/membership', [SquadController::class, 'leave']);
            $r->post('/squads/{id:\d+}/invites', [SquadController::class, 'invite']);
            $r->delete('/squads/{id:\d+}/members/{userId:\d+}', [SquadController::class, 'remove']);
            $r->post('/squads/{id:\d+}/nudge', [SquadController::class, 'nudge']);
            $r->get('/bingo', [BingoController::class, 'show']);
            $r->post('/bingo/seen', [BingoController::class, 'seen']);
            $r->get('/missions/today', [MissionController::class, 'today']);
            $r->post('/missions/today', [MissionController::class, 'draw']);
            $r->post('/missions/today/reroll', [MissionController::class, 'reroll']);
            // Treasure chests on the map and the coupons of partner shops
            $r->get('/chests/today', [RewardController::class, 'chests']);
            $r->post('/chests/today', [RewardController::class, 'chests']);
            $r->post('/chests/{id:\d+}/open', [RewardController::class, 'open']);
            $r->get('/coupons', [RewardController::class, 'coupons']);
            $r->get('/coupons/{id:\d+}', [RewardController::class, 'coupon']);
            // Fog of war and neighbourhood turf: the person's own map, and the city's neighbourhoods
            $r->get('/explore', [FogController::class, 'show']);
            $r->get('/explore/brief', [FogController::class, 'brief']);
            $r->get('/places', [PlaceController::class, 'album']);
            $r->get('/places/{id:\d+}', [PlaceController::class, 'show']);
            $r->get('/places/{id:\d+}/posts', [PlaceController::class, 'posts']);

            // Deep links: App Links and the Play Install Referrer, resolved for the signed-in viewer
            $r->get('/links/resolve', [LinkController::class, 'resolve']);

            // Notifications, devices, reports
            $r->get('/notifications', [NotificationController::class, 'index']);
            $r->get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
            $r->post('/notifications/read', [NotificationController::class, 'markRead']);
            $r->post('/devices/push-token', [NotificationController::class, 'registerDevice']);
            $r->delete('/devices/push-token', [NotificationController::class, 'removeDevice']);
            $r->post('/reports', [NotificationController::class, 'report']);
        });
    });

    // ---------------------------------------------------------------- Public website (SSR)
    $r->get('/', [HomeController::class, 'index']);
    $r->get('/privacy', [PageController::class, 'privacy']);
    $r->get('/terms', [PageController::class, 'terms']);
    $r->get('/safety', [PageController::class, 'safety']);
    $r->get('/how-it-works', [PageController::class, 'how']);
    $r->get('/organisers', [PageController::class, 'organisers']);
    $r->get('/partners', [PageController::class, 'partners']);
    // The whole app in the browser: its own page for every address under /app (the app opens the screen it names).
    $r->get('/app', [WebAppController::class, 'show']);
    $r->get('/app/google/start', [WebAppController::class, 'googleStart']);
    $r->get('/app/google/callback', [WebAppController::class, 'googleCallback']);
    $r->get('/app/{path:[a-zA-Z0-9/_-]{1,120}}', [WebAppController::class, 'show']);
    $r->get('/iphone-test', [PageController::class, 'iphoneTest']);
    $r->get('/help', [PageController::class, 'help']);
    $r->get('/about', [PageController::class, 'about']);
    $r->get('/contact', [PageController::class, 'contact']);
    $r->get('/llms.txt', [PageController::class, 'llms']);
    $r->get('/robots.txt', [PageController::class, 'robots']);
    $r->get('/.well-known/assetlinks.json', [WellKnownController::class, 'assetLinks']);
    $r->get('/.well-known/apple-app-site-association', [WellKnownController::class, 'appleAppSiteAssociation']);
    $r->get('/qr/play.svg', [HomeController::class, 'playQr']);
    $r->get('/media/{id:\d+}/{variant:full|thumb}', [MediaController::class, 'show']);
    $r->get('/account/export/{token:[A-Za-z0-9_-]{20,128}}', [ExportDownloadController::class, 'download']);
    $r->get('/@{username:[a-z0-9._]{3,30}}', [PublicProfileController::class, 'user']);
    $r->get('/b/{code:[a-z0-9]{10}}', [PublicProfileController::class, 'buddyInvite']);
    $r->get('/clubs/{slug:[a-z0-9-]{1,90}}', [PublicProfileController::class, 'club']);
    $r->get('/walks/{slug:[a-z0-9-]{3,100}}', [PublicProfileController::class, 'walk']);
    $r->get('/p/{id:\d{1,18}}', [PublicProfileController::class, 'post']);
    $r->get('/r/{slug:[a-z0-9]{8,40}}', [PublicProfileController::class, 'route']);
    $r->get('/r/{slug:[a-z0-9]{8,40}}/qr', [PublicProfileController::class, 'tourQr']);
    $r->get('/explore', [ExploreController::class, 'index']);
    $r->get('/explore/ranking', [ExploreController::class, 'ranking']); // before the city pages: "ranking" is not a city
    $r->get('/explore/country/{code:[a-z]{2}}', [ExploreController::class, 'country']);
    $r->get('/explore/{slug:[a-z0-9-]{2,80}}', [ExploreController::class, 'city']);
    $r->get('/sitemap.xml', [ExploreController::class, 'sitemap']);
    $r->get('/og/{type:route|walk|club|user|city|plan}/{id:\d+}.png', [OgImageController::class, 'show']);

    $r->group('', [new VerifyCsrf()], static function (Router $r): void {
        $r->get('/account-deletion', [AccountDeletionController::class, 'show']);
        $r->post('/account-deletion', [AccountDeletionController::class, 'request']);
        $r->get('/account-deletion/confirm', [AccountDeletionController::class, 'confirmForm']);
        $r->post('/account-deletion/confirm', [AccountDeletionController::class, 'confirm']);

        // Partner shops: the interest form, and the shop's own page (from the emailed link, or email and password)
        $r->post('/partners', [PageController::class, 'partnerLead']);
        $r->get('/m', [ShopController::class, 'home']);
        $r->get('/m/check', [ShopController::class, 'typed']);
        $r->get('/m/c/{code:[A-Za-z0-9]{8}}', [ShopController::class, 'code']);
        $r->get('/m/{token:[a-f0-9]{32}}', [ShopController::class, 'enter']);
        $r->post('/m/login', [ShopController::class, 'signIn']);
        $r->post('/m/forgot', [ShopController::class, 'forgot']);
        $r->post('/m/logout', [ShopController::class, 'logout']);
        $r->post('/m/password', [ShopController::class, 'password']);
        $r->post('/m/redeem', [ShopController::class, 'redeem']);
        $r->post('/m/offers', [ShopController::class, 'offer']);
        $r->post('/m/offers/{id:\d+}/status', [ShopController::class, 'status']);

        $r->get('/verify-email', [AuthPagesController::class, 'verifyEmail']);
        $r->get('/forgot-password', [AuthPagesController::class, 'forgotForm']);
        $r->post('/forgot-password', [AuthPagesController::class, 'forgot']);
        $r->get('/reset-password', [AuthPagesController::class, 'resetForm']);
        $r->post('/reset-password', [AuthPagesController::class, 'reset']);

        // ------------------------------------------------------------ Admin panel
        $r->get('/admin/login', [AdminAuthController::class, 'loginForm']);
        $r->post('/admin/login', [AdminAuthController::class, 'login']);
        $r->post('/admin/logout', [AdminAuthController::class, 'logout']);

        $r->group('/admin', [new AdminAuth()], static function (Router $r): void {
            $r->get('', [DashboardController::class, 'index']);
            $r->get('/users', [UserController::class, 'index'], [new AdminAuth('users.view')]);
            $r->get('/users/export', [UserController::class, 'export'], [new AdminAuth('users.view')]);
            $r->get('/users/{id:\d+}', [UserController::class, 'show'], [new AdminAuth('users.view')]);
            $r->post('/users/{id:\d+}/status', [UserController::class, 'setStatus'], [new AdminAuth('users.manage')]);
            $r->post('/users/{id:\d+}/verify-email', [UserController::class, 'verifyEmail'], [new AdminAuth('users.manage')]);
            $r->post('/users/{id:\d+}/profile', [UserController::class, 'updateProfile'], [new AdminAuth('users.manage')]);
            $r->post('/users/{id:\d+}/cancel-deletion', [UserController::class, 'cancelDeletion'], [new AdminAuth('users.manage')]);
            $r->post('/users/{id:\d+}/sessions/{sessionId:\d+}/revoke', [UserController::class, 'revokeSession'], [new AdminAuth('users.manage')]);
            $r->post('/users/{id:\d+}/logout-all', [UserController::class, 'logoutAll'], [new AdminAuth('users.manage')]);
            $r->post('/users/{id:\d+}/roles', [UserController::class, 'setRole'], [new AdminAuth('roles.manage')]);
            $r->post('/users/{id:\d+}/guide', [UserController::class, 'setGuide'], [new AdminAuth('users.manage')]);
            $r->post('/users/{id:\d+}/creator-trust', [UserController::class, 'setCreatorTrust'], [new AdminAuth('users.manage')]);
            $r->get('/audit', [AuditController::class, 'index'], [new AdminAuth('audit.view')]);
            $r->get('/jobs', [JobController::class, 'index'], [new AdminAuth('jobs.manage')]);
            $r->post('/jobs/retry-failed', [JobController::class, 'retryFailed'], [new AdminAuth('jobs.manage')]);
            $r->post('/jobs/purge-failed', [JobController::class, 'purgeFailed'], [new AdminAuth('jobs.manage')]);
            $r->post('/jobs/bulk', [JobController::class, 'bulk'], [new AdminAuth('jobs.manage')]);
            $r->post('/jobs/housekeeping', [JobController::class, 'housekeeping'], [new AdminAuth('jobs.manage')]);
            $r->post('/jobs/{id:\d+}/retry', [JobController::class, 'retry'], [new AdminAuth('jobs.manage')]);
            $r->post('/jobs/{id:\d+}/delete', [JobController::class, 'destroy'], [new AdminAuth('jobs.manage')]);
            $r->get('/settings', [SettingsController::class, 'index'], [new AdminAuth('settings.manage')]);
            $r->post('/settings/mail', [SettingsController::class, 'saveMail'], [new AdminAuth('settings.manage')]);
            $r->post('/settings/mail/test', [SettingsController::class, 'testMail'], [new AdminAuth('settings.manage')]);
            $r->post('/settings/routing', [SettingsController::class, 'saveRouting'], [new AdminAuth('settings.manage')]);
            $r->post('/settings/analytics', [SettingsController::class, 'saveAnalytics'], [new AdminAuth('settings.manage')]);
            $r->post('/settings/ops', [SettingsController::class, 'saveOps'], [new AdminAuth('settings.manage')]);
            $r->post('/settings/rate-limits/clear', [SettingsController::class, 'clearRateLimits'], [new AdminAuth('settings.manage')]);
            $r->get('/curated', [CuratedController::class, 'index'], [new AdminAuth('routes.curate')]);
            $r->get('/curated/new', [CuratedController::class, 'create'], [new AdminAuth('routes.curate')]);
            $r->post('/curated', [CuratedController::class, 'store'], [new AdminAuth('routes.curate')]);
            $r->post('/curated/feature', [CuratedController::class, 'feature'], [new AdminAuth('routes.curate')]);
            $r->get('/curated/{id:\d+}', [CuratedController::class, 'edit'], [new AdminAuth('routes.curate')]);
            $r->post('/curated/{id:\d+}', [CuratedController::class, 'update'], [new AdminAuth('routes.curate')]);
            $r->post('/curated/{id:\d+}/delete', [CuratedController::class, 'destroy'], [new AdminAuth('routes.curate')]);
            $r->post('/curated/{id:\d+}/photos', [CuratedController::class, 'photos'], [new AdminAuth('routes.curate')]);
            $r->post('/curated/{id:\d+}/photos/{photoId:\d+}/delete', [CuratedController::class, 'removePhoto'], [new AdminAuth('routes.curate')]);
            $r->post('/curated/{id:\d+}/photos/{photoId:\d+}/cover', [CuratedController::class, 'cover'], [new AdminAuth('routes.curate')]);
            $r->get('/heatmaps', [CuratedController::class, 'heatmaps'], [new AdminAuth('routes.curate')]);
            $r->post('/heatmaps/rebuild', [CuratedController::class, 'rebuild'], [new AdminAuth('routes.curate')]);
            $r->get('/cities', [CityAdminController::class, 'index'], [new AdminAuth('routes.curate')]);
            $r->post('/cities', [CityAdminController::class, 'store'], [new AdminAuth('routes.curate')]);
            $r->get('/cities/{id:\d+}', [CityAdminController::class, 'show'], [new AdminAuth('routes.curate')]);
            $r->post('/cities/{id:\d+}', [CityAdminController::class, 'update'], [new AdminAuth('routes.curate')]);
            $r->post('/cities/{id:\d+}/job', [CityAdminController::class, 'queueJob'], [new AdminAuth('routes.curate')]);
            $r->get('/tours', [TourAdminController::class, 'index'], [new AdminAuth('routes.curate')]);
            $r->get('/tours/{id:\d+}', [TourAdminController::class, 'show'], [new AdminAuth('routes.curate')]);
            $r->post('/tours/{id:\d+}/moderate', [TourAdminController::class, 'moderate'], [new AdminAuth('routes.curate')]);
            $r->post('/tours/{id:\d+}/stops', [TourAdminController::class, 'addStop'], [new AdminAuth('routes.curate')]);
            $r->post('/tours/{id:\d+}/stops/{stopId:\d+}/delete', [TourAdminController::class, 'deleteStop'], [new AdminAuth('routes.curate')]);
            $r->post('/guide-applications/{id:\d+}/review', [TourAdminController::class, 'reviewApplication'], [new AdminAuth('routes.curate')]);
            $r->get('/challenges', [ChallengeAdminController::class, 'index'], [new AdminAuth('challenges.manage')]);
            $r->post('/challenges', [ChallengeAdminController::class, 'store'], [new AdminAuth('challenges.manage')]);
            $r->get('/challenges/{id:\d+}', [ChallengeAdminController::class, 'show'], [new AdminAuth('challenges.manage')]);
            $r->post('/challenges/{id:\d+}', [ChallengeAdminController::class, 'update'], [new AdminAuth('challenges.manage')]);
            $r->post('/challenges/{id:\d+}/status', [ChallengeAdminController::class, 'status'], [new AdminAuth('challenges.manage')]);
            $r->get('/merchants', [MerchantAdminController::class, 'index'], [new AdminAuth('merchants.manage')]);
            $r->get('/merchants/export', [MerchantAdminController::class, 'export'], [new AdminAuth('merchants.manage')]);
            $r->post('/merchants', [MerchantAdminController::class, 'store'], [new AdminAuth('merchants.manage')]);
            $r->get('/merchants/{id:\d+}', [MerchantAdminController::class, 'show'], [new AdminAuth('merchants.manage')]);
            $r->post('/merchants/{id:\d+}', [MerchantAdminController::class, 'update'], [new AdminAuth('merchants.manage')]);
            $r->post('/merchants/{id:\d+}/offers', [MerchantAdminController::class, 'offer'], [new AdminAuth('merchants.manage')]);
            $r->post('/merchants/{id:\d+}/offers/approve-all', [MerchantAdminController::class, 'approveAllOffers'], [new AdminAuth('merchants.manage')]);
            $r->post('/merchants/{id:\d+}/offers/{offerId:\d+}/status', [MerchantAdminController::class, 'offerStatus'], [new AdminAuth('merchants.manage')]);
            $r->post('/merchants/{id:\d+}/extend', [MerchantAdminController::class, 'extend'], [new AdminAuth('merchants.manage')]);
            $r->post('/merchants/{id:\d+}/link', [MerchantAdminController::class, 'sendLink'], [new AdminAuth('merchants.manage')]);
            $r->post('/merchants/{id:\d+}/token', [MerchantAdminController::class, 'newToken'], [new AdminAuth('merchants.manage')]);
            $r->get('/clubs', [ClubAdminController::class, 'index'], [new AdminAuth('clubs.manage')]);
            $r->get('/clubs/{id:\d+}', [ClubAdminController::class, 'show'], [new AdminAuth('clubs.manage')]);
            $r->post('/clubs/{id:\d+}/status', [ClubAdminController::class, 'setStatus'], [new AdminAuth('clubs.manage')]);
            $r->post('/clubs/{id:\d+}/delete', [ClubAdminController::class, 'destroy'], [new AdminAuth('clubs.manage')]);
            $r->get('/events', [EventAdminController::class, 'index'], [new AdminAuth('clubs.manage')]);
            $r->get('/events/{id:\d+}', [EventAdminController::class, 'show'], [new AdminAuth('clubs.manage')]);
            $r->post('/events/{id:\d+}/status', [EventAdminController::class, 'setStatus'], [new AdminAuth('clubs.manage')]);
            $r->get('/posts', [PostAdminController::class, 'index'], [new AdminAuth('moderation.manage')]);
            $r->post('/posts/{id:\d+}/moderate', [PostAdminController::class, 'moderate'], [new AdminAuth('moderation.manage')]);
            $r->get('/walks', [WalkAdminController::class, 'index'], [new AdminAuth('users.manage')]);
            $r->get('/walks/export', [WalkAdminController::class, 'export'], [new AdminAuth('users.manage')]);
            $r->post('/walks/{id:\d+}/reprocess', [WalkAdminController::class, 'reprocess'], [new AdminAuth('users.manage')]);
            $r->post('/walks/{id:\d+}/validation', [WalkAdminController::class, 'setValidation'], [new AdminAuth('users.manage')]);
            $r->post('/walks/{id:\d+}/route-moderation', [WalkAdminController::class, 'routeModeration'], [new AdminAuth('users.manage')]);
            $r->get('/moderation', [ModerationController::class, 'index'], [new AdminAuth('moderation.manage')]);
            $r->post('/moderation/bulk-dismiss', [ModerationController::class, 'bulkDismiss'], [new AdminAuth('moderation.manage')]);
            $r->get('/moderation/{type:user|post|comment|club|ping|ping_message|route|event|event_message|dm_message|challenge|tour}/{id:\d+}', [ModerationController::class, 'show'], [new AdminAuth('moderation.manage')]);
            $r->post('/moderation/{type:user|post|comment|club|ping|ping_message|route|event|event_message|dm_message|challenge|tour}/{id:\d+}', [ModerationController::class, 'resolve'], [new AdminAuth('moderation.manage')]);
        });
    });
};
