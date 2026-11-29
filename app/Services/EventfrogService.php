<?php

namespace App\Services;

use App\Models\Event;
use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EventfrogService
{
    private string $baseUrl;
    private string $apiKey;
    private string $defaultCountry;
    private int $perPage;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.eventfrog.base_url', 'https://api.eventfrog.net'), '/');
        $this->apiKey = (string) config('services.eventfrog.api_key', '');
        $this->defaultCountry = (string) config('services.eventfrog.country', 'CH');
        $this->perPage = max(1, min(1000, (int) config('services.eventfrog.per_page', 200)));
    }

    /**
     * Build an authenticated HTTP client for Eventfrog Public API v1.
     */
    protected function client(): PendingRequest
    {
        if (empty($this->apiKey)) {
            throw new \RuntimeException('EVENTFROG_API_KEY is not configured.');
        }

        return Http::baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->timeout(30);
    }

    /**
     * Fetch and cache Eventfrog rubrics keyed by rubric ID.
     *
     * @return array<int, string>
     */
    public function getRubricsMap(bool $refresh = false): array
    {
        $cacheKey = 'eventfrog_rubrics_map';
        if ($refresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addHours(24), function () {
            $response = $this->client()->get('/public/v1/rubrics');
            if (!$response->successful()) {
                Log::warning('[EventfrogService] Failed to fetch rubrics', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                return [];
            }

            $rubrics = $response->json('rubrics', []);
            $map = [];
            foreach ($rubrics as $rubric) {
                if (isset($rubric['id'])) {
                    $title = $this->pickLocalizedText($rubric['title'] ?? null);
                    if ($title !== '') {
                        $map[(int) $rubric['id']] = $title;
                    }
                }
            }

            return $map;
        });
    }

    /**
     * Fetch locations in batches of up to 100 IDs using exploded `id` query parameters.
     *
     * @param array<int|string> $locationIds
     * @return array<string, array>
     */
    public function fetchLocationsBatch(array $locationIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('strval', $locationIds))));
        if (empty($uniqueIds)) {
            return [];
        }

        $locationsMap = [];
        foreach (array_chunk($uniqueIds, 100) as $chunk) {
            $query = implode('&', array_map(
                fn (string $id) => 'id=' . urlencode($id),
                $chunk
            ));

            $response = $this->client()->get('/public/v1/locations?' . $query . '&perPage=100');
            if (!$response->successful()) {
                Log::warning('[EventfrogService] Failed to fetch locations batch', [
                    'status' => $response->status(),
                    'count' => count($chunk),
                ]);
                continue;
            }

            foreach ($response->json('locations', []) as $loc) {
                if (!empty($loc['id'])) {
                    $locationsMap[(string) $loc['id']] = $loc;
                }
            }
        }

        return $locationsMap;
    }

    /**
     * Sync events from Eventfrog Public API v1 into the local events table.
     *
     * @param array{
     *     full?: bool,
     *     country?: string,
     *     days?: int,
     *     from?: string|null,
     *     max_pages?: int|null,
     *     per_page?: int|null
     * } $options
     * @return array{fetched: int, created: int, updated: int, skipped: int, pages: int}
     */
    public function syncEvents(array $options = []): array
    {
        $country = (string) ($options['country'] ?? $this->defaultCountry);
        $days = max(1, (int) ($options['days'] ?? 3));
        $perPage = max(1, min(1000, (int) ($options['per_page'] ?? $this->perPage)));
        $maxPages = !empty($options['max_pages']) ? (int) $options['max_pages'] : null;
        $resetCheckpoint = (bool) ($options['reset'] ?? false);

        $stateKey = 'eventfrog_sync_state_' . strtolower($country);
        $state = $resetCheckpoint ? [] : (array) Cache::get($stateKey, []);

        $resuming = !$resetCheckpoint
            && (!empty($state['in_progress']) || !empty($state['in_progress_full']))
            && !empty($state['next_page']);

        $resumingFull = $resuming && (($state['mode'] ?? 'full') === 'full' || !empty($state['in_progress_full']));
        $isFull = $resuming ? $resumingFull : (bool) ($options['full'] ?? false);
        $startPage = $resuming ? (int) $state['next_page'] : 1;

        $baseQuery = [
            'country' => $country,
            'perPage' => $perPage,
        ];

        $fullFrom = null;
        $modifiedSince = null;

        if (!empty($options['from'])) {
            $baseQuery['from'] = $options['from'];
            $fullFrom = $options['from'];
        } elseif ($isFull) {
            $fullFrom = $resuming && !empty($state['full_from'])
                ? $state['full_from']
                : Carbon::now('Europe/Zurich')->startOfDay()->toIso8601String();
            $baseQuery['from'] = $fullFrom;
        }

        if (!$isFull) {
            if ($resuming && !empty($state['modified_since'])) {
                $modifiedSince = $state['modified_since'];
            } else {
                $sinceBase = !empty($state['last_completed_at'])
                    ? Carbon::parse($state['last_completed_at'])->timezone('Europe/Zurich')
                    : Carbon::now('Europe/Zurich');

                $modifiedSince = $sinceBase
                    ->subDays($days)
                    ->startOfDay()
                    ->toIso8601String();
            }

            $baseQuery['modifiedSince'] = $modifiedSince;
        }

        $rubricsMap = $this->getRubricsMap();
        $stats = [
            'fetched' => 0,
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'pages' => 0,
            'total' => 0,
            'start_page' => $startPage,
            'resumed' => $resuming,
            'has_more' => false,
            'next_page' => null,
        ];

        $page = $startPage;
        $pagesProcessed = 0;
        $completedAllPages = false;
        $locationCache = [];

        while (true) {
            if ($maxPages !== null && $pagesProcessed >= $maxPages) {
                break;
            }

            $response = $this->client()->get('/public/v1/events', array_merge($baseQuery, [
                'page' => $page,
            ]));

            if (!$response->successful()) {
                throw new \RuntimeException(
                    "Eventfrog API /public/v1/events failed with HTTP {$response->status()}: {$response->body()}"
                );
            }

            $payload = $response->json();
            $events = $payload['events'] ?? [];
            $total = (int) ($payload['totalNumberOfResources'] ?? count($events));
            $stats['total'] = $total;

            if (empty($events)) {
                $completedAllPages = true;
                break;
            }

            $stats['pages']++;
            $pagesProcessed++;
            $stats['fetched'] += count($events);

            // Collect uncached location IDs from this page and batch-fetch them
            $neededLocationIds = [];
            foreach ($events as $item) {
                foreach ($item['locationIds'] ?? [] as $locId) {
                    $locKey = (string) $locId;
                    if (!isset($locationCache[$locKey])) {
                        $neededLocationIds[] = $locKey;
                    }
                }
            }

            if (!empty($neededLocationIds)) {
                $locationCache += $this->fetchLocationsBatch($neededLocationIds);
            }

            // Preload existing records and download new/changed images in parallel
            $pageExternalIds = array_values(array_filter(array_map(
                fn ($item) => isset($item['id']) ? (string) $item['id'] : '',
                $events
            )));
            $existingByExternalId = !empty($pageExternalIds)
                ? Event::where('external_source', 'eventfrog')
                    ->whereIn('external_id', $pageExternalIds)
                    ->get()
                    ->keyBy('external_id')
                : collect();

            $prefetchedImages = $this->prefetchEventImages($events, $existingByExternalId);

            foreach ($events as $item) {
                $externalId = isset($item['id']) ? (string) $item['id'] : '';
                $result = $this->upsertEvent(
                    $item,
                    $rubricsMap,
                    $locationCache,
                    $existingByExternalId->get($externalId),
                    $prefetchedImages
                );
                $stats[$result]++;
            }

            $cumulativeCount = (($page - 1) * $perPage) + count($events);
            if ($cumulativeCount >= $total || count($events) < $perPage) {
                $completedAllPages = true;
                break;
            }

            $page++;
        }

        if (!$completedAllPages) {
            $stats['has_more'] = true;
            $stats['next_page'] = $page;

            Cache::forever($stateKey, [
                'in_progress' => true,
                'in_progress_full' => $isFull,
                'mode' => $isFull ? 'full' : 'delta',
                'next_page' => $page,
                'full_from' => $fullFrom,
                'modified_since' => $modifiedSince,
                'last_completed_at' => $state['last_completed_at'] ?? null,
            ]);
        } else {
            Cache::forever($stateKey, [
                'in_progress' => false,
                'in_progress_full' => false,
                'mode' => null,
                'next_page' => null,
                'full_from' => null,
                'modified_since' => null,
                'last_completed_at' => Carbon::now('Europe/Zurich')->toIso8601String(),
            ]);
        }

        return $stats;
    }

    /**
     * Upsert a single Eventfrog event into the local events table.
     *
     * @return 'created'|'updated'|'skipped'
     */
    public function upsertEvent(
        array $item,
        array $rubricsMap = [],
        array $locationCache = [],
        ?Event $preloadedExisting = null,
        array $prefetchedImages = []
    ): string {
        $externalId = isset($item['id']) ? (string) $item['id'] : '';
        $title = $this->pickLocalizedText($item['title'] ?? null);
        $beginRaw = $item['begin'] ?? null;

        if ($externalId === '' || $title === '' || empty($beginRaw)) {
            return 'skipped';
        }

        $existing = $preloadedExisting ?? Event::where('external_source', 'eventfrog')
            ->where('external_id', $externalId)
            ->first();

        $modifyDate = !empty($item['modifyDate']) ? Carbon::parse($item['modifyDate']) : null;
        $imageUrl = $item['emblemToShow']['url'] ?? null;

        if (
            $existing
            && $modifyDate
            && $existing->external_modified_at
            && $existing->external_modified_at->equalTo($modifyDate)
        ) {
            $imageUpToDate = empty($imageUrl) || (
                $existing->external_image_url === $imageUrl
                && $existing->image
                && Storage::disk('public')->exists('events/' . $existing->image)
            );

            if ($imageUpToDate) {
                return 'skipped';
            }
        }

        $begin = Carbon::parse($beginRaw);
        $end = !empty($item['end']) ? Carbon::parse($item['end']) : null;

        $shortDescription = $this->pickLocalizedText($item['shortDescription'] ?? null);
        $htmlDescription = $this->pickLocalizedText($item['descriptionAsHTML'] ?? null);
        $locationAlias = $this->pickLocalizedText($item['locationAlias'] ?? null);

        $locationData = $this->resolveLocationData($item['locationIds'] ?? [], $locationAlias, $locationCache);

        $rubricId = isset($item['rubricId']) ? (int) $item['rubricId'] : null;
        $tags = ($rubricId !== null && isset($rubricsMap[$rubricId])) ? $rubricsMap[$rubricId] : null;

        $isCancelled = (bool) ($item['cancelled'] ?? false);
        $isVisible = (bool) ($item['visible'] ?? true);
        $isPublished = (bool) ($item['published'] ?? true);
        $isPublicActive = !$isCancelled && $isVisible && $isPublished;

        $localImage = ($imageUrl && isset($prefetchedImages[$imageUrl]))
            ? $prefetchedImages[$imageUrl]
            : $this->syncEventImage($imageUrl, $existing);

        $attributes = [
            'title' => Str::limit($title, 255, ''),
            'description' => $shortDescription !== '' ? $shortDescription : null,
            'about' => $htmlDescription !== '' ? $htmlDescription : null,
            'image' => $localImage,
            'external_image_url' => $imageUrl,
            'event_date' => $begin->format('Y-m-d'),
            'start_time' => $begin->format('g:i A'),
            'end_time' => $end?->format('g:i A'),
            'is_all_day' => false,
            'time_zone' => $begin->timezoneName ?: 'Europe/Zurich',
            'location_string' => $locationData['location_string'],
            'location' => $locationData['location_string'],
            'lat' => $locationData['lat'],
            'lng' => $locationData['lng'],
            'host_name' => !empty($item['organizerName']) ? Str::limit((string) $item['organizerName'], 255, '') : 'Eventfrog',
            'host_type' => 'EVENTFROG',
            'tags' => $tags,
            'audience' => 'Public',
            'age_restriction' => 'ALL',
            'official_ticket_url' => $item['presaleLink'] ?? ($item['url'] ?? null),
            'external_url' => $item['url'] ?? null,
            'source_attribution' => 'Eventfrog',
            'external_source' => 'eventfrog',
            'external_id' => $externalId,
            'external_modified_at' => !empty($item['modifyDate']) ? Carbon::parse($item['modifyDate']) : null,
            'admin_status' => $isPublicActive ? 'PUBLISHED' : 'PAUSED',
            'is_active' => $isPublicActive ? 1 : 0,
            'is_cancelled' => $isCancelled,
            'is_sold_out' => (bool) ($item['soldOut'] ?? false),
            'lowest_ticket_price' => isset($item['lowestTicketPrice']) ? (float) $item['lowestTicketPrice'] : null,
        ];

        if ($existing) {
            $existing->update($attributes);
            return 'updated';
        }

        Event::create($attributes);
        return 'created';
    }

    /**
     * Download missing/changed Eventfrog images for a page of events in parallel.
     *
     * @param array<int, array> $events
     * @param \Illuminate\Support\Collection<string, Event> $existingByExternalId
     * @return array<string, string>
     */
    protected function prefetchEventImages(array $events, $existingByExternalId): array
    {
        $urlsToDownload = [];

        foreach ($events as $item) {
            $externalId = isset($item['id']) ? (string) $item['id'] : '';
            $imageUrl = $item['emblemToShow']['url'] ?? null;
            if ($externalId === '' || empty($imageUrl)) {
                continue;
            }

            $existing = $existingByExternalId->get($externalId);
            if (
                $existing
                && $existing->image
                && $existing->external_image_url === $imageUrl
                && Storage::disk('public')->exists('events/' . $existing->image)
            ) {
                continue;
            }

            $urlsToDownload[$imageUrl] = $imageUrl;
        }

        if (empty($urlsToDownload)) {
            return [];
        }

        $downloaded = [];
        foreach (array_chunk(array_values($urlsToDownload), 25) as $chunk) {
            try {
                $responses = Http::pool(function ($pool) use ($chunk) {
                    foreach ($chunk as $idx => $url) {
                        $pool->as((string) $idx)->timeout(8)->get($url);
                    }
                });

                foreach ($chunk as $idx => $url) {
                    $res = $responses[(string) $idx] ?? null;
                    if ($res instanceof \Illuminate\Http\Client\Response && $res->successful() && !empty($res->body())) {
                        $extension = $this->guessImageExtension($url, $res->header('Content-Type'));
                        $filename = 'ef_' . md5($url) . '.' . $extension;
                        Storage::disk('public')->put('events/' . $filename, $res->body());
                        $downloaded[$url] = $filename;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('[EventfrogService] Parallel image download notice', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $downloaded;
    }

    /**
     * Download Eventfrog image to local public storage (no hotlinking).
     */
    protected function syncEventImage(?string $imageUrl, ?Event $existing = null): ?string
    {
        if (empty($imageUrl)) {
            return $existing?->image;
        }

        // Reuse existing local image if URL has not changed and file still exists
        if (
            $existing
            && $existing->image
            && $existing->external_image_url === $imageUrl
            && Storage::disk('public')->exists('events/' . $existing->image)
        ) {
            return $existing->image;
        }

        try {
            $response = Http::timeout(15)->get($imageUrl);
            if (!$response->successful() || empty($response->body())) {
                return $existing?->image;
            }

            $extension = $this->guessImageExtension($imageUrl, $response->header('Content-Type'));
            $filename = 'ef_' . md5($imageUrl) . '.' . $extension;

            Storage::disk('public')->put('events/' . $filename, $response->body());

            return $filename;
        } catch (\Throwable $e) {
            Log::warning('[EventfrogService] Image download failed', [
                'url' => $imageUrl,
                'error' => $e->getMessage(),
            ]);
            return $existing?->image;
        }
    }

    /**
     * Resolve formatted location string and coordinates from Eventfrog location cache.
     *
     * @return array{location_string: string, lat: float|null, lng: float|null}
     */
    protected function resolveLocationData(array $locationIds, string $locationAlias, array $locationCache): array
    {
        $firstLoc = null;
        foreach ($locationIds as $locId) {
            $key = (string) $locId;
            if (isset($locationCache[$key])) {
                $firstLoc = $locationCache[$key];
                break;
            }
        }

        if (!$firstLoc) {
            return [
                'location_string' => $locationAlias !== '' ? Str::limit($locationAlias, 255, '') : 'Switzerland',
                'lat' => null,
                'lng' => null,
            ];
        }

        $locTitle = $locationAlias !== '' ? $locationAlias : $this->pickLocalizedText($firstLoc['title'] ?? null);
        $parts = array_filter([
            $locTitle,
            $firstLoc['addressLine'] ?? null,
            trim(($firstLoc['zip'] ?? '') . ' ' . ($firstLoc['city'] ?? '')),
            $firstLoc['country'] ?? null,
        ]);

        return [
            'location_string' => Str::limit(implode(', ', $parts) ?: 'Switzerland', 255, ''),
            'lat' => isset($firstLoc['lat']) ? (float) $firstLoc['lat'] : null,
            'lng' => isset($firstLoc['lng']) ? (float) $firstLoc['lng'] : null,
        ];
    }

    /**
     * Pick the best localized string from an Eventfrog multilingual object.
     */
    public function pickLocalizedText(mixed $value, array $preferredLocales = ['en', 'de', 'fr', 'it']): string
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (!is_array($value) || empty($value)) {
            return '';
        }

        foreach ($preferredLocales as $locale) {
            if (!empty($value[$locale]) && is_string($value[$locale])) {
                return trim($value[$locale]);
            }
        }

        foreach ($value as $text) {
            if (!empty($text) && is_string($text)) {
                return trim($text);
            }
        }

        return '';
    }

    protected function guessImageExtension(string $url, ?string $contentType): string
    {
        if ($contentType) {
            $mime = strtolower(explode(';', $contentType)[0]);
            $byMime = match (trim($mime)) {
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
                default => null,
            };
            if ($byMime !== null) {
                return $byMime;
            }
        }

        $pathExt = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        return in_array($pathExt, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) ? $pathExt : 'jpg';
    }
}
