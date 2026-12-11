<?php

namespace Tests\Feature;

use App\Jobs\SendEmail;
use App\Mail\WeeklyWorkplan;
use App\Models\AnalyticsEvent;
use App\Models\Invoice;
use App\Models\Location;
use App\Models\Media;
use App\Models\Quote;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreOrder;
use App\Models\Reminder;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Workshop;
use App\Models\WorkshopInterest;
use App\Models\WorkshopTemplateTask;
use App\Services\ReminderService;
use App\Services\WeeklyWorkplanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WeeklyWorkplanAutomationTest extends TestCase
{
    use RefreshDatabase;

    public function test_actionable_orders_appear_immediately_and_unpaid_orders_after_a_day(): void
    {
        $expected = [];
        foreach (StoreOrder::ACTION_REQUIRED_STATUSES as $status) {
            $expected[] = StoreOrder::factory()->create(['status' => $status])->id;
        }
        $expected[] = StoreOrder::factory()->create(['status' => StoreOrder::STATUS_PENDING_PAYMENT, 'created_at' => now()->subHours(25)])->id;
        foreach ([StoreOrder::STATUS_PENDING_PAYMENT, StoreOrder::STATUS_SHIPPED, StoreOrder::STATUS_COLLECTED, StoreOrder::STATUS_FULFILLED, StoreOrder::STATUS_CANCELLED] as $status) {
            StoreOrder::factory()->create(['status' => $status]);
        }
        $workplan = app(WeeklyWorkplanService::class)->build();
        $this->assertEqualsCanonicalizing($expected, $workplan['orders']->modelKeys());
        StoreOrder::query()->whereIn('id', $expected)->update(['status' => StoreOrder::STATUS_FULFILLED]);
        $this->assertCount(0, app(WeeklyWorkplanService::class)->build()['orders']);
    }

    public function test_stock_followups_respect_shared_pools_variants_and_replenishment(): void
    {
        $shared = Product::factory()->create(['title' => 'Shared pigs', 'product_type' => Product::PRODUCT_TYPE_PHYSICAL, 'shared_inventory' => true, 'inventory_quantity' => 4, 'inventory_units' => 5, 'low_stock_threshold' => 5]);
        ProductVariant::factory()->count(2)->create(['product_id' => $shared->id, 'inventory_units' => 10, 'inventory_quantity' => 0]);
        $independent = Product::factory()->create(['title' => 'Independent kits', 'product_type' => Product::PRODUCT_TYPE_PHYSICAL, 'inventory_quantity' => 100, 'low_stock_threshold' => 5]);
        $variant = ProductVariant::factory()->create(['product_id' => $independent->id, 'name' => 'Small kit', 'inventory_quantity' => 2]);
        ProductVariant::factory()->create(['product_id' => $independent->id, 'is_active' => false, 'inventory_quantity' => 0]);
        $empty = Product::factory()->create(['product_type' => Product::PRODUCT_TYPE_PHYSICAL, 'inventory_quantity' => 0, 'low_stock_threshold' => null]);
        Product::factory()->create(['product_type' => Product::PRODUCT_TYPE_PHYSICAL, 'inventory_quantity' => null]);
        Product::factory()->create(['status' => 'archived', 'product_type' => Product::PRODUCT_TYPE_PHYSICAL, 'inventory_quantity' => 0]);
        Product::factory()->create(['product_type' => Product::PRODUCT_TYPE_DIGITAL, 'inventory_quantity' => 0]);
        $workplan = app(WeeklyWorkplanService::class)->build();
        $rows = $workplan['lowStock'];
        $this->assertCount(3, $rows);
        $this->assertSame($empty->id, $rows->first()['product_id']);
        $this->assertSame(4, $rows->firstWhere('product_id', $shared->id)['available']);
        $this->assertTrue($rows->firstWhere('product_id', $shared->id)['shared']);
        $this->assertStringContainsString('Small kit', $rows->firstWhere('product_id', $independent->id)['title']);
        $admin = User::factory()->create();
        UserGroup::factory()->create(['user_id' => $admin->id, 'slug' => 'admin']);
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Restock')->assertSee('Shared pigs');
        $this->assertStringContainsString('Shared pigs', view('pdf.weekly-workplan', ['workplan' => $workplan])->render());
        $this->assertStringContainsString('Stock to replenish', (new WeeklyWorkplan($workplan))->render());
        $shared->update(['inventory_quantity' => 60]);
        $variant->update(['inventory_quantity' => 20]);
        $empty->update(['inventory_quantity' => 10]);
        $this->assertCount(0, app(WeeklyWorkplanService::class)->build()['lowStock']);
    }

    public function test_fortnightly_workplan_is_queued_for_admins(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['email' => 'admin@example.com', 'dashboard_email_opt_in' => true]);
        UserGroup::factory()->create(['user_id' => $admin->id, 'slug' => 'admin']);

        $this->artisan('workplan:send-fortnightly')->assertSuccessful();

        Queue::assertPushed(SendEmail::class, fn (SendEmail $job): bool => $job->to === 'admin@example.com' && $job->mailable instanceof WeeklyWorkplan);
    }

    public function test_dashboard_email_requires_opt_in_and_has_no_fallback_recipient(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['dashboard_email_opt_in' => false]);
        UserGroup::factory()->create(['user_id' => $admin->id, 'slug' => 'admin']);
        config(['mail.from.address' => 'fallback@example.com']);
        $this->artisan('workplan:send-fortnightly')->assertSuccessful();
        Queue::assertNotPushed(SendEmail::class);
    }

    public function test_fortnightly_workplan_email_renders(): void
    {
        $location = Location::factory()->create(['name' => 'Cairns Library']);
        $owner = User::factory()->create();
        $media = Media::query()->create([
            'name' => 'email-location-workshop.png',
            'title' => 'Email location workshop',
            'hash' => str_repeat('e', 64),
            'mime_type' => 'image/png',
            'size' => 1024,
            'user_id' => $owner->id,
        ]);
        Workshop::factory()->create([
            'title' => 'Email location workshop',
            'starts_at' => now()->addDay(),
            'location_id' => $location->id,
            'user_id' => $owner->id,
            'hero_media_name' => $media->name,
        ]);
        Workshop::factory()->create([
            'title' => 'Cancelled workshop should be hidden',
            'starts_at' => now()->addDay(),
            'status' => 'cancelled',
            'location_id' => $location->id,
            'user_id' => $owner->id,
            'hero_media_name' => $media->name,
        ]);
        Workshop::factory()->create([
            'title' => 'Draft workshop should be hidden',
            'starts_at' => now()->addDay(),
            'status' => 'draft',
            'location_id' => $location->id,
            'user_id' => $owner->id,
            'hero_media_name' => $media->name,
        ]);
        $html = (new WeeklyWorkplan(app(WeeklyWorkplanService::class)->build()))->render();

        $this->assertStringContainsString('Fortnightly Workplan', $html);
        $this->assertStringContainsString('font-size: 32px', $html);
        $this->assertStringContainsString('font-size: 24px', $html);
        $this->assertStringContainsString('Cairns Library', $html);
        $this->assertStringNotContainsString('Cancelled workshop should be hidden', $html);
        $this->assertStringNotContainsString('Draft workshop should be hidden', $html);
        $this->assertStringContainsString('Next newsletter', $html);
        $this->assertStringContainsString('Review or change the newsletter', $html);
        $this->assertStringContainsString('Last fortnight at a glance', $html);
        $this->assertStringContainsString('no change', $html);
    }

    public function test_website_stats_compare_with_the_previous_fortnight(): void
    {
        AnalyticsEvent::factory()->count(2)->create([
            'event_type' => AnalyticsEvent::TYPE_PAGE_VIEW,
            'route_name' => 'shop.index',
            'created_at' => now()->subDays(2),
        ]);
        AnalyticsEvent::factory()->create([
            'event_type' => AnalyticsEvent::TYPE_PAGE_VIEW,
            'route_name' => 'workshop.show',
            'created_at' => now()->subDays(20),
        ]);

        $workplan = app(WeeklyWorkplanService::class)->build();

        $this->assertSame(2, $workplan['stats']['page_views']);
        $this->assertSame('100.0% growth', $workplan['websiteChanges']['page_views']['label']);
        $this->assertSame('100.0% decline', $workplan['websiteChanges']['workshop_views']['label']);
    }

    public function test_cancelled_workshops_are_excluded_from_coming_up_this_fortnight(): void
    {
        $location = Location::factory()->create();
        $owner = User::factory()->create();
        $media = Media::query()->create([
            'name' => 'workplan-workshop.png',
            'title' => 'Workplan workshop',
            'hash' => str_repeat('w', 64),
            'mime_type' => 'image/png',
            'size' => 1024,
            'user_id' => $owner->id,
        ]);
        $upcoming = Workshop::factory()->create([
            'starts_at' => now()->addDay(),
            'status' => 'open',
            'location_id' => $location->id,
            'user_id' => $owner->id,
            'hero_media_name' => $media->name,
        ]);
        $cancelled = Workshop::factory()->create([
            'starts_at' => now()->addDays(2),
            'status' => 'cancelled',
            'location_id' => $location->id,
            'user_id' => $owner->id,
            'hero_media_name' => $media->name,
        ]);

        $workshops = app(WeeklyWorkplanService::class)->build()['workshops'];

        $this->assertTrue($workshops->contains($upcoming));
        $this->assertFalse($workshops->contains($cancelled));
    }

    public function test_workplan_groups_interests_by_upcoming_open_workshop(): void
    {
        $admin = User::factory()->create();
        UserGroup::factory()->create(['user_id' => $admin->id, 'slug' => 'admin']);
        $location = Location::factory()->create();
        $media = Media::query()->create([
            'name' => 'interest-workplan.png',
            'title' => 'Interest workplan',
            'hash' => str_repeat('i', 64),
            'mime_type' => 'image/png',
            'size' => 1024,
            'user_id' => $admin->id,
        ]);

        $open = Workshop::factory()->create([
            'title' => 'Open robotics workshop',
            'starts_at' => now()->addDays(3),
            'status' => 'open',
            'location_id' => $location->id,
            'user_id' => $admin->id,
            'hero_media_name' => $media->name,
        ]);
        $closed = Workshop::factory()->create([
            'title' => 'Closed future workshop',
            'starts_at' => now()->addDays(4),
            'status' => 'closed',
            'location_id' => $location->id,
            'user_id' => $admin->id,
            'hero_media_name' => $media->name,
        ]);
        $past = Workshop::factory()->create([
            'title' => 'Past open workshop',
            'starts_at' => now()->subDay(),
            'status' => 'open',
            'location_id' => $location->id,
            'user_id' => $admin->id,
            'hero_media_name' => $media->name,
        ]);

        $interestUsers = User::factory()->count(4)->create();
        foreach ([
            [$open, 'Alex Example', 'alex@example.com'],
            [$open, 'Beth Example', 'beth@example.com'],
            [$closed, 'Closed Example', 'closed@example.com'],
            [$past, 'Past Example', 'past@example.com'],
        ] as $index => [$workshop, $name, $email]) {
            WorkshopInterest::query()->create([
                'workshop_id' => $workshop->id,
                'user_id' => $interestUsers[$index]->id,
                'name' => $name,
                'email' => $email,
                'phone' => '',
            ]);
        }

        $workplan = app(WeeklyWorkplanService::class)->build();
        $groups = $workplan['interests'];

        $this->assertCount(1, $groups);
        $this->assertSame($open->id, $groups->first()['workshop']->id);
        $this->assertEqualsCanonicalizing(
            ['alex@example.com', 'beth@example.com'],
            $groups->first()['interests']->pluck('email')->all(),
        );
        $this->assertStringContainsString(
            'Open robotics workshop',
            (new WeeklyWorkplan($workplan))->render(),
        );
        $this->assertStringContainsString(
            'Beth Example',
            view('pdf.weekly-workplan', ['workplan' => $workplan])->render(),
        );

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Open robotics workshop')
            ->assertSee('Alex Example')
            ->assertSee('alex@example.com')
            ->assertSee('Beth Example')
            ->assertSee('beth@example.com')
            ->assertDontSee('closed@example.com')
            ->assertDontSee('past@example.com');
    }

    public function test_dashboard_hides_admin_workshop_interests_without_removing_them(): void
    {
        $admin = User::factory()->create(['email' => 'creator-interest@example.com']);
        $otherAdmin = User::factory()->create(['email' => 'other-admin-interest@example.com']);
        foreach ([$admin, $otherAdmin] as $staffMember) {
            UserGroup::factory()->create(['user_id' => $staffMember->id, 'slug' => 'admin']);
        }
        $location = Location::factory()->create();
        $media = Media::query()->create([
            'name' => 'dashboard-interest.png',
            'title' => 'Dashboard interest',
            'hash' => str_repeat('a', 64),
            'mime_type' => 'image/png',
            'size' => 1024,
            'user_id' => $admin->id,
        ]);
        $attributes = [
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(3)->addHour(),
            'hero_media_name' => $media->name,
            'status' => 'open',
            'registration' => 'interest',
            'location_id' => $location->id,
            'user_id' => $admin->id,
        ];
        $workshop = Workshop::factory()->create($attributes);
        Workshop::factory()->create($attributes);
        $workshop->interests()->create([
            'user_id' => $otherAdmin->id,
            'name' => 'Another Admin',
            'email' => $otherAdmin->email,
            'phone' => '',
        ]);
        $this->post(route('workshop.interest', $workshop), [
            'interest_name' => 'Interested Guest',
            'interest_email' => 'guest-interest@example.com',
        ])->assertRedirect(route('workshop.show', $workshop));

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('guest-interest@example.com')
            ->assertDontSee('mailto:creator-interest@example.com')
            ->assertDontSee('other-admin-interest@example.com')
            ->assertViewHas('workplan', function (array $workplan) use ($workshop): bool {
                $groups = $workplan['interests'];

                return $groups->count() === 1
                    && $groups->first()['workshop']->is($workshop)
                    && $groups->first()['interests']->pluck('email')->all() === ['guest-interest@example.com'];
            });

        $this->assertCount(3, $workshop->interests()->get());
        $this->assertCount(2, app(WeeklyWorkplanService::class)->build()['interests']);
    }

    public function test_admin_can_open_a_workplan_pdf_inline(): void
    {
        $admin = User::factory()->create(['email' => 'reviewer@example.com']);
        UserGroup::factory()->create(['user_id' => $admin->id, 'slug' => 'admin']);

        $this->actingAs($admin)->get(route('admin.dashboard.workplan.pdf'))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'inline; filename="fortnightly-workplan-'.today()->format('Y-m-d').'.pdf"');

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Website last fortnight')
            ->assertSee('no change');

    }

    public function test_completed_workshop_tasks_are_crossed_out_on_the_dashboard_and_workplan_pdf(): void
    {
        $admin = User::factory()->create();
        UserGroup::factory()->create(['user_id' => $admin->id, 'slug' => 'admin']);
        $location = Location::factory()->create(['name' => 'Cairns Library']);
        $media = Media::query()->create([
            'name' => 'completed-task-workshop.png',
            'title' => 'Completed task workshop',
            'hash' => str_repeat('c', 64),
            'mime_type' => 'image/png',
            'size' => 1024,
            'user_id' => $admin->id,
        ]);
        $workshop = Workshop::factory()->create([
            'title' => 'Robotics Lab',
            'status' => 'open',
            'location_id' => $location->id,
            'user_id' => $admin->id,
            'hero_media_name' => $media->name,
            'run_sheet_completed_task_ids' => [321],
        ]);
        Reminder::query()->create([
            'kind' => ReminderService::WORKSHOP_TASK_KIND,
            'remindable_type' => $workshop->getMorphClass(),
            'remindable_id' => $workshop->id,
            'source_type' => (new WorkshopTemplateTask)->getMorphClass(),
            'source_id' => 321,
            'recipient_user_id' => $admin->id,
            'recipient_email' => $admin->email,
            'subject' => 'Workshop task: Pack robots',
            'status' => Reminder::STATUS_PENDING,
            'scheduled_at' => today()->addDay()->setTime(6, 0),
        ]);

        $workplan = app(WeeklyWorkplanService::class)->build();

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['Tasks / reminders', '>0<'], false)
            ->assertSee('text-gray-400 line-through', false);
        $this->assertStringContainsString(
            '<td class="emerald"><strong>0</strong><span>Reminders</span></td>',
            view('pdf.weekly-workplan', ['workplan' => $workplan])->render(),
        );
        $this->assertStringContainsString(
            '<li class="completed">Robotics Lab · Pack robots — '.today()->addDay()->format('D j M').', 6:00am · Cairns Library</li>',
            view('pdf.weekly-workplan', ['workplan' => $workplan])->render(),
        );
    }

    public function test_quote_follow_ups_are_date_driven_and_can_be_snoozed(): void
    {
        $admin = User::factory()->create();
        UserGroup::factory()->create(['user_id' => $admin->id, 'slug' => 'admin']);
        $due = Quote::factory()->create([
            'status' => Quote::STATUS_AWAITING_DECISION,
            'follow_up_at' => today(),
            'valid_until' => today()->addMonths(6),
        ]);
        $later = Quote::factory()->create([
            'status' => Quote::STATUS_OPEN,
            'follow_up_at' => today()->addMonth(),
        ]);
        Quote::factory()->create([
            'status' => Quote::STATUS_OPEN,
            'follow_up_at' => null,
        ]);

        $quotes = app(WeeklyWorkplanService::class)->build()['quotes'];
        $this->assertTrue($quotes->contains($due));
        $this->assertFalse($quotes->contains($later));

        $this->actingAs($admin)->post(route('admin.quote.snooze-follow-up', $due))->assertRedirect();
        $this->assertSame(today()->addDays(7)->toDateString(), $due->fresh()->follow_up_at?->toDateString());
        $this->assertFalse(app(WeeklyWorkplanService::class)->build()['quotes']->contains($due));
    }

    public function test_workplan_includes_unpaid_invoices_due_this_fortnight(): void
    {
        $due = Invoice::factory()->create([
            'status' => Invoice::STATUS_SENT,
            'due_date' => today()->addDay(),
            'total_amount' => 125,
        ]);
        $later = Invoice::factory()->create([
            'status' => Invoice::STATUS_SENT,
            'due_date' => today()->addWeeks(2),
            'total_amount' => 125,
        ]);

        $dueInvoices = app(WeeklyWorkplanService::class)->build()['dueInvoices'];

        $this->assertTrue($dueInvoices->contains($due));
        $this->assertFalse($dueInvoices->contains($later));
    }
}
