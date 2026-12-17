<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\BaseController;
use App\Models\User;
use App\Models\UserMusicConnection;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MusicController extends BaseController
{
    /**
     * @OA\Get(
     *     path="/api/profile/music",
     *     operationId="getMusicConnections",
     *     tags={"Profile Music"},
     *     summary="Get user's music streaming connections (Apple Music, Spotify, YouTube Music)",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="Music connections retrieved successfully")
     * )
     */
    public function index()
    {
        $user = auth()->user();

        return $this->responseJson(
            true,
            200,
            'Music connections retrieved successfully.',
            self::formatConnectionsForUser($user)
        );
    }

    /**
     * @OA\Get(
     *     path="/api/profile/music/spotify/auth-url",
     *     operationId="getSpotifyAuthUrl",
     *     tags={"Profile Music"},
     *     summary="Get Spotify OAuth authorization URL for connecting user's Spotify account",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="redirect_scheme",
     *         in="query",
     *         description="Optional mobile deep link to redirect back to after OAuth completes (e.g. joinpm://spotify-connected)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(response=200, description="Spotify OAuth URL generated")
     * )
     */
    public function spotifyAuthUrl(Request $request)
    {
        $clientId = config('services.spotify.client_id');
        $redirectUri = config('services.spotify.redirect_uri');

        if (empty($clientId) || empty($redirectUri)) {
            return $this->responseJson(false, 500, 'Spotify OAuth is not configured on the server.', []);
        }

        $state = Crypt::encryptString(json_encode([
            'user_id' => auth()->id(),
            'redirect_scheme' => $request->query('redirect_scheme'),
            'ts' => now()->timestamp,
        ]));

        $query = http_build_query([
            'client_id' => $clientId,
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'scope' => 'user-read-private user-top-read',
            'state' => $state,
            'show_dialog' => 'true',
        ]);

        return $this->responseJson(true, 200, 'Spotify authorization URL generated.', [
            'auth_url' => 'https://accounts.spotify.com/authorize?' . $query,
        ]);
    }

    /**
     * Spotify OAuth callback URL (configured in Spotify Developer Dashboard).
     */
    public function spotifyCallback(Request $request)
    {
        if ($request->filled('error')) {
            return $this->callbackResponse(false, 'Spotify authorization cancelled: ' . $request->query('error'), null);
        }

        $code = $request->query('code');
        $stateRaw = $request->query('state');

        if (empty($code) || empty($stateRaw)) {
            return $this->callbackResponse(false, 'Missing Spotify authorization code or state.', null);
        }

        try {
            $state = json_decode(Crypt::decryptString($stateRaw), true);
            $userId = $state['user_id'] ?? null;
            $redirectScheme = $state['redirect_scheme'] ?? null;
        } catch (\Throwable $e) {
            return $this->callbackResponse(false, 'Invalid or expired OAuth state.', null);
        }

        $user = $userId ? User::find($userId) : null;
        if (!$user) {
            return $this->callbackResponse(false, 'User not found.', $redirectScheme);
        }

        try {
            $tokenData = $this->exchangeSpotifyCode($code, config('services.spotify.redirect_uri'));
            $connection = $this->syncSpotifyAccount(
                $user,
                $tokenData['access_token'],
                $tokenData['refresh_token'] ?? null,
                $tokenData['expires_in'] ?? 3600
            );

            return $this->callbackResponse(true, 'Spotify connected successfully!', $redirectScheme, $connection);
        } catch (\Throwable $e) {
            Log::error('[SPOTIFY_OAUTH] Callback error: ' . $e->getMessage());
            return $this->callbackResponse(false, 'Failed to connect Spotify: ' . $e->getMessage(), $redirectScheme);
        }
    }

    /**
     * @OA\Get(
     *     path="/api/profile/music/youtube/auth-url",
     *     operationId="getYouTubeAuthUrl",
     *     tags={"Profile Music"},
     *     summary="Get Google/YouTube OAuth authorization URL for connecting YouTube Music",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="redirect_scheme",
     *         in="query",
     *         description="Optional mobile deep link to redirect back to after OAuth completes (e.g. joinpm://youtube-connected)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(response=200, description="YouTube OAuth URL generated")
     * )
     */
    public function youtubeAuthUrl(Request $request)
    {
        $clientId = config('services.youtube.client_id');
        $redirectUri = config('services.youtube.redirect_uri');

        if (empty($clientId) || empty($redirectUri)) {
            return $this->responseJson(false, 500, 'YouTube OAuth is not configured on the server.', []);
        }

        $state = Crypt::encryptString(json_encode([
            'user_id' => auth()->id(),
            'redirect_scheme' => $request->query('redirect_scheme'),
            'ts' => now()->timestamp,
        ]));

        $query = http_build_query([
            'client_id' => $clientId,
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'scope' => 'https://www.googleapis.com/auth/youtube.readonly',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);

        return $this->responseJson(true, 200, 'YouTube Music authorization URL generated.', [
            'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth?' . $query,
        ]);
    }

    /**
     * YouTube OAuth callback URL (configured in Google Cloud Console).
     */
    public function youtubeCallback(Request $request)
    {
        if ($request->filled('error')) {
            return $this->callbackResponse(false, 'YouTube authorization cancelled: ' . $request->query('error'), null, null, 'youtube_music');
        }

        $code = $request->query('code');
        $stateRaw = $request->query('state');

        if (empty($code) || empty($stateRaw)) {
            return $this->callbackResponse(false, 'Missing YouTube authorization code or state.', null, null, 'youtube_music');
        }

        try {
            $state = json_decode(Crypt::decryptString($stateRaw), true);
            $userId = $state['user_id'] ?? null;
            $redirectScheme = $state['redirect_scheme'] ?? null;
        } catch (\Throwable $e) {
            return $this->callbackResponse(false, 'Invalid or expired OAuth state.', null, null, 'youtube_music');
        }

        $user = $userId ? User::find($userId) : null;
        if (!$user) {
            return $this->callbackResponse(false, 'User not found.', $redirectScheme, null, 'youtube_music');
        }

        try {
            $tokenData = $this->exchangeYouTubeCode($code, config('services.youtube.redirect_uri'));
            $connection = $this->syncYouTubeMusicAccount(
                $user,
                $tokenData['access_token'],
                $request,
                $tokenData['refresh_token'] ?? null,
                (int) ($tokenData['expires_in'] ?? 3600)
            );

            return $this->callbackResponse(true, 'YouTube Music connected successfully!', $redirectScheme, $connection, 'youtube_music');
        } catch (\Throwable $e) {
            Log::error('[YOUTUBE_OAUTH] Callback error: ' . $e->getMessage());
            return $this->callbackResponse(false, 'Failed to connect YouTube Music: ' . $e->getMessage(), $redirectScheme, null, 'youtube_music');
        }
    }

    /**
     * @OA\Post(
     *     path="/api/profile/music/connect",
     *     operationId="connectMusicProvider",
     *     tags={"Profile Music"},
     *     summary="Connect Apple Music, Spotify, or YouTube Music to user profile",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"provider"},
     *             @OA\Property(property="provider", type="string", enum={"apple_music", "spotify", "youtube_music"}, example="spotify"),
     *             @OA\Property(property="access_token", type="string", nullable=true, description="OAuth access token (Spotify / YouTube / Apple Music User Token)"),
     *             @OA\Property(property="refresh_token", type="string", nullable=true),
     *             @OA\Property(property="code", type="string", nullable=true, description="Optional Spotify authorization code to exchange"),
     *             @OA\Property(property="redirect_uri", type="string", nullable=true),
     *             @OA\Property(property="display_name", type="string", nullable=true),
     *             @OA\Property(property="profile_url", type="string", nullable=true),
     *             @OA\Property(property="top_artists", type="array", @OA\Items(type="object"), nullable=true),
     *             @OA\Property(property="top_tracks", type="array", @OA\Items(type="object"), nullable=true)
     *         )
     *     ),
     *     @OA\Response(response=200, description="Music provider connected successfully"),
     *     @OA\Response(response=422, description="Validation failed")
     * )
     */
    public function connect(Request $request)
    {
        $request->validate([
            'provider' => 'required|in:apple_music,spotify,youtube_music',
            'access_token' => 'nullable|string',
            'refresh_token' => 'nullable|string',
            'code' => 'nullable|string',
            'redirect_uri' => 'nullable|string',
            'display_name' => 'nullable|string|max:255',
            'profile_url' => 'nullable|string|max:500',
            'top_artists' => 'nullable|array',
            'top_tracks' => 'nullable|array',
        ]);

        $user = auth()->user();
        $provider = $request->input('provider');

        try {
            if ($provider === 'spotify') {
                if ($request->filled('code')) {
                    $tokenData = $this->exchangeSpotifyCode(
                        $request->input('code'),
                        $request->input('redirect_uri', config('services.spotify.redirect_uri'))
                    );
                    $connection = $this->syncSpotifyAccount(
                        $user,
                        $tokenData['access_token'],
                        $tokenData['refresh_token'] ?? $request->input('refresh_token'),
                        $tokenData['expires_in'] ?? 3600
                    );
                } elseif ($request->filled('access_token')) {
                    $connection = $this->syncSpotifyAccount(
                        $user,
                        $request->input('access_token'),
                        $request->input('refresh_token'),
                        3600
                    );
                } else {
                    $connection = $this->saveManualConnection($user, $provider, $request);
                }
            } elseif ($provider === 'youtube_music') {
                if ($request->filled('code')) {
                    $tokenData = $this->exchangeYouTubeCode(
                        $request->input('code'),
                        $request->input('redirect_uri', '')
                    );
                    $connection = $this->syncYouTubeMusicAccount(
                        $user,
                        $tokenData['access_token'],
                        $request,
                        $tokenData['refresh_token'] ?? $request->input('refresh_token'),
                        (int) ($tokenData['expires_in'] ?? 3600)
                    );
                } elseif ($request->filled('access_token')) {
                    $connection = $this->syncYouTubeMusicAccount(
                        $user,
                        $request->input('access_token'),
                        $request,
                        $request->input('refresh_token'),
                        3600
                    );
                } else {
                    $connection = $this->saveManualConnection($user, $provider, $request);
                }
            } else {
                $connection = $this->saveManualConnection($user, $provider, $request);
            }

            return $this->responseJson(true, 200, ucfirst(str_replace('_', ' ', $provider)) . ' connected successfully.', [
                'connection' => $connection,
                'music_connections' => self::formatConnectionsForUser($user->fresh('musicConnections')),
            ]);
        } catch (\Throwable $e) {
            Log::error("[MUSIC_CONNECT] {$provider} failed: " . $e->getMessage());
            return $this->responseJson(false, 422, 'Failed to connect ' . $provider . ': ' . $e->getMessage(), []);
        }
    }

    /**
     * @OA\Post(
     *     path="/api/profile/music/disconnect",
     *     operationId="disconnectMusicProvider",
     *     tags={"Profile Music"},
     *     summary="Disconnect a music provider from user profile",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"provider"},
     *             @OA\Property(property="provider", type="string", enum={"apple_music", "spotify", "youtube_music"}, example="spotify")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Music provider disconnected successfully")
     * )
     */
    public function disconnect(Request $request)
    {
        $request->validate([
            'provider' => 'required|in:apple_music,spotify,youtube_music',
        ]);

        $user = auth()->user();
        $provider = $request->input('provider');

        UserMusicConnection::where('user_id', $user->id)
            ->where('provider', $provider)
            ->update([
                'is_connected' => false,
                'access_token' => null,
                'refresh_token' => null,
                'token_expires_at' => null,
                'top_artists' => null,
                'top_tracks' => null,
            ]);

        return $this->responseJson(
            true,
            200,
            ucfirst(str_replace('_', ' ', $provider)) . ' disconnected successfully.',
            self::formatConnectionsForUser($user->fresh('musicConnections'))
        );
    }

    /**
     * Format all 3 music providers consistently for ProfileResource and MusicController.
     */
    public static function formatConnectionsForUser(User $user): array
    {
        $connections = $user->relationLoaded('musicConnections')
            ? $user->musicConnections->keyBy('provider')
            : $user->musicConnections()->get()->keyBy('provider');

        $result = [];
        foreach (['apple_music', 'spotify', 'youtube_music'] as $provider) {
            $conn = $connections->get($provider);
            $isConnected = (bool) ($conn?->is_connected ?? false);

            $result[$provider] = [
                'provider' => $provider,
                'is_connected' => $isConnected,
                'display_name' => $isConnected ? $conn->display_name : null,
                'profile_url' => $isConnected ? $conn->profile_url : null,
                'top_artists' => $isConnected ? ($conn->top_artists ?? []) : [],
                'top_tracks' => $isConnected ? ($conn->top_tracks ?? []) : [],
                'last_synced_at' => $isConnected ? $conn->last_synced_at?->toIso8601String() : null,
            ];
        }

        return $result;
    }

    protected function exchangeSpotifyCode(string $code, string $redirectUri): array
    {
        $clientId = config('services.spotify.client_id');
        $clientSecret = config('services.spotify.client_secret');

        $response = Http::asForm()
            ->withBasicAuth((string) $clientId, (string) $clientSecret)
            ->timeout(15)
            ->post('https://accounts.spotify.com/api/token', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
            ]);

        if (!$response->successful()) {
            throw new \RuntimeException('Spotify token exchange failed: ' . $response->body());
        }

        return $response->json();
    }

    protected function syncSpotifyAccount(
        User $user,
        string $accessToken,
        ?string $refreshToken = null,
        int $expiresIn = 3600
    ): UserMusicConnection {
        $meResponse = Http::withToken($accessToken)->timeout(15)->get('https://api.spotify.com/v1/me');
        if (!$meResponse->successful()) {
            throw new \RuntimeException('Failed to fetch Spotify profile.');
        }
        $me = $meResponse->json();

        $artistsResponse = Http::withToken($accessToken)->timeout(15)->get('https://api.spotify.com/v1/me/top/artists', [
            'limit' => 10,
            'time_range' => 'medium_term',
        ]);
        $topArtists = $artistsResponse->successful()
            ? collect($artistsResponse->json('items', []))->map(fn ($artist) => [
                'id' => $artist['id'] ?? null,
                'name' => $artist['name'] ?? null,
                'image' => $artist['images'][0]['url'] ?? null,
                'genres' => $artist['genres'] ?? [],
                'url' => $artist['external_urls']['spotify'] ?? null,
            ])->values()->all()
            : [];

        $tracksResponse = Http::withToken($accessToken)->timeout(15)->get('https://api.spotify.com/v1/me/top/tracks', [
            'limit' => 10,
            'time_range' => 'medium_term',
        ]);
        $topTracks = $tracksResponse->successful()
            ? collect($tracksResponse->json('items', []))->map(fn ($track) => [
                'id' => $track['id'] ?? null,
                'name' => $track['name'] ?? null,
                'artist' => collect($track['artists'] ?? [])->pluck('name')->implode(', '),
                'image' => $track['album']['images'][0]['url'] ?? null,
                'url' => $track['external_urls']['spotify'] ?? null,
            ])->values()->all()
            : [];

        return UserMusicConnection::updateOrCreate(
            ['user_id' => $user->id, 'provider' => 'spotify'],
            [
                'is_connected' => true,
                'provider_user_id' => $me['id'] ?? null,
                'display_name' => $me['display_name'] ?? ($me['id'] ?? 'Spotify User'),
                'profile_url' => $me['external_urls']['spotify'] ?? null,
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'token_expires_at' => Carbon::now()->addSeconds($expiresIn),
                'top_artists' => $topArtists,
                'top_tracks' => $topTracks,
                'last_synced_at' => now(),
            ]
        );
    }

    protected function exchangeYouTubeCode(string $code, string $redirectUri = ''): array
    {
        $clientId = config('services.youtube.client_id');
        $clientSecret = config('services.youtube.client_secret');

        $payload = [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'grant_type' => 'authorization_code',
        ];
        if ($redirectUri !== '') {
            $payload['redirect_uri'] = $redirectUri;
        }

        $response = Http::asForm()
            ->timeout(15)
            ->post('https://oauth2.googleapis.com/token', $payload);

        if (!$response->successful()) {
            throw new \RuntimeException('YouTube token exchange failed: ' . $response->body());
        }

        return $response->json();
    }

    protected function syncYouTubeMusicAccount(
        User $user,
        string $accessToken,
        Request $request,
        ?string $refreshToken = null,
        int $expiresIn = 3600
    ): UserMusicConnection {
        $channelRes = Http::withToken($accessToken)->timeout(15)->get('https://www.googleapis.com/youtube/v3/channels', [
            'part' => 'snippet',
            'mine' => 'true',
        ]);
        if (!$channelRes->successful()) {
            throw new \RuntimeException('Failed to fetch YouTube profile.');
        }

        $channel = $channelRes->json('items.0');
        $likesRes = Http::withToken($accessToken)->timeout(15)->get('https://www.googleapis.com/youtube/v3/videos', [
            'part' => 'snippet',
            'myRating' => 'like',
            'maxResults' => 10,
        ]);

        $topTracks = $likesRes->successful()
            ? collect($likesRes->json('items', []))->map(fn ($video) => [
                'id' => $video['id'] ?? null,
                'name' => $video['snippet']['title'] ?? null,
                'artist' => $video['snippet']['channelTitle'] ?? null,
                'image' => $video['snippet']['thumbnails']['medium']['url'] ?? null,
                'url' => !empty($video['id']) ? 'https://music.youtube.com/watch?v=' . $video['id'] : null,
            ])->values()->all()
            : ($request->input('top_tracks', []));

        // Derive top artists from liked videos' channels when top_artists wasn't provided
        $topArtists = $request->input('top_artists', []);
        if (empty($topArtists) && !empty($topTracks)) {
            $topArtists = collect($topTracks)
                ->pluck('artist')
                ->filter()
                ->unique()
                ->take(10)
                ->map(fn ($name) => ['name' => $name])
                ->values()
                ->all();
        }

        return UserMusicConnection::updateOrCreate(
            ['user_id' => $user->id, 'provider' => 'youtube_music'],
            [
                'is_connected' => true,
                'provider_user_id' => $channel['id'] ?? null,
                'display_name' => $channel['snippet']['title'] ?? $request->input('display_name', 'YouTube Music User'),
                'profile_url' => !empty($channel['id']) ? 'https://www.youtube.com/channel/' . $channel['id'] : $request->input('profile_url'),
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken ?? $request->input('refresh_token'),
                'token_expires_at' => Carbon::now()->addSeconds($expiresIn),
                'top_artists' => $topArtists,
                'top_tracks' => $topTracks,
                'last_synced_at' => now(),
            ]
        );
    }

    protected function saveManualConnection(User $user, string $provider, Request $request): UserMusicConnection
    {
        return UserMusicConnection::updateOrCreate(
            ['user_id' => $user->id, 'provider' => $provider],
            [
                'is_connected' => true,
                'display_name' => $request->input('display_name'),
                'profile_url' => $request->input('profile_url'),
                'access_token' => $request->input('access_token'),
                'refresh_token' => $request->input('refresh_token'),
                'top_artists' => $request->input('top_artists', []),
                'top_tracks' => $request->input('top_tracks', []),
                'last_synced_at' => now(),
            ]
        );
    }

    protected function callbackResponse(
        bool $success,
        string $message,
        ?string $redirectScheme,
        ?UserMusicConnection $connection = null,
        string $provider = 'spotify'
    ) {
        if (!empty($redirectScheme)) {
            $separator = str_contains($redirectScheme, '?') ? '&' : '?';
            $target = $redirectScheme . $separator . http_build_query([
                'status' => $success ? 'success' : 'error',
                'provider' => $provider,
                'message' => $message,
            ]);
            return redirect()->away($target);
        }

        return response()->json([
            'status' => $success,
            'message' => $message,
            'data' => $connection,
        ], $success ? 200 : 400);
    }
}
