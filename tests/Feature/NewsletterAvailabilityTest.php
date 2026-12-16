<?php

namespace Tests\Feature;

use App\Jobs\SendEmail;
use App\Mail\UpcomingWorkshops;
use App\Mail\UserWelcome;
use App\Models\EmailSubscriptions;
use App\Models\Location;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SiteOption;
use App\Models\User;
use App\Models\Workshop;
use App\Services\NewsletterAiContext;
use App\Services\NewsletterProductSelectionService;
use App\Services\WeeklyWorkplanService;
use App\Support\EndOfDays;
use App\Support\NewsletterSending;
use App\Support\RequestMemo;
use App\Support\ShopAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class NewsletterAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_closed_store_is_hidden_in_preview_and_email_without_erasing_saved_products(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $this->workshop($admin, 'Upcoming Maker Workshop');
        $selector = app(NewsletterProductSelectionService::class);
        $draft = $selector->draft();
        $selector->savePresentation($draft, [
            'subject' => 'Buy the featured kit',
            'hero_header' => 'Store promotion headline',
            'hero_cta' => 'Shop for kits',
            'content_order' => 'store',
        ]);
        $before = $selector->selection();
        $this->assertTrue(collect($before['sections'])->flatMap(fn ($section) => $section['products'])->contains('id', $product->id));

        $this->setOption(ShopAvailability::PUBLIC_ENABLED_OPTION);
        $this->app->forgetInstance(ShopAvailability::class);

        $this->get(route('admin.newsletter.index'))->assertOk()
            ->assertSeeText('The public store is closed.')
            ->assertSeeText('Upcoming Maker Workshop')
            ->assertDontSeeText($product->title)
            ->assertDontSeeText('Store promotion headline')
            ->assertDontSee('data-newsletter-panel="store"', false);

        $email = new UpcomingWorkshops('subscriber@example.com', storeSelection: $before);
        $html = $email->render();
        $this->assertStringContainsString('Upcoming Maker Workshop', $html);
        $this->assertStringNotContainsString($product->title, $html);
        $this->assertStringNotContainsString('Store promotion headline', $html);
        $this->assertStringNotContainsString('Browse the Store', $html);
        $this->assertSame('store', $draft->fresh()->content_order);
        $this->assertSame([$product->id], $draft->fresh()->sections[0]['product_ids']);
        $this->assertSame([], app(NewsletterAiContext::class)->message()['new_or_restocked_store_products']);

        $this->put(route('admin.subscription.store-promotion.update'), [
            'subject' => 'Our workshops',
            'hero_header' => 'Make something',
            'hero_cta' => 'See the upcoming workshops',
            'content_order' => 'workshops',
        ])->assertRedirect(route('admin.newsletter.index'));
        $this->assertSame('Our workshops', $draft->fresh()->subject);
        $this->assertSame([$product->id], $draft->fresh()->sections[0]['product_ids']);
    }

    public function test_store_is_rechecked_when_a_previously_queued_newsletter_is_delivered(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $this->workshop($admin, 'Workshop Still Goes Ahead');
        $selector = app(NewsletterProductSelectionService::class);
        $selector->savePresentation($selector->draft(), [
            'subject' => 'Buy the featured kit',
            'hero_header' => 'Store promotion headline',
            'hero_cta' => 'Shop for kits',
            'content_order' => 'store',
        ]);
        $job = unserialize(serialize(new SendEmail('subscriber@example.com', new UpcomingWorkshops('subscriber@example.com'))));
        $this->assertNotEmpty($job->mailable->storePromotion['sections']);

        $this->setOption(ShopAvailability::PUBLIC_ENABLED_OPTION);
        $this->app->forgetInstance(ShopAvailability::class);

        $job->handle();
        $html = app('mail.manager')->mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Workshop Still Goes Ahead', $html);
        $this->assertStringNotContainsString($product->title, $html);
        $this->assertStringNotContainsString('Store promotion headline', $html);
    }

    public function test_turning_off_newsletter_sending_blocks_all_send_entry_points(): void
    {
        Queue::fake();
        $this->admin();
        $subscription = EmailSubscriptions::query()->create(['email' => 'subscriber@example.com', 'confirmed' => now()]);
        $this->setOption(NewsletterSending::ENABLED_OPTION);

        $this->get(route('admin.newsletter.index'))->assertOk()->assertSeeText('Newsletter sending is turned off');
        $this->assertFalse(app(WeeklyWorkplanService::class)->build()['newsletter']['sendingEnabled']);
        foreach ([
            [route('admin.subscription.send-now', $subscription), []],
            [route('admin.subscription.send-test-now'), ['test_email' => 'preview@example.com']],
            [route('admin.subscription.send-all-now'), []],
        ] as [$url, $data]) {
            $this->from(route('admin.newsletter.index'))->post($url, $data)
                ->assertRedirect(route('admin.newsletter.index'))
                ->assertSessionHas('message-title', 'Newsletter not sent');
        }

        $this->artisan('email:send')->expectsOutput('Newsletter sending is disabled.')->assertSuccessful();
        Queue::assertNothingPushed();

        $this->setOption(NewsletterSending::ENABLED_OPTION, '1');
        $this->post(route('admin.subscription.send-now', $subscription))->assertSessionHas('message-title', 'Newsletter queued');
        Queue::assertPushed(SendEmail::class, 1);
    }

    public function test_already_queued_newsletters_are_skipped_but_other_mail_still_sends(): void
    {
        $newsletter = new SendEmail('subscriber@example.com', new UpcomingWorkshops('subscriber@example.com'));
        $this->setOption(NewsletterSending::ENABLED_OPTION);

        $newsletter->handle();
        $this->assertDatabaseCount('sent_emails', 0);

        (new SendEmail('customer@example.com', new UserWelcome('customer@example.com')))->handle();
        $this->assertDatabaseHas('sent_emails', ['recipient' => 'customer@example.com', 'status' => 'sent']);
    }

    public function test_end_of_days_pauses_newsletters_without_overwriting_the_saved_switch(): void
    {
        $this->admin();
        $this->setOption(NewsletterSending::ENABLED_OPTION, '1');
        $queued = new SendEmail('subscriber@example.com', new UpcomingWorkshops('subscriber@example.com'));
        $this->setOption(EndOfDays::OPTION, '1');

        $this->get(route('admin.newsletter.index'))->assertOk()
            ->assertSeeText('End of Days is on. Newsletter sending is paused.');
        $this->from(route('admin.newsletter.index'))->post(route('admin.subscription.send-all-now'))
            ->assertRedirect(route('admin.newsletter.index'))
            ->assertSessionHas('message-title', 'Newsletter not sent');
        $this->artisan('email:send')->expectsOutput('Newsletter sending is disabled.')->assertSuccessful();
        $queued->handle();
        $this->assertDatabaseCount('sent_emails', 0);

        (new SendEmail('customer@example.com', new UserWelcome('customer@example.com')))->handle();
        $this->assertDatabaseHas('sent_emails', ['recipient' => 'customer@example.com', 'status' => 'sent']);
        $this->assertDatabaseHas('site_options', ['name' => NewsletterSending::ENABLED_OPTION, 'value' => '1']);

        $this->setOption(EndOfDays::OPTION, '0');
        $this->assertTrue(NewsletterSending::isEnabled());
        $this->setOption(NewsletterSending::ENABLED_OPTION, '0');
        $this->setOption(EndOfDays::OPTION, '1');
        $this->setOption(EndOfDays::OPTION, '0');
        $this->assertFalse(NewsletterSending::isEnabled());
    }

    private function setOption(string $name, string $value = '0'): void
    {
        SiteOption::query()->updateOrCreate(['name' => $name], ['value' => $value]);
        app(RequestMemo::class)->clear();
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        $this->actingAs($admin);

        return $admin;
    }

    private function workshop(User $admin, string $title): void
    {
        Location::factory()->create();
        Media::query()->create([
            'name' => 'stemmechanics-logo.png',
            'title' => 'Newsletter',
            'hash' => str_repeat('b', 64),
            'mime_type' => 'image/png',
            'size' => 100,
            'user_id' => $admin->id,
        ]);
        Workshop::factory()->create([
            'user_id' => $admin->id,
            'title' => $title,
            'starts_at' => now()->addDays(10),
            'ends_at' => now()->addDays(10)->addHour(),
            'closes_at' => now()->addDays(9),
        ]);
    }

    private function product(): Product
    {
        $category = ProductCategory::factory()->create(['name' => 'Kits', 'slug' => 'kits']);
        $product = Product::factory()->create(['title' => 'Featured Gadget Kit', 'inventory_quantity' => 10]);
        $product->categories()->attach($category);

        return $product;
    }
}
