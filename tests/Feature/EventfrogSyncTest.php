<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

class EventfrogSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('eventfrog_rubrics_map');
        config()->set('services.eventfrog.base_url', 'https://api.eventfrog.net');
        config()->set('services.eventfrog.api_key', '3B921D69-38D2-4B82-AB3C-B5AFCD765F1D');
        config()->set('services.eventfrog.country', 'CH');
        config()->set('services.eventfrog.per_page', 200);
    }

    public function test_eventfrog_sync_creates_events_batches_locations_and_downloads_images(): void
    {
        Storage::fake('public');

        Http::fake([
            'https://api.eventfrog.net/public/v1/rubrics*' => Http::response([
                'totalNumberOfResources' => 1,
                'rubrics' => [
                    [
                        'id' => 5,
                        'parentId' => 0,
                        'title' => ['en' => 'Party & Nightlife', 'de' => 'Party & Nachtleben'],
                    ],
                ],
            ], 200),
            'https://api.eventfrog.net/public/v1/events*' => Http::response([
                'totalNumberOfResources' => 2,
                'events' => [
                    [
                        'id' => '1234567890123456789',
                        'rubricId' => 5,
                        'title' => ['en' => 'Zurich Pride Night', 'de' => 'Zürich Pride Nacht'],
                        'url' => 'https://www.eventfrog.ch/en/p/event-1234567890123456789',
                        'organizerName' => 'Pride Zurich',
                        'presaleLink' => 'https://tickets.eventfrog.ch/event/1234567890123456789',
                        'emblemToShow' => [
                            'url' => 'https://eventfrog.net/images/pride.jpg',
                            'width' => 800,
                            'height' => 600,
                        ],
                        'begin' => '2026-12-15T20:00:00+01:00',
                        'end' => '2026-12-16T02:00:00+01:00',
                        'cancelled' => false,
                        'visible' => true,
                        'published' => true,
                        'agendaEntryOnly' => false,
                        'littleTicketsLeft' => false,
                        'soldOut' => false,
                        'lowestTicketPrice' => 25.5,
                        'locationIds' => ['111111'],
                        'modifyDate' => '2026-11-28T10:00:00+01:00',
                        'shortDescription' => ['en' => 'A vibrant night in Zurich.'],
                        'descriptionAsHTML' => ['en' => '<p>Join us for Pride Night!</p>'],
                    ],
                    [
                        'id' => '9876543210987654321',
                        'rubricId' => 5,
                        'title' => ['de' => 'Basler Queer Treff'],
                        'url' => 'https://www.eventfrog.ch/de/p/event-9876543210987654321',
                        'organizerName' => 'Queer Basel',
                        'emblemToShow' => null,
                        'begin' => '2026-12-20T18:30:00+01:00',
                        'cancelled' => false,
                        'visible' => true,
                        'published' => true,
                        'agendaEntryOnly' => true,
                        'littleTicketsLeft' => false,
                        'soldOut' => true,
                        'locationIds' => ['222222'],
                        'modifyDate' => '2026-11-28T11:00:00+01:00',
                        'shortDescription' => ['de' => 'Offener Treff in Basel.'],
                        'descriptionAsHTML' => ['de' => '<p>Willkommen in Basel.</p>'],
                    ],
                ],
            ], 200),
            'https://api.eventfrog.net/public/v1/locations*' => Http::response([
                'totalNumberOfResources' => 2,
                'locations' => [
                    [
                        'id' => '111111',
                        'title' => ['en' => 'Club Zukunft'],
                        'addressLine' => 'Dienerstrasse 33',
                        'zip' => '8004',
                        'city' => 'Zürich',
                        'country' => 'CH',
                        'lat' => 47.376887,
                        'lng' => 8.526694,
                        'url' => 'https://eventfrog.ch/loc/111111',
                        'descriptionAsHTML' => ['en' => '<p>Club</p>'],
                        'modifyDate' => '2026-11-01T10:00:00Z',
                    ],
                    [
                        'id' => '222222',
                        'title' => ['de' => 'Kaserne Basel'],
                        'addressLine' => 'Klybeckstrasse 1b',
                        'zip' => '4057',
                        'city' => 'Basel',
                        'country' => 'CH',
                        'lat' => 47.5649,
                        'lng' => 7.5906,
                        'url' => 'https://eventfrog.ch/loc/222222',
                        'descriptionAsHTML' => ['de' => '<p>Kaserne</p>'],
                        'modifyDate' => '2026-11-01T10:00:00Z',
                    ],
                ],
            ], 200),
            'https://eventfrog.net/images/pride.jpg' => Http::response('fake-jpeg-binary', 200, [
                'Content-Type' => 'image/jpeg',
            ]),
        ]);

        $this->artisan('eventfrog:sync', ['--full' => true])
            ->assertExitCode(0);

        $this->assertDatabaseCount('events', 2);

        $zurich = Event::where('external_id', '1234567890123456789')->first();
        $this->assertNotNull($zurich);
        $this->assertEquals('eventfrog', $zurich->external_source);
        $this->assertEquals('Eventfrog', $zurich->source_attribution);
        $this->assertEquals('Zurich Pride Night', $zurich->title);
        $this->assertEquals('2026-12-15', $zurich->event_date);
        $this->assertEquals('PUBLISHED', $zurich->admin_status);
        $this->assertEquals(1, $zurich->is_active);
        $this->assertEquals('Party & Nightlife', $zurich->tags);
        $this->assertEquals('https://tickets.eventfrog.ch/event/1234567890123456789', $zurich->official_ticket_url);
        $this->assertEquals(25.50, (float) $zurich->lowest_ticket_price);
        $this->assertEquals(47.376887, (float) $zurich->lat);
        $this->assertStringContainsString('Club Zukunft', $zurich->location_string);
        $this->assertNotNull($zurich->image);
        Storage::disk('public')->assertExists('events/' . $zurich->image);

        // Verify German fallback when English is absent
        $basel = Event::where('external_id', '9876543210987654321')->first();
        $this->assertNotNull($basel);
        $this->assertEquals('Basler Queer Treff', $basel->title);
        $this->assertTrue($basel->is_sold_out);

        // Verify Bearer auth and exploded location IDs were sent
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/public/v1/locations')
                && str_contains($request->url(), 'id=111111')
                && str_contains($request->url(), 'id=222222')
                && $request->hasHeader('Authorization', 'Bearer 3B921D69-38D2-4B82-AB3C-B5AFCD765F1D');
        });
    }

    public function test_eventfrog_sync_is_idempotent_and_handles_cancellations_and_api_listing(): void
    {
        Storage::fake('public');

        Http::fake([
            'https://api.eventfrog.net/public/v1/rubrics*' => Http::response([
                'totalNumberOfResources' => 0,
                'rubrics' => [],
            ], 200),
            'https://api.eventfrog.net/public/v1/events*' => Http::sequence()
                ->push([
                    'totalNumberOfResources' => 1,
                    'events' => [
                        [
                            'id' => '555555',
                            'rubricId' => 1,
                            'title' => ['en' => 'Bern Community Brunch'],
                            'url' => 'https://www.eventfrog.ch/en/p/event-555555',
                            'begin' => '2026-12-22T11:00:00+01:00',
                            'cancelled' => false,
                            'visible' => true,
                            'published' => true,
                            'soldOut' => false,
                            'agendaEntryOnly' => true,
                            'littleTicketsLeft' => false,
                            'locationIds' => [],
                            'modifyDate' => '2026-11-28T10:00:00Z',
                            'shortDescription' => ['en' => 'Brunch'],
                            'descriptionAsHTML' => ['en' => '<p>Brunch</p>'],
                        ],
                    ],
                ], 200)
                ->push([
                    'totalNumberOfResources' => 1,
                    'events' => [
                        [
                            'id' => '555555',
                            'rubricId' => 1,
                            'title' => ['en' => 'Bern Community Brunch (Cancelled)'],
                            'url' => 'https://www.eventfrog.ch/en/p/event-555555',
                            'begin' => '2026-12-22T11:00:00+01:00',
                            'cancelled' => true,
                            'visible' => true,
                            'published' => true,
                            'soldOut' => false,
                            'agendaEntryOnly' => true,
                            'littleTicketsLeft' => false,
                            'locationIds' => [],
                            'modifyDate' => '2026-11-29T10:00:00Z',
                            'shortDescription' => ['en' => 'Brunch'],
                            'descriptionAsHTML' => ['en' => '<p>Brunch</p>'],
                        ],
                    ],
                ], 200),
        ]);

        // First delta sync -> visible via GET /api/events
        $this->artisan('eventfrog:sync')->assertExitCode(0);

        $user = User::factory()->create();
        Passport::actingAs($user);

        $listResponse = $this->getJson('/api/events');
        $listResponse->assertOk();
        $listResponse->assertJsonFragment([
            'title' => 'Bern Community Brunch',
            'source_attribution' => 'Eventfrog',
        ]);

        // Second delta sync with cancelled=true -> updates same record and hides from active list
        $this->artisan('eventfrog:sync')->assertExitCode(0);

        $this->assertDatabaseCount('events', 1);
        $event = Event::where('external_id', '555555')->first();
        $this->assertTrue($event->is_cancelled);
        $this->assertEquals(0, $event->is_active);
        $this->assertEquals('PAUSED', $event->admin_status);
    }

    public function test_eventfrog_sync_skips_unchanged_events_and_resumes_page_checkpoint(): void
    {
        Storage::fake('public');
        Cache::forget('eventfrog_sync_state_ch');
        config()->set('services.eventfrog.per_page', 1);

        Http::fake([
            'https://api.eventfrog.net/public/v1/rubrics*' => Http::response([
                'totalNumberOfResources' => 0,
                'rubrics' => [],
            ], 200),
            'https://api.eventfrog.net/public/v1/events*page=1*' => Http::response([
                'totalNumberOfResources' => 2,
                'events' => [
                    [
                        'id' => '700001',
                        'rubricId' => 1,
                        'title' => ['en' => 'Page 1 Event'],
                        'url' => 'https://www.eventfrog.ch/en/p/event-700001',
                        'begin' => '2026-12-25T19:00:00+01:00',
                        'cancelled' => false,
                        'visible' => true,
                        'published' => true,
                        'soldOut' => false,
                        'agendaEntryOnly' => true,
                        'littleTicketsLeft' => false,
                        'locationIds' => [],
                        'modifyDate' => '2026-11-28T10:00:00Z',
                        'shortDescription' => ['en' => 'First page'],
                        'descriptionAsHTML' => ['en' => '<p>First page</p>'],
                    ],
                ],
            ], 200),
            'https://api.eventfrog.net/public/v1/events*page=2*' => Http::response([
                'totalNumberOfResources' => 2,
                'events' => [
                    [
                        'id' => '700002',
                        'rubricId' => 1,
                        'title' => ['en' => 'Page 2 Event'],
                        'url' => 'https://www.eventfrog.ch/en/p/event-700002',
                        'begin' => '2026-12-26T19:00:00+01:00',
                        'cancelled' => false,
                        'visible' => true,
                        'published' => true,
                        'soldOut' => false,
                        'agendaEntryOnly' => true,
                        'littleTicketsLeft' => false,
                        'locationIds' => [],
                        'modifyDate' => '2026-11-28T10:00:00Z',
                        'shortDescription' => ['en' => 'Second page'],
                        'descriptionAsHTML' => ['en' => '<p>Second page</p>'],
                    ],
                ],
            ], 200),
        ]);

        // 1. Cron fetches only page 1 of a full sync
        $this->artisan('eventfrog:sync', ['--full' => true, '--max-pages' => 1])
            ->assertExitCode(0);

        $this->assertDatabaseCount('events', 1);
        $this->assertNotNull(Event::where('external_id', '700001')->first());

        $checkpoint = Cache::get('eventfrog_sync_state_ch');
        $this->assertTrue($checkpoint['in_progress_full']);
        $this->assertEquals(2, $checkpoint['next_page']);

        // 2. Admin clicks Sync Eventfrog -> resumes at page 2 (only remaining data fetched)
        $stats = app(\App\Services\EventfrogService::class)->syncEvents(['full' => false]);
        $this->assertTrue($stats['resumed']);
        $this->assertEquals(2, $stats['start_page']);
        $this->assertEquals(1, $stats['created']);
        $this->assertDatabaseCount('events', 2);
        $this->assertNotNull(Event::where('external_id', '700002')->first());

        $finalState = Cache::get('eventfrog_sync_state_ch');
        $this->assertFalse($finalState['in_progress_full']);
        $this->assertNull($finalState['next_page']);

        // 3. Re-running with identical modifyDate skips unchanged rows
        $deltaStats = app(\App\Services\EventfrogService::class)->syncEvents(['full' => true]);
        $this->assertEquals(0, $deltaStats['created']);
        $this->assertEquals(0, $deltaStats['updated']);
        $this->assertEquals(2, $deltaStats['skipped']);
    }
}
