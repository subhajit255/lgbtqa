<?php

use \App\Http\Controllers\Api\AuthApiController;
use \App\Http\Controllers\Api\CommunityApiController;
use \App\Http\Controllers\Api\EventApiController;
use \App\Http\Controllers\Api\LocationApiController;
use \App\Http\Controllers\Api\NotificationController;
use \App\Http\Controllers\Api\PartnerApiController;
use \App\Http\Controllers\Api\PartnerLinkController;
use \App\Http\Controllers\Api\SearchController;
use \App\Http\Controllers\Api\SubscriptionApiController;
use \App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\AppSettingToggleController;
use App\Http\Controllers\Api\AudienceVisibilityController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BadgeController;
use App\Http\Controllers\Api\BlockController;
use App\Http\Controllers\Api\BugController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\ChatMessageController;
use App\Http\Controllers\Api\EventReminderApiController;
use App\Http\Controllers\Api\FriendController;
use App\Http\Controllers\Api\GroupApiController;
use App\Http\Controllers\Api\HobbyController;
use App\Http\Controllers\Api\InAppPurchaseController;
use App\Http\Controllers\Api\KycController;
use App\Http\Controllers\Api\MatchingController;
use App\Http\Controllers\Api\MusicController;
use App\Http\Controllers\Api\PostController;
use App\Http\Controllers\Api\PostEngagementController;
use App\Http\Controllers\Api\StatusController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserGeoMapController;
use App\Http\Controllers\Api\VisitorHistoryApiController;
use Illuminate\Support\Facades\Route;












/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::controller(AuthController::class)->group(function () {
    Route::post('/signup', 'signup')->name('signup');
    Route::post('/email/verification', 'emailVerification')->name('email.verification');
    Route::post('/login', 'login')->name('login');
    Route::post('/twofactor/verify', 'twoFactorVerify')->name('twofactor.verify');
    Route::post('/forgot/password', 'forgotPassword')->name('forgot.password');
    Route::post('/reset/password', 'resetPassword')->name('reset.password');
    Route::post('/social/login', 'socialLogin')->name('social.login');
    Route::get('/master/dropdown', 'masterDropdown')->name('master.dropdown');
    Route::post('/username/check', 'usernameCheck')->name('username.check');

    Route::get('/banner/list', 'bannerList')->name('banner.list');
    Route::get('/blog/list', 'blogList')->name('blog.list');
    Route::post('/category/list', 'categoryList')->name('category.list');
    Route::get('/setting', 'setting')->name('setting');
    Route::get('/cms', 'cms')->name('cms');
    Route::get('/cms/all', 'cmsAll')->name('cms.all');
    Route::get('/cms/{name}', 'cmsPage')->name('cms.page');
    Route::get('/countries', 'countries')->name('countries');
    Route::post('/states', 'states')->name('states');
    Route::post('/cities', 'cities')->name('cities');
    Route::get('/languages', 'languages')->name('languages');
    Route::get('/nationalities', 'nationalities')->name('nationalities');
});

Route::get('/hobbies', [HobbyController::class, 'index'])->name('hobbies');
Route::get('/utilities/emojis', [PostEngagementController::class, 'getEmojis'])->name('utilities.emojis');
Route::get('/badge/styles', [BadgeController::class, 'getStyles'])->name('badge.styles');
Route::get('/badge/colors', [BadgeController::class, 'getColors'])->name('badge.colors');

// In-App Purchase and Payment Webhooks (public callback endpoints from stores)
Route::post('/webhooks/stripe', [\App\Http\Controllers\Api\StripeWebhookController::class, 'handle'])->name('webhook.stripe');
Route::post('/webhooks/google-play', [\App\Http\Controllers\Api\GooglePlayWebhookController::class, 'handle'])->name('webhook.google-play');
Route::post('/webhooks/google', [\App\Http\Controllers\Api\GooglePlayWebhookController::class, 'handle'])->name('webhook.google');
Route::post('/webhooks/apple-storekit', [\App\Http\Controllers\Api\AppleAppStoreWebhookController::class, 'handle'])->name('webhook.apple-storekit');
Route::post('/webhooks/apple', [\App\Http\Controllers\Api\AppleAppStoreWebhookController::class, 'handle'])->name('webhook.apple');
Route::get('/profile/music/spotify/callback', [MusicController::class, 'spotifyCallback'])->name('music.spotify.callback');
Route::get('/profile/music/youtube/callback', [MusicController::class, 'youtubeCallback'])->name('music.youtube.callback');

Route::middleware(['auth:api', \App\Http\Middleware\UpdateUserLastActivity::class])->group(function () {
    Route::controller(UserController::class)->group(function () {
        Route::post('/logout', 'logout')->name('logout');
        Route::post('/get/profile', 'profileDetails')->name('get.profile');
        Route::post('/setup/profile', 'setupProfile')->name('setup.profile');
        Route::post('/change/password', 'changePassword')->name('change.password');
        Route::get('/login-history', 'loginHistory')->name('login.history');
        Route::post('/trusted-email/add', 'addTrustedEmail')->name('trusted.email.add');
        Route::post('/trusted-email/verify', 'verifyTrustedEmail')->name('trusted.email.verify');
        Route::post('/user/pause-notifications', 'togglePauseNotifications')->name('user.pause-notifications');
        Route::post('/update-fcm-token', 'updateFcmToken')->name('user.update-fcm-token');
        Route::delete('/delete-account', 'deleteAccount')->name('delete.account');
    });

    Route::controller(KycController::class)->group(function () {
        Route::post('/kyc/verify', 'submitKyc')->name('kyc.verify');
    });

    Route::controller(BugController::class)->group(function () {
        Route::post('/bug/report', 'reportBug')->name('bug.report');
    });

    Route::controller(ChatController::class)->prefix('chats')->group(function () {
        Route::get('/', 'index');
        Route::get('/users', 'chatUserList');
        Route::post('/', 'store');
        Route::post('/{chat}/participants', 'addParticipant');
        Route::post('/{chat}/read', 'markAsRead');
    });

    Route::controller(ChatMessageController::class)->prefix('chats/{chat}/messages')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
    });

    Route::controller(ChatMessageController::class)->prefix('messages/{message}')->group(function () {
        Route::put('/', 'update');
        Route::delete('/', 'destroy');
        Route::post('/pin', 'togglePin');
        Route::post('/forward', 'forward');
        Route::get('/read-by', 'getReadBy');
        Route::post('/react', 'react');
    });

    Route::controller(GroupApiController::class)->prefix('groups')->group(function () {
        Route::get('/discover', 'discover');
        Route::post('/{chat}/join', 'join');
        Route::post('/{chat}/leave', 'leave');
        Route::post('/{chat}/lock', 'toggleLock');
    });

    Route::controller(PostEngagementController::class)->prefix('posts')->group(function () {
        Route::post('/{post_id}/love', 'toggleLove');
        Route::post('/{post_id}/comment', 'addComment');
        Route::put('/{post_id}/comments/{comment_id}', 'updateComment');
        Route::delete('/{post_id}/comments/{comment_id}', 'deleteComment');
        Route::post('/{post_id}/star', 'addStar');
        Route::post('/{post_id}/emoji', 'addEmoji');
        Route::get('/{post_id}/engagements', 'getEngagements');
    });

    Route::controller(PostController::class)->prefix('posts')->group(function () {
        Route::get('/post-categories', 'postCategories');
        Route::get('/feed', 'feed');
        Route::get('/user/{userId}', 'userFeed');
        Route::post('/create', 'createPost');
        Route::post('/update/{id}', 'updatePost');
        Route::delete('/delete/{id}', 'deletePost');
    });

    // Matching Routes
    Route::controller(MatchingController::class)->prefix('matching')->group(function () {
        Route::get('/feed', 'feed');
        Route::post('/swipe', 'swipe');
        Route::post('/icebreaker', 'sendIcebreaker');
        Route::get('/matches', 'matches');
        Route::get('/user-details/{id}', 'userDetails');
    });

    // Status Routes
    Route::controller(StatusController::class)->prefix('statuses')->group(function () {
        Route::get('/', 'index');
        Route::get('/my-statuses', 'myStatuses');
        Route::post('/', 'store');
        Route::post('/{statusId}/read', 'markAsRead');
        Route::delete('/{status}', 'destroy');
        Route::post('/{status}/react', 'react');
        Route::get('/{status}/reactions', 'reactions');
        Route::post('/{status}/comments', 'addComment');
        Route::get('/{status}/comments', 'getComments');
        Route::put('/{status_id}/comments/{comment_id}', 'updateComment');
        Route::delete('/{status_id}/comments/{comment_id}', 'deleteComment');
        Route::get('/user/{user}', 'userStatuses');
        Route::get('/same-communities-statuses', 'statusOfSameCommunitiesMembers');
    });

    // Friend Routes
    Route::controller(FriendController::class)->prefix('friends')->group(function () {
        Route::get('/my-friends', 'myFriends');
        Route::post('/request/{user_id}', 'sendRequest');
        Route::get('/requests', 'viewRequests');
        Route::post('/accept/{request_id}', 'acceptRequest');
        Route::post('/reject/{request_id}', 'rejectRequest');
    });

    // Block Routes
    Route::controller(BlockController::class)->prefix('users')->group(function () {
        Route::get('/block-list', 'blockedList');
        Route::get('/blocked', 'blockedList');
        Route::post('/block/{user_id}', 'blockUser');
        Route::post('/unblock/{user_id}', 'unblockUser');
    });

    // App Setting Toggle Routes
    Route::get('/app-setting-toggle', [AppSettingToggleController::class, 'index']);
    Route::post('/app-setting-toggle', [AppSettingToggleController::class, 'update']);

    // Audience Visibility Routes
    Route::get('/audience-visibility', [AudienceVisibilityController::class, 'index']);
    Route::post('/audience-visibility', [AudienceVisibilityController::class, 'update']);

    // Event Routes
    Route::controller(EventApiController::class)->prefix('events')->group(function () {
        // Standard endpoints (matching Swagger documentation: /api/events, /api/events/{uuid}, etc.)
        Route::get('/', [EventApiController::class, 'index']);
        Route::post('/create', [EventApiController::class, 'store']);
        Route::get('/{uuid}', [EventApiController::class, 'show']);
        Route::post('/update/{uuid}', [EventApiController::class, 'update']);
        Route::delete('/delete/{uuid}', [EventApiController::class, 'destroy']);
        Route::post('/{uuid}/join', [EventApiController::class, 'toggleJoin']);
        Route::post('/{uuid}/interest', [EventApiController::class, 'toggleInterest']);
        Route::post('/{uuid}/save', [EventApiController::class, 'toggleSave']);
        Route::post('/{uuid}/share', [EventApiController::class, 'shareEvent']);
        Route::post('/{uuid}/report', [EventApiController::class, 'reportEvent']);
        Route::post('/{uuid}/remind', [EventReminderApiController::class, 'setReminder']);
        Route::post('/{uuid}/remove-reminder', [EventReminderApiController::class, 'removeReminder']);
    });

    // Community Routes
    Route::controller(CommunityApiController::class)->prefix('communities')->group(function () {
        Route::get('/', 'index');
        Route::get('/feed', 'communityFeed');
        Route::get('/trending', 'trendingCommunities');
        Route::get('/suggested-communities', 'suggestedCommunities');
        Route::post('/create', 'store');
        Route::get('/members-list', 'membersList');
        Route::get('/categories', 'categories');
        Route::get('/{uuid}', 'show');
        Route::post('/update/{uuid}', 'update');
        Route::delete('/delete/{uuid}', 'destroy');
        Route::post('/{uuid}/join', 'join');
        Route::post('/{uuid}/leave', 'leave');
        Route::post('/{uuid}/add-members', 'addMembers');
        Route::get('/{uuid}/requests', 'listRequests');
        Route::post('/requests/{id}/approve', 'approveRequest');
        Route::post('/requests/{id}/reject', 'rejectRequest');
    });

    // Notification Routes
    Route::controller(NotificationController::class)->prefix('notifications')->group(function () {
        Route::get('/', 'index');
        Route::post('/{id}/read', 'markAsRead');
        Route::post('/read-all', 'markAllAsRead');
    });

    // Location Routes
    Route::controller(LocationApiController::class)->prefix('locations')->group(function () {
        Route::get('/', 'index');
        Route::post('/create', 'store');
    });

    // Global Search Route
    Route::controller(SubscriptionApiController::class)->prefix('subscription')->group(function () {
        Route::get('plans', 'getPlans');
        Route::get('add-ons', 'getAddOns');
        Route::get('status', 'status');
        Route::get('my-current-subscription', 'myCurrentSubscription');
        Route::post('checkout', 'checkout');
        Route::post('advanced-search', 'advancedSearch');
    });

    Route::controller(InAppPurchaseController::class)->prefix('in-app-purchase')->group(function () {
        Route::post('verify', 'verify');
        Route::post('verify-apple', 'verifyApplePurchase');
        Route::post('verify-google', 'verifyGooglePurchase');
    });

    Route::controller(SupportController::class)->prefix('support')->group(function () {
        Route::get('options', 'getOptions');
        Route::post('verify-receipt', 'verifyReceipt');
        Route::get('payment-history', 'paymentHistory');
        Route::get('recognition', 'getRecognition');
        Route::post('recognition', 'updateRecognition');
    });

    Route::controller(PartnerApiController::class)->prefix('partner')->group(function () {
        Route::get('packages', 'packages');
        Route::post('request', 'request');
    });

    // Mutual Romantic Partner Profile Linking (Facebook-style)
    Route::controller(PartnerLinkController::class)->prefix('relationship/partner')->group(function () {
        Route::get('search', 'search');
        Route::post('request', 'sendRequest');
        Route::get('requests', 'requests');
        Route::post('{id}/accept', 'accept');
        Route::post('{id}/decline', 'decline');
        Route::post('visibility', 'toggleVisibility');
        Route::delete('{id}', 'unlink');
    });

    // Profile Visits & Privacy
    Route::post('/toggle-hide-visits', [UserController::class, 'toggleHideMyVisits']);
    Route::post('/ghost-mode', [UserGeoMapController::class, 'toggleGhostMode']);
    Route::post('/profile/visit', [VisitorHistoryApiController::class, 'logVisit']);
    Route::get('/profile/visitors', [VisitorHistoryApiController::class, 'getVisitors']);

    // Music Taste Connections (Apple Music, Spotify, YouTube Music)
    Route::controller(MusicController::class)->prefix('profile/music')->group(function () {
        Route::get('/', 'index');
        Route::get('/spotify/auth-url', 'spotifyAuthUrl');
        Route::get('/youtube/auth-url', 'youtubeAuthUrl');
        Route::post('/connect', 'connect');
        Route::post('/disconnect', 'disconnect');
    });

    Route::get('/search', [SearchController::class, 'search'])->name('global.search');

    // Map Routes
    Route::controller(UserGeoMapController::class)->prefix('map')->group(function () {
        Route::post('/location', 'addOrUpdateCurrentLocation');
        Route::get('/users', 'getUsersOnMap');
        Route::get('/nearby-users', 'getNearbyUsersPreview');
        Route::get('/events', 'getEventsOnMap');
        Route::get('/suggested-searches', 'getSuggestedSearches');
        Route::get('/recent', 'getRecentSearches');
        Route::delete('/recent/clear', 'clearRecentSearches');
        Route::delete('/recent/{id}', 'deleteRecentSearch');
        Route::post('/favourite/{user_id}', 'toggleFavourite');
        Route::post('/ghost-mode', 'toggleGhostMode');
    });
});
