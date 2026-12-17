<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserMusicConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class MusicConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.spotify.client_id', '4f0d732f2c36470dbfac6d47cd211f0b');
        config()->set('services.spotify.client_secret', '7c0e8bc1bb854066982836d51f15aadf');
        config()->set('services.spotify.redirect_uri', 'https://swastechinfo.in/api/profile/music/spotify/callback');
    }

    public function test_spotify_oauth_auth_url_and_callback_syncs_music_and_updates_profile(): void
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        // 1. Get Spotify Auth URL
        $authUrlRes = $this->getJson('/api/profile/music/spotify/auth-url');
        $authUrlRes->assertOk()->assertJsonPath('status', true);
        $authUrl = $authUrlRes->json('data.auth_url');
        $this->assertStringContainsString('https://accounts.spotify.com/authorize', $authUrl);
        $this->assertStringContainsString('4f0d732f2c36470dbfac6d47cd211f0b', $authUrl);

        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $queryParams);
        $state = $queryParams['state'] ?? '';
        $this->assertNotEmpty($state);

        // 2. Fake Spotify token exchange + Web API responses
        Http::fake([
            'https://accounts.spotify.com/api/token' => Http::response([
                'access_token' => 'sp_access_token_123',
                'refresh_token' => 'sp_refresh_token_456',
                'expires_in' => 3600,
            ], 200),
            'https://api.spotify.com/v1/me' => Http::response([
                'id' => 'spotify_user_99',
                'display_name' => 'Alex Beats',
                'external_urls' => ['spotify' => 'https://open.spotify.com/user/spotify_user_99'],
            ], 200),
            'https://api.spotify.com/v1/me/top/artists*' => Http::response([
                'items' => [
                    [
                        'id' => 'artist_1',
                        'name' => 'Troye Sivan',
                        'images' => [['url' => 'https://i.scdn.co/image/artist1']],
                        'genres' => ['pop'],
                        'external_urls' => ['spotify' => 'https://open.spotify.com/artist/1'],
                    ],
                ],
            ], 200),
            'https://api.spotify.com/v1/me/top/tracks*' => Http::response([
                'items' => [
                    [
                        'id' => 'track_1',
                        'name' => 'Rush',
                        'artists' => [['name' => 'Troye Sivan']],
                        'album' => ['images' => [['url' => 'https://i.scdn.co/image/track1']]],
                        'external_urls' => ['spotify' => 'https://open.spotify.com/track/1'],
                    ],
                ],
            ], 200),
        ]);

        // 3. Hit Spotify OAuth callback
        $callbackRes = $this->get('/api/profile/music/spotify/callback?code=auth_code_xyz&state=' . urlencode($state));
        $callbackRes->assertOk()->assertJsonPath('status', true);

        $this->assertDatabaseHas('user_music_connections', [
            'user_id' => $user->id,
            'provider' => 'spotify',
            'is_connected' => true,
            'display_name' => 'Alex Beats',
        ]);

        // 4. Verify ProfileResource returns music_connections
        $profileRes = $this->postJson('/api/get/profile');
        $profileRes->assertOk();
        $profileRes->assertJsonPath('data.music_connections.spotify.is_connected', true);
        $profileRes->assertJsonPath('data.music_connections.spotify.display_name', 'Alex Beats');
        $profileRes->assertJsonPath('data.music_connections.spotify.top_artists.0.name', 'Troye Sivan');
        $profileRes->assertJsonPath('data.music_connections.apple_music.is_connected', false);
        $profileRes->assertJsonPath('data.music_connections.youtube_music.is_connected', false);

        // 5. Disconnect Spotify
        $this->postJson('/api/profile/music/disconnect', ['provider' => 'spotify'])
            ->assertOk()
            ->assertJsonPath('data.spotify.is_connected', false);

        $conn = UserMusicConnection::where('user_id', $user->id)->where('provider', 'spotify')->first();
        $this->assertFalse($conn->is_connected);
    }

    public function test_direct_connect_for_spotify_and_apple_music(): void
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        Http::fake([
            'https://api.spotify.com/v1/me' => Http::response([
                'id' => 'sp_direct',
                'display_name' => 'Direct Spotify',
                'external_urls' => ['spotify' => 'https://open.spotify.com/user/sp_direct'],
            ], 200),
            'https://api.spotify.com/v1/me/top/artists*' => Http::response(['items' => []], 200),
            'https://api.spotify.com/v1/me/top/tracks*' => Http::response(['items' => []], 200),
        ]);

        $this->postJson('/api/profile/music/connect', [
            'provider' => 'spotify',
            'access_token' => 'direct_access_token',
        ])->assertOk()->assertJsonPath('data.music_connections.spotify.is_connected', true);

        $this->postJson('/api/profile/music/connect', [
            'provider' => 'apple_music',
            'display_name' => 'Apple Music User',
            'top_artists' => [['name' => 'Lady Gaga']],
        ])->assertOk()->assertJsonPath('data.music_connections.apple_music.is_connected', true);
    }

    public function test_youtube_music_oauth_auth_url_and_callback_and_direct_connect(): void
    {
        config()->set('services.youtube.client_id', 'yt_client_id_123');
        config()->set('services.youtube.client_secret', 'yt_client_secret_456');
        config()->set('services.youtube.redirect_uri', 'https://swastechinfo.in/api/profile/music/youtube/callback');

        $user = User::factory()->create();
        Passport::actingAs($user);

        // 1. Get YouTube OAuth URL
        $authUrlRes = $this->getJson('/api/profile/music/youtube/auth-url');
        $authUrlRes->assertOk()->assertJsonPath('status', true);
        $authUrl = $authUrlRes->json('data.auth_url');
        $this->assertStringContainsString('https://accounts.google.com/o/oauth2/v2/auth', $authUrl);
        $this->assertStringContainsString('yt_client_id_123', $authUrl);

        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $queryParams);
        $state = $queryParams['state'] ?? '';
        $this->assertNotEmpty($state);

        // 2. Fake Google token exchange + YouTube Data API v3
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'yt_access_token_123',
                'refresh_token' => 'yt_refresh_token_456',
                'expires_in' => 3600,
            ], 200),
            'https://www.googleapis.com/youtube/v3/channels*' => Http::response([
                'items' => [
                    [
                        'id' => 'UC_channel_123',
                        'snippet' => ['title' => 'Alex Music Channel'],
                    ],
                ],
            ], 200),
            'https://www.googleapis.com/youtube/v3/videos*' => Http::response([
                'items' => [
                    [
                        'id' => 'vid_999',
                        'snippet' => [
                            'title' => 'Midnight Rain',
                            'channelTitle' => 'Taylor Swift',
                            'thumbnails' => ['medium' => ['url' => 'https://i.ytimg.com/vi/vid_999/mqdefault.jpg']],
                        ],
                    ],
                ],
            ], 200),
        ]);

        // 3. Hit YouTube OAuth callback
        $callbackRes = $this->get('/api/profile/music/youtube/callback?code=yt_code_xyz&state=' . urlencode($state));
        $callbackRes->assertOk()->assertJsonPath('status', true);

        $this->assertDatabaseHas('user_music_connections', [
            'user_id' => $user->id,
            'provider' => 'youtube_music',
            'is_connected' => true,
            'display_name' => 'Alex Music Channel',
        ]);

        // 4. Verify ProfileResource returns youtube_music connected + tracks + derived artists
        $profileRes = $this->postJson('/api/get/profile');
        $profileRes->assertOk();
        $profileRes->assertJsonPath('data.music_connections.youtube_music.is_connected', true);
        $profileRes->assertJsonPath('data.music_connections.youtube_music.display_name', 'Alex Music Channel');
        $profileRes->assertJsonPath('data.music_connections.youtube_music.top_tracks.0.name', 'Midnight Rain');
        $profileRes->assertJsonPath('data.music_connections.youtube_music.top_artists.0.name', 'Taylor Swift');
    }
}
