<?php

namespace Tests\Feature;

use App\Mail\UpcomingWorkshops;
use App\Models\AnalyticsEvent;
use App\Models\Location;
use App\Models\Media;
use App\Models\NewsletterStoreTheme;
use App\Models\Organisation;
use App\Models\SiteOption;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Workshop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkshopVisibilityRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_external_registration_button_records_a_click_and_redirects_to_provider(): void
    {
        $workshop = $this->createWorkshop(
            title: 'External Registration Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'link'
        );
        $workshop->update(['registration_data' => 'https://tickets.example.com/register']);

        $this->get(route('workshop.show', $workshop))
            ->assertOk()
            ->assertSee(route('workshop.registration.redirect', $workshop));

        $this->get(route('workshop.registration.redirect', $workshop))
            ->assertRedirect('https://tickets.example.com/register');

        $this->assertDatabaseHas('analytics_events', [
            'event_type' => AnalyticsEvent::TYPE_REGISTRATION_CLICK,
            'route_name' => 'workshop.registration.redirect',
            'workshop_id' => $workshop->id,
        ]);
    }

    public function test_closed_ticket_registration_does_not_show_get_tickets_button(): void
    {
        $workshop = $this->createWorkshop(
            title: 'Past Ticket Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'tickets',
            price: '15'
        );
        $workshop->update([
            'starts_at' => now()->subDay(),
            'ends_at' => now()->subHours(22),
            'closes_at' => now()->subHour(),
            'max_tickets' => 10,
        ]);

        $this->get(route('workshop.show', $workshop))
            ->assertOk()
            ->assertViewHas('canGetTickets', false)
            ->assertSee('Registration for this event has closed.')
            ->assertDontSee('Get Tickets');
    }

    public function test_private_custom_registration_message_replaces_the_generic_private_notice(): void
    {
        $customMessage = 'This is a private workshop for children attending Caravonica OSHC. Registrations are managed directly by Caravonica OSHC, so please contact their team to book your child’s place.';
        $workshop = $this->createWorkshop(
            title: 'Caravonica OSHC Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            isPrivate: true,
            registration: 'message'
        );
        $workshop->update(['registration_data' => $customMessage]);

        $this->get(route('workshop.show', $workshop))
            ->assertOk()
            ->assertSee($customMessage, false)
            ->assertDontSee('This workshop is a private event and is not open to public registration.', false);
    }

    public function test_dash_price_hides_an_unknown_non_ticket_price_from_public_surfaces(): void
    {
        $workshop = $this->createWorkshop(
            title: 'Externally Managed Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'message',
            price: '-'
        );
        $workshop->update(['registration_data' => 'Contact the organiser to register.']);

        $this->get(route('workshop.show', $workshop))
            ->assertOk()
            ->assertSee($workshop->title)
            ->assertDontSee('Free')
            ->assertDontSee('fa-dollar-sign', false)
            ->assertDontSee('priceCurrency', false);

        $this->get(route('workshop.index'))
            ->assertOk()
            ->assertSee($workshop->title)
            ->assertDontSee('Free');

        $this->get(route('workshop.feed'))
            ->assertOk()
            ->assertSee($workshop->title)
            ->assertDontSee('<sm:price>', false);
    }

    public function test_admin_external_registration_click_is_not_recorded(): void
    {
        $workshop = $this->createWorkshop(
            title: 'External Registration Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'link'
        );
        $workshop->update(['registration_data' => 'https://tickets.example.com/register']);

        $this->actingAs($this->createAdminUser())
            ->get(route('workshop.registration.redirect', $workshop))
            ->assertRedirect('https://tickets.example.com/register');

        $this->assertDatabaseMissing('analytics_events', [
            'event_type' => AnalyticsEvent::TYPE_REGISTRATION_CLICK,
            'workshop_id' => $workshop->id,
        ]);
    }

    public function test_hidden_workshops_are_excluded_from_public_index_search_and_upcoming_email(): void
    {
        $hiddenWorkshop = $this->createWorkshop(
            title: 'Hidden Robotics Session',
            status: 'open',
            isHidden: true,
            publishAt: now()->subDay()
        );

        $indexResponse = $this->get(route('workshop.index'));
        $indexResponse->assertOk();
        $indexResponse->assertViewHas('workshops', function ($workshops) use ($hiddenWorkshop) {
            return ! collect($workshops->items())->contains(fn (Workshop $workshop) => $workshop->id === $hiddenWorkshop->id);
        });

        $searchResponse = $this->get(route('search.index', ['q' => 'Robotics']));
        $searchResponse->assertOk();
        $searchResponse->assertViewHas('workshops', function ($workshops) use ($hiddenWorkshop) {
            return ! collect($workshops->items())->contains(fn (Workshop $workshop) => $workshop->id === $hiddenWorkshop->id);
        });

        $mailable = new UpcomingWorkshops('tester@example.com');
        $this->assertFalse(
            $mailable->workshops->contains(fn (Workshop $workshop) => $workshop->id === $hiddenWorkshop->id)
        );
    }

    public function test_public_workshop_page_exposes_an_rss_feed_and_feed_excludes_hidden_items(): void
    {
        $publicWorkshop = $this->createWorkshop(
            title: 'Public Robotics Session',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            ages: '9-12',
            summary: 'A public workshop for the feed.',
            price: '27.5'
        );

        $hiddenWorkshop = $this->createWorkshop(
            title: 'Hidden RSS Session',
            status: 'open',
            isHidden: true,
            publishAt: now()->subDay()
        );

        $draftWorkshop = $this->createWorkshop(
            title: 'Draft RSS Session',
            status: 'draft',
            isHidden: false,
            publishAt: now()->subDay()
        );

        $indexResponse = $this->get(route('workshop.index'));
        $indexResponse->assertOk();
        $indexResponse->assertSee(route('workshop.feed'));

        $feedResponse = $this->get(route('workshop.feed'));
        $feedResponse->assertOk();
        $feedResponse->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8');
        $feedResponse->assertSee('Public Robotics Session');
        $feedResponse->assertSee(route('workshop.show', $publicWorkshop));
        $feedResponse->assertSee($publicWorkshop->hero?->url('md'), false);
        $feedResponse->assertSee('type="image/png"', false);
        $feedResponse->assertSee('<sm:startDate>', false);
        $feedResponse->assertSee('<sm:endDate>', false);
        $feedResponse->assertSee($publicWorkshop->getPublicLocationLabel(), false);
        $feedResponse->assertSee('<sm:price>27.50</sm:price>', false);
        $feedResponse->assertSee('<sm:ages>9-12</sm:ages>', false);
        $feedResponse->assertSee('<sm:status>Open</sm:status>', false);
        $feedResponse->assertDontSee('Hidden RSS Session');
        $feedResponse->assertDontSee('Draft RSS Session');
        $feedResponse->assertSee('STEMMechanics Workshops');

        $this->assertTrue($publicWorkshop->isPubliclyVisible());
        $this->assertTrue($hiddenWorkshop->isPubliclyVisible());
        $this->assertFalse($draftWorkshop->isPubliclyVisible());
    }

    public function test_public_workshop_feed_is_valid_xml(): void
    {
        $this->createWorkshop(
            title: 'XML & Robotics Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            summary: 'Build, test & explore together.'
        );

        $response = $this->get(route('workshop.feed'));
        $response->assertOk();

        $content = $response->getContent();
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $content);

        $document = new \DOMDocument;
        $previousLibxmlSetting = libxml_use_internal_errors(true);
        $isValid = $document->loadXML($content, LIBXML_NONET);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxmlSetting);

        $errorMessage = implode("\n", array_map(
            static fn (\LibXMLError $error): string => trim($error->message).' at line '.$error->line,
            $errors
        ));

        $this->assertTrue($isValid, $errorMessage);
        $this->assertSame('rss', $document->documentElement?->nodeName);
        $this->assertSame(1, $document->getElementsByTagName('item')->length);
    }

    public function test_public_workshop_feed_publishes_registration_workflows_and_explicit_type(): void
    {
        $ticketed = $this->createWorkshop(
            title: 'Ticketed feed workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'tickets'
        );
        $external = $this->createWorkshop(
            title: 'External feed workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'link'
        );
        $interest = $this->createWorkshop(
            title: 'Interest feed workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'interest'
        );
        $email = $this->createWorkshop(
            title: 'Email feed workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'email'
        );
        $message = $this->createWorkshop(
            title: 'STEMCraft feed workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'message',
            isOnline: true,
            type: Workshop::TYPE_STEMCRAFT
        );
        $none = $this->createWorkshop(
            title: 'No registration feed workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'none'
        );
        $privateExternal = $this->createWorkshop(
            title: 'Private external feed workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            isPrivate: true,
            registration: 'link'
        );

        $external->update(['registration_data' => 'https://tickets.example.com/register']);
        $email->update(['registration_data' => 'bookings@example.com']);
        $privateExternal->update(['registration_data' => 'https://private.example.com/register']);

        $xml = $this->workshopFeedXml();

        $expected = [
            [$ticketed, [
                'registrationType' => 'tickets',
                'registrationUrl' => route('workshop.ticket.flow.start', $ticketed),
                'type' => Workshop::TYPE_PHYSICAL,
            ]],
            [$external, [
                'registrationType' => 'link',
                'registrationUrl' => 'https://tickets.example.com/register',
                'type' => Workshop::TYPE_PHYSICAL,
            ]],
            [$interest, [
                'registrationType' => 'interest',
                'registrationUrl' => route('workshop.show', $interest),
                'type' => Workshop::TYPE_PHYSICAL,
            ]],
            [$email, [
                'registrationType' => 'email',
                'registrationUrl' => 'mailto:bookings@example.com',
                'type' => Workshop::TYPE_PHYSICAL,
            ]],
            [$message, [
                'registrationType' => 'message',
                'registrationUrl' => route('workshop.show', $message),
                'type' => Workshop::TYPE_STEMCRAFT,
            ]],
            [$none, [
                'registrationType' => 'none',
                'registrationUrl' => '',
                'type' => Workshop::TYPE_PHYSICAL,
            ]],
            [$privateExternal, [
                'registrationType' => 'link',
                'registrationUrl' => '',
                'type' => Workshop::TYPE_PHYSICAL,
            ]],
        ];

        foreach ($expected as [$workshop, $values]) {
            $item = $this->workshopFeedItem($xml, $workshop);
            $namespaced = $item->children('https://stemmechanics.com/ns/rss/workshop');

            $this->assertSame((string) $workshop->id, (string) $namespaced->id);
            $this->assertSame($values['registrationType'], (string) $namespaced->registrationType);
            $this->assertSame($values['registrationUrl'], (string) $namespaced->registrationUrl);
            $this->assertSame($workshop->isPrivate() ? 'private' : 'open', (string) $namespaced->statusCode);
            $this->assertSame($values['type'], (string) $namespaced->type);
        }
    }

    public function test_public_workshop_feed_retains_recent_cancellations_and_omits_hidden_or_deleted_workshops(): void
    {
        $cancelled = $this->createWorkshop(
            title: 'Recently cancelled feed workshop',
            status: 'cancelled',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'tickets'
        );
        $cancelled->update([
            'starts_at' => now()->subDays(20),
            'ends_at' => now()->subDays(20)->addHours(2),
            'closes_at' => now()->subDays(21),
        ]);

        $hidden = $this->createWorkshop(
            title: 'Hidden feed workshop',
            status: 'open',
            isHidden: true,
            publishAt: now()->subDay()
        );
        $deleted = $this->createWorkshop(
            title: 'Deleted feed workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay()
        );
        $deleted->delete();

        $xml = $this->workshopFeedXml();
        $cancelledItem = $this->workshopFeedItem($xml, $cancelled);
        $cancelledNamespaced = $cancelledItem->children('https://stemmechanics.com/ns/rss/workshop');

        $this->assertSame('Cancelled', (string) $cancelledNamespaced->status);
        $this->assertSame('cancelled', (string) $cancelledNamespaced->statusCode);
        $this->assertSame('tickets', (string) $cancelledNamespaced->registrationType);
        $this->assertSame('', (string) $cancelledNamespaced->registrationUrl);
        $this->assertCount(0, $xml->xpath('//item[sm:id = '.(int) $hidden->id.']'));
        $this->assertCount(0, $xml->xpath('//item[sm:id = '.(int) $deleted->id.']'));
    }

    public function test_public_workshop_feed_hides_private_addresses_and_shows_hosted_for_labels(): void
    {
        $privateVenue = Location::query()->create([
            'name' => 'Secret Venue',
            'address' => '88 Secret Lane',
            'address_url' => 'https://example.com/secret-venue',
        ]);

        $privateWorkshop = $this->createWorkshop(
            title: 'Private feed session',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            isPrivate: true
        );

        $host = Organisation::factory()->create(['name' => 'Primary School Robotics Club']);
        $privateWorkshop->update([
            'location_id' => $privateVenue->id,
            'hosted_for_organisation_id' => $host->id,
        ]);

        $feedResponse = $this->get(route('workshop.feed'));

        $feedResponse->assertOk();
        $feedResponse->assertSee('Primary School Robotics Club', false);
        $feedResponse->assertDontSee('88 Secret Lane');
        $feedResponse->assertDontSee('Secret Venue');
    }

    public function test_public_workshop_index_defaults_to_cards_and_exposes_a_calendar_toggle(): void
    {
        $publicWorkshop = $this->createWorkshop(
            title: 'Public Robotics Session',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay()
        );

        $response = $this->get(route('workshop.index'));

        $response->assertOk();
        $response->assertSee('Public Robotics Session');
        $response->assertSee(route('workshop.feed'));
        $response->assertSee('aria-label="Calendar view"', false);
        $response->assertDontSee('data-dynamic-list="workshop-index"', false);
        $response->assertSee(route('workshop.index', [
            'view' => 'calendar',
            'month' => now()->format('Y-m'),
        ]));

        $this->assertTrue($publicWorkshop->isPubliclyVisible());
    }

    public function test_public_workshop_index_cards_show_a_compact_early_bird_badge(): void
    {
        $publicWorkshop = $this->createWorkshop(
            title: 'Public Early Bird Session',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            price: '20.00'
        );
        $publicWorkshop->update([
            'early_bird_price' => '15.00',
            'early_bird_ticket_limit' => 3,
            'early_bird_ends_at' => now()->addDay(),
        ]);

        $response = $this->get(route('workshop.index'));

        $response->assertOk();
        $response->assertSee('Public Early Bird Session');
        $response->assertSee('Early Bird', false);
        $response->assertDontSee('Save $5.00 with earlybird pricing', false);
    }

    public function test_public_workshop_index_calendar_view_groups_workshops_and_shows_month_navigation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 5, 15, 12, 0, 0, config('app.timezone')));

        try {
            $monthStart = now()->startOfMonth()->addDays(10);
            $nextMonthStart = now()->startOfMonth()->addMonthNoOverflow()->addDays(8);

            $this->createWorkshop(
                title: 'Workshop this month',
                status: 'open',
                isHidden: false,
                publishAt: now()->subDay()
            )->update([
                'starts_at' => $monthStart,
                'ends_at' => $monthStart->copy()->addHours(2),
            ]);

            $this->createWorkshop(
                title: 'Cancelled workshop',
                status: 'cancelled',
                isHidden: false,
                publishAt: now()->subDay()
            )->update([
                'starts_at' => $monthStart->copy()->addDays(1),
                'ends_at' => $monthStart->copy()->addDays(1)->addHours(2),
            ]);

            $this->createWorkshop(
                title: 'Workshop next month',
                status: 'open',
                isHidden: false,
                publishAt: now()->subDay()
            )->update([
                'starts_at' => $nextMonthStart,
                'ends_at' => $nextMonthStart->copy()->addHours(2),
            ]);

            $this->createWorkshop(
                title: 'Hidden calendar session',
                status: 'open',
                isHidden: true,
                publishAt: now()->subDay()
            )->update([
                'starts_at' => $monthStart->copy()->addDays(2),
                'ends_at' => $monthStart->copy()->addDays(2)->addHours(2),
            ]);

            $this->createWorkshop(
                title: 'Draft calendar session',
                status: 'draft',
                isHidden: false,
                publishAt: now()->subDay()
            )->update([
                'starts_at' => $monthStart->copy()->addDays(3),
                'ends_at' => $monthStart->copy()->addDays(3)->addHours(2),
            ]);

            $response = $this->get(route('workshop.index', [
                'view' => 'calendar',
                'month' => $monthStart->format('Y-m'),
            ]));

            $response->assertOk();
            $response->assertSee($monthStart->format('F Y'));
            $response->assertSeeInOrder(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']);
            $response->assertSee(route('workshop.index'));
            $response->assertSee('aria-label="Card view"', false);
            $response->assertDontSee('data-dynamic-list="workshop-index"', false);
            $response->assertSee('title="Previous month"', false);
            $response->assertSee('title="Next month"', false);
            $response->assertSee('Workshop this month');
            $response->assertSee('Open');
            $response->assertSee('bg-emerald-600', false);
            $response->assertDontSee('sm-banner-open', false);
            $response->assertSee('Cancelled workshop');
            $response->assertSee('Canc.', false);
            $response->assertSee('title="Cancelled"', false);
            $response->assertDontSee('Workshop next month');
            $response->assertDontSee('Hidden calendar session');
            $response->assertDontSee('Draft calendar session');
            $response->assertDontSee(route('workshop.past.index', [
                'view' => 'calendar',
                'month' => $monthStart->format('Y-m'),
            ]));
            $response->assertSee(route('workshop.index', [
                'view' => 'calendar',
                'month' => $monthStart->copy()->subMonthNoOverflow()->format('Y-m'),
            ]));
            $response->assertSee(route('workshop.index', [
                'view' => 'calendar',
                'month' => $monthStart->copy()->addMonthNoOverflow()->format('Y-m'),
            ]));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_public_calendar_shows_a_workshop_on_each_day_it_spans(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 5, 15, 12, 0, 0, config('app.timezone')));

        try {
            $startsAt = Carbon::create(2026, 6, 12, 9, 0, 0, config('app.timezone'));
            $workshop = $this->createWorkshop(
                title: 'Multi-day public workshop',
                status: 'open',
                isHidden: false,
                publishAt: now()->subDay()
            );
            $workshop->update([
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addDays(3)->setTime(16, 0),
            ]);

            $response = $this->get(route('workshop.index', [
                'view' => 'calendar',
                'month' => $startsAt->format('Y-m'),
            ]));

            $response->assertOk();
            $this->assertSame(6, substr_count($response->getContent(), 'Multi-day public workshop'));
            $this->assertSame(2, substr_count($response->getContent(), 'Continues'));
            $response->assertSeeText('Ends 4:00 pm');
            $response->assertSee('lg:rounded-l-none lg:border-l-0', false);
            $response->assertSee('lg:rounded-r-none lg:border-r-0', false);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_public_workshop_index_calendar_view_shades_configured_school_holiday_days(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 5, 15, 12, 0, 0, config('app.timezone')));

        try {
            $holidayStart = Carbon::create(2026, 6, 27, 0, 0, 0, config('app.timezone'));
            $holidayEnd = Carbon::create(2026, 7, 12, 0, 0, 0, config('app.timezone'));
            SiteOption::query()->updateOrCreate(
                ['name' => 'workshops.school-holidays'],
                ['value' => $holidayStart->format('Y-m-d').' to '.$holidayEnd->format('Y-m-d')]
            );
            SiteOption::query()->updateOrCreate(
                ['name' => 'workshops.school-holidays-label'],
                ['value' => 'Term break']
            );

            $workshopStart = $holidayStart->copy()->addDays(3)->setTime(9, 30);
            $this->createWorkshop(
                title: 'Public holiday workshop',
                status: 'open',
                isHidden: false,
                publishAt: now()->subDay()
            )->update([
                'starts_at' => $workshopStart,
                'ends_at' => $workshopStart->copy()->addHours(2),
            ]);

            $response = $this->get(route('workshop.index', [
                'view' => 'calendar',
                'month' => $holidayStart->format('Y-m'),
            ]));

            $response->assertOk();
            $response->assertSee('Term break');
            $response->assertSee('bg-amber-50', false);
            $response->assertSee('Public holiday workshop');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_public_workshop_index_calendar_view_hides_private_addresses_but_shows_hosted_for_labels(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 5, 15, 12, 0, 0, config('app.timezone')));

        try {
            $monthStart = now()->startOfMonth()->addDays(10);
            $privateVenue = Location::query()->create([
                'name' => 'Secret Venue',
                'address' => '88 Secret Lane',
                'address_url' => 'https://example.com/secret-venue',
            ]);

            $workshop = $this->createWorkshop(
                title: 'Private robotics session',
                status: 'open',
                isHidden: false,
                publishAt: now()->subDay(),
                isPrivate: true
            );

            $host = Organisation::factory()->create(['name' => 'Primary School Robotics Club']);
            $workshop->update([
                'starts_at' => $monthStart,
                'ends_at' => $monthStart->copy()->addHours(2),
                'location_id' => $privateVenue->id,
                'hosted_for_organisation_id' => $host->id,
            ]);

            $response = $this->get(route('workshop.index', [
                'view' => 'calendar',
                'month' => $monthStart->format('Y-m'),
            ]));

            $response->assertOk();
            $response->assertSee('Primary School Robotics Club');
            $response->assertDontSee('88 Secret Lane');
            $response->assertDontSee('Secret Venue');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_private_workshops_are_excluded_from_upcoming_email(): void
    {
        $privateWorkshop = $this->createWorkshop(
            title: 'Private Robotics Session',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            isPrivate: true
        );

        $mailable = new UpcomingWorkshops('tester@example.com');

        $this->assertFalse(
            $mailable->workshops->contains(fn (Workshop $workshop) => $workshop->id === $privateWorkshop->id)
        );
    }

    public function test_upcoming_workshops_mailable_splits_online_and_physical_workshops(): void
    {
        config()->set('newsletter.upcoming_workshops.hero_messages', [[
            'header' => 'Test header copy',
            'cta' => 'Test CTA copy',
            'subject' => 'Test subject copy',
        ]]);
        config()->set('newsletter.upcoming_workshops.button_label', 'Browse Workshop List');

        $owner = User::factory()->create();
        $heroName = 'hero-'.Str::lower(Str::random(8)).'.png';

        Media::query()->create([
            'name' => $heroName,
            'title' => 'Hero',
            'hash' => str_repeat('b', 64),
            'mime_type' => 'image/png',
            'size' => 2048,
            'user_id' => $owner->id,
        ]);

        $onlineWorkshop = Workshop::query()->create([
            'title' => 'Online Robotics Workshop',
            'content' => '<p>Workshop content</p>',
            'starts_at' => now()->addDays(10),
            'ends_at' => now()->addDays(10)->addHours(2),
            'publish_at' => now()->subDay(),
            'closes_at' => now()->addDays(9),
            'status' => 'open',
            'price' => 'Free',
            'registration' => 'tickets',
            'location_id' => null,
            'user_id' => $owner->id,
            'hero_media_name' => $heroName,
        ]);

        $physicalWorkshop = Workshop::query()->create([
            'title' => 'City Lab Robotics Workshop',
            'content' => '<p>Workshop content</p>',
            'starts_at' => now()->addDays(14),
            'ends_at' => now()->addDays(14)->addHours(2),
            'publish_at' => now()->subDay(),
            'closes_at' => now()->addDays(13),
            'status' => 'open',
            'price' => 'Free',
            'registration' => 'tickets',
            'location_id' => Location::factory()->create(['name' => 'City Lab'])->id,
            'user_id' => $owner->id,
            'hero_media_name' => $heroName,
        ]);

        $earlierWorkshop = Workshop::query()->create([
            'title' => 'North Hall Robotics Workshop',
            'content' => '<p>Workshop content</p>',
            'starts_at' => now()->addDays(6),
            'ends_at' => now()->addDays(6)->addHours(2),
            'publish_at' => now()->subDay(),
            'closes_at' => now()->addDays(5),
            'status' => 'open',
            'price' => 'Free',
            'registration' => 'tickets',
            'location_id' => Location::factory()->create(['name' => 'North Hall'])->id,
            'user_id' => $owner->id,
            'hero_media_name' => $heroName,
        ]);

        $laterOnlineStartsAt = now()->addDays(12)->setTime(17, 30);
        $laterOnlineWorkshop = Workshop::query()->create([
            'title' => 'Weekly Online Course',
            'content' => '<p>Course content</p>',
            'starts_at' => $laterOnlineStartsAt,
            'ends_at' => $laterOnlineStartsAt->copy()->addHour(),
            'publish_at' => now()->subDay(),
            'closes_at' => now()->addDays(11),
            'status' => 'open',
            'price' => 'Free',
            'registration' => 'tickets',
            'location_id' => null,
            'user_id' => $owner->id,
            'hero_media_name' => $heroName,
        ]);

        $mailable = new UpcomingWorkshops('tester@example.com');
        $rendered = $mailable->render();

        $this->assertTrue(
            $mailable->onlineWorkshops->contains(fn (Workshop $workshop) => $workshop->id === $onlineWorkshop->id)
        );
        $this->assertTrue(
            $mailable->workshops->contains(fn (Workshop $workshop) => $workshop->id === $physicalWorkshop->id)
        );
        $this->assertTrue(
            $mailable->workshops->contains(fn (Workshop $workshop) => $workshop->id === $earlierWorkshop->id)
        );
        $this->assertTrue(
            $mailable->onlineWorkshops->contains(fn (Workshop $workshop) => $workshop->id === $laterOnlineWorkshop->id)
        );
        $this->assertStringNotContainsString('&lt;h2', $rendered);
        $this->assertStringNotContainsString('&lt;p', $rendered);
        $this->assertStringNotContainsString('Here’s a fresher look', $rendered);
        $this->assertStringContainsString('logo-dark.png', $rendered);
        $this->assertStringContainsString('Test header copy', $rendered);
        $this->assertStringContainsString('Test CTA copy', $rendered);
        $this->assertSame('Test subject copy', $mailable->subject);
        $this->assertStringContainsString('Browse Workshop List', $rendered);
        $this->assertStringContainsString('City Lab Robotics Workshop', $rendered);
        $this->assertStringContainsString('North Hall Robotics Workshop', $rendered);
        $this->assertStringContainsString('Weekly Online Course', $rendered);
        $this->assertStringContainsString('border-left: 8px solid #ea580c', $rendered);
        $this->assertStringContainsString('border-left: 8px solid #2563eb', $rendered);
        $this->assertStringNotContainsString('border-left: 8px solid #16a34a', $rendered);
        $this->assertSame(3, substr_count($rendered, '(2 hours)'));
        $this->assertStringContainsString('Get Tickets', $rendered);
        $this->assertGreaterThanOrEqual(5, substr_count($rendered, '?md'));
    }

    public function test_upcoming_workshops_mailable_limits_the_combined_chronological_selection_to_six(): void
    {
        $workshops = collect(range(1, 8))->map(function (int $number): Workshop {
            $workshop = $this->createWorkshop(
                title: 'Newsletter Workshop '.$number,
                status: 'open',
                isHidden: false,
                publishAt: now()->subDay(),
                isOnline: $number % 2 === 0,
            );
            $workshop->update([
                'starts_at' => now()->addDays($number),
                'ends_at' => now()->addDays($number)->addHours(2),
                'closes_at' => now()->addDays($number)->subHour(),
            ]);

            return $workshop;
        });

        $mailable = new UpcomingWorkshops('tester@example.com');
        $selected = $mailable->workshops->merge($mailable->onlineWorkshops)->sortBy('starts_at')->values();

        $this->assertCount(6, $selected);
        $this->assertSame($workshops->take(6)->pluck('id')->all(), $selected->pluck('id')->all());
    }

    public function test_store_led_newsletter_uses_store_copy_and_places_store_content_first(): void
    {
        config()->set('newsletter.content_order', 'store');
        config()->set('newsletter.store.hero_messages', [[
            'header' => 'Store-led heading',
            'cta' => 'Store-led introduction',
            'subject' => 'Store-led subject',
        ]]);
        $workshop = $this->createWorkshop(
            title: 'Later Workshop Content',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
        );
        $storeSelection = ['source' => 'draft', 'sections' => collect([[
            'title' => 'Earlier Store Content',
            'intro' => 'Store section introduction',
            'products' => collect(),
        ], [
            'title' => 'Second Store Content',
            'intro' => 'Second store introduction',
            'products' => collect(),
        ]])];

        $mailable = new UpcomingWorkshops('tester@example.com', storeSelection: $storeSelection);
        $rendered = $mailable->render();

        $this->assertSame('store', $mailable->contentOrder);
        $this->assertSame('Store-led subject', $mailable->subject);
        $this->assertStringContainsString('Store-led heading', $rendered);
        $this->assertStringNotContainsString('Earlier Store Content', $rendered);
        $this->assertStringContainsString('Second Store Content', $rendered);
        $this->assertStringContainsString('Upcoming workshops', $rendered);
        $this->assertStringContainsString('Book a hands-on session and keep the making going.', $rendered);
        $this->assertLessThan(strrpos($rendered, $workshop->title), strpos($rendered, 'Second Store Content'));
    }

    public function test_store_subject_only_claims_new_arrivals_for_a_created_within_theme(): void
    {
        config()->set('newsletter.store.hero_messages', [['header' => 'Neutral', 'cta' => 'Neutral copy', 'subject' => 'Neutral store subject']]);
        config()->set('newsletter.store.hero_messages_by_match.created_within', [['header' => 'New', 'cta' => 'New copy', 'subject' => 'New arrival subject']]);
        $randomTheme = NewsletterStoreTheme::query()->where('match_type', 'random')->firstOrFail();
        $newTheme = NewsletterStoreTheme::query()->where('match_type', 'created_within')->firstOrFail();

        $randomMail = new UpcomingWorkshops('tester@example.com', storeSelection: ['sections' => collect([['theme_id' => $randomTheme->id]])]);
        $newMail = new UpcomingWorkshops('tester@example.com', storeSelection: ['sections' => collect([['theme_id' => $newTheme->id]])]);

        $this->assertSame('Neutral store subject', $randomMail->heroSubject);
        $this->assertSame('New arrival subject', $newMail->heroSubject);
    }

    public function test_upcoming_workshops_mailable_includes_workshops_starting_more_than_six_hours_ahead(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-29 16:00:00'));

        $owner = User::factory()->create();
        $heroName = 'hero-'.Str::lower(Str::random(8)).'.png';

        Media::query()->create([
            'name' => $heroName,
            'title' => 'Hero',
            'hash' => str_repeat('b', 64),
            'mime_type' => 'image/png',
            'size' => 2048,
            'user_id' => $owner->id,
        ]);

        $includedWorkshop = Workshop::query()->create([
            'title' => 'Tomorrow Morning Robotics',
            'content' => '<p>Workshop content</p>',
            'starts_at' => now()->addHours(18),
            'ends_at' => now()->addHours(20),
            'publish_at' => now()->subDay(),
            'closes_at' => now()->addHours(17),
            'status' => 'open',
            'price' => 'Free',
            'registration' => 'tickets',
            'location_id' => Location::factory()->create(['name' => 'City Lab'])->id,
            'user_id' => $owner->id,
            'hero_media_name' => $heroName,
        ]);

        $excludedWorkshop = Workshop::query()->create([
            'title' => 'Tonight Coding Sprint',
            'content' => '<p>Workshop content</p>',
            'starts_at' => now()->addHours(4),
            'ends_at' => now()->addHours(6),
            'publish_at' => now()->subDay(),
            'closes_at' => now()->addHours(3),
            'status' => 'open',
            'price' => 'Free',
            'registration' => 'tickets',
            'location_id' => Location::factory()->create(['name' => 'City Lab'])->id,
            'user_id' => $owner->id,
            'hero_media_name' => $heroName,
        ]);

        $mailable = new UpcomingWorkshops('tester@example.com');

        $this->assertTrue(
            $mailable->workshops->contains(fn (Workshop $workshop) => $workshop->id === $includedWorkshop->id)
        );
        $this->assertFalse(
            $mailable->workshops->contains(fn (Workshop $workshop) => $workshop->id === $excludedWorkshop->id)
        );

        Carbon::setTestNow();
    }

    public function test_upcoming_workshop_cards_use_summary_when_present_and_fall_back_to_description_when_missing(): void
    {
        config()->set('newsletter.upcoming_workshops.hero_messages', [[
            'header' => 'Test header copy',
            'cta' => 'Test CTA copy',
        ]]);

        $summaryWorkshop = $this->createWorkshop(
            title: 'Custom Summary Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            summary: 'Custom newsletter summary',
            content: '<p>Custom content that should not be used.</p>'
        );

        $generatedWorkshop = $this->createWorkshop(
            title: 'Generated Summary Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            summary: null,
            content: '<p>Generated summary from workshop description.</p>'
        );

        $rendered = (new UpcomingWorkshops('tester@example.com'))->render();

        $this->assertStringContainsString('Custom newsletter summary', $rendered);
        $this->assertStringContainsString('Generated summary from workshop description.', $rendered);
        $this->assertTrue($summaryWorkshop->isPubliclyVisible());
        $this->assertTrue($generatedWorkshop->isPubliclyVisible());
    }

    public function test_newsletter_invites_forwarded_recipients_to_subscribe_without_recipient_data(): void
    {
        $this->createWorkshop(
            title: 'Forward Friendly Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay()
        );

        $rendered = (new UpcomingWorkshops('original-subscriber@example.com'))->render();

        $this->assertStringContainsString("Know someone who'd love this?", $rendered);
        $this->assertStringContainsString('Join the newsletter', $rendered);
        $this->assertStringContainsString('/newsletter-share.png', $rendered);
        $this->assertStringContainsString('utm_campaign=forward_to_friend', html_entity_decode($rendered));
        $this->assertStringContainsString('#subscribe', $rendered);
        $this->assertStringNotContainsString('original-subscriber%40example.com', $rendered);
    }

    public function test_hidden_workshop_is_accessible_by_direct_url_even_before_publish_date(): void
    {
        $hiddenWorkshop = $this->createWorkshop(
            title: 'Hidden Direct Access Workshop',
            status: 'open',
            isHidden: true,
            publishAt: now()->addDays(3)
        );

        $this->get(route('workshop.show', $hiddenWorkshop))
            ->assertOk()
            ->assertSee('Hidden Direct Access Workshop')
            ->assertSee('meta name="robots" content="noindex, nofollow"', false);
    }

    public function test_non_hidden_workshop_with_future_publish_date_is_not_accessible_by_direct_url(): void
    {
        $workshop = $this->createWorkshop(
            title: 'Future Published Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->addDays(2)
        );

        $this->get(route('workshop.show', $workshop))
            ->assertNotFound();
    }

    public function test_workshop_show_redirects_non_canonical_slugs_to_the_canonical_url(): void
    {
        $workshop = $this->createWorkshop(
            title: 'Canonical Robotics Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay()
        );

        $this->get('/workshops/old-title-'.$workshop->id)
            ->assertRedirect(route('workshop.show', $workshop));
    }

    public function test_underage_warning_is_hidden_for_online_workshops(): void
    {
        $onlineWorkshop = $this->createWorkshop(
            title: 'Online Coding Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            ages: '8+',
            isOnline: true
        );

        $this->get(route('workshop.show', $onlineWorkshop))
            ->assertOk()
            ->assertDontSee('Parental supervision may be required for children 8 years of age and under.');
    }

    public function test_ticketed_workshops_include_event_offers_even_when_the_price_is_written_as_free(): void
    {
        $workshop = $this->createWorkshop(
            title: 'Free Green Screen Workshop',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            registration: 'tickets',
            price: 'Free'
        );

        $this->get(route('workshop.show', $workshop))
            ->assertOk()
            ->assertSee('"offers"', false)
            ->assertSee('"priceCurrency":"AUD"', false)
            ->assertSee('"price":"0.00"', false)
            ->assertSee(route('workshop.ticket.flow.start', $workshop), false);
    }

    public function test_stemcraft_workshop_show_page_uses_stemcraft_registration_and_location_copy(): void
    {
        $workshop = $this->createWorkshop(
            title: 'STEMCraft Build Night',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay(),
            isOnline: true,
            registration: 'none',
            type: Workshop::TYPE_STEMCRAFT
        );

        $this->get(route('workshop.show', $workshop))
            ->assertOk()
            ->assertSee('No registration required. Simply join the STEMCraft server at the workshop date and time.', false)
            ->assertSee('How to join', false)
            ->assertSee(route('stemcraft.join'), false)
            ->assertSee('<a href="'.route('stemcraft.join').'" class="link">STEMCraft</a>', false)
            ->assertSee('STEMMechanics Minecraft Server', false);
    }

    public function test_admin_workshop_index_shows_copy_public_page_link_for_non_draft_workshops(): void
    {
        $admin = $this->createAdminUser();
        $publicWorkshop = $this->createWorkshop(
            title: 'Public Robotics Session',
            status: 'open',
            isHidden: false,
            publishAt: now()->subDay()
        );
        $draftWorkshop = $this->createWorkshop(
            title: 'Draft Robotics Session',
            status: 'draft',
            isHidden: false,
            publishAt: now()->subDay()
        );

        $response = $this->actingAs($admin)
            ->get(route('admin.workshop.index'));

        $response->assertOk()
            ->assertSeeText($publicWorkshop->title)
            ->assertSeeText($draftWorkshop->title);

        $this->assertSame(1, substr_count($response->getContent(), 'title="Copy public page link"'));
    }

    private function createWorkshop(
        string $title,
        string $status,
        bool $isHidden,
        \DateTimeInterface $publishAt,
        bool $isPrivate = false,
        ?string $ages = '8+',
        ?string $summary = null,
        ?string $content = null,
        bool $isOnline = false,
        string $registration = 'none',
        ?string $price = 'Free',
        string $type = Workshop::TYPE_PHYSICAL
    ): Workshop {
        $owner = User::factory()->create();
        // Keep venue text stable for the public price visibility assertions.
        $location = $isOnline ? null : Location::factory()->create([
            'name' => 'City Lab',
            'address' => '123 Example Street',
            'suburb' => 'Brisbane',
            'state' => 'QLD',
            'postcode' => '4000',
            'address_url' => 'https://example.com/city-lab',
        ]);
        $heroName = 'hero-'.strtolower((string) str()->random(8)).'.png';

        Media::query()->create([
            'name' => $heroName,
            'title' => 'Hero',
            'hash' => str_repeat('a', 64),
            'mime_type' => 'image/png',
            'size' => 2048,
            'user_id' => $owner->id,
        ]);

        return Workshop::query()->create([
            'title' => $title,
            'content' => $content ?? '<p>Workshop content</p>',
            'summary' => $summary,
            'ages' => $ages,
            'starts_at' => now()->addDays(10),
            'ends_at' => now()->addDays(10)->addHours(2),
            'publish_at' => $publishAt,
            'closes_at' => now()->addDays(9),
            'status' => $status,
            'type' => $type,
            'price' => $price,
            'is_private' => $isPrivate,
            'is_hidden' => $isHidden,
            'registration' => $registration,
            'location_id' => $location?->id,
            'user_id' => $owner->id,
            'hero_media_name' => $heroName,
        ]);
    }

    private function workshopFeedXml(): \SimpleXMLElement
    {
        $response = $this->get(route('workshop.feed'));
        $response->assertOk();

        $xml = simplexml_load_string($response->getContent());
        $this->assertInstanceOf(\SimpleXMLElement::class, $xml);
        $xml->registerXPathNamespace('sm', 'https://stemmechanics.com/ns/rss/workshop');

        return $xml;
    }

    private function workshopFeedItem(\SimpleXMLElement $xml, Workshop $workshop): \SimpleXMLElement
    {
        $items = $xml->xpath('//item');
        foreach ($items as $item) {
            $namespaced = $item->children('https://stemmechanics.com/ns/rss/workshop');
            if ((string) $namespaced->id === (string) $workshop->id) {
                return $item;
            }
        }

        $this->fail('Workshop '.$workshop->id.' was not found in the feed.');
    }

    private function createAdminUser(): User
    {
        $admin = User::factory()->create();
        UserGroup::query()->create([
            'user_id' => $admin->id,
            'slug' => 'admin',
        ]);

        return $admin;
    }
}
