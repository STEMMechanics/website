<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountController;
use App\Jobs\SendEmail;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\SiteOption;
use App\Models\SquareWebhookEvent;
use App\Models\User;
use App\Support\EndOfDays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EndOfDaysSiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_mode_defaults_off_and_admin_can_toggle_and_reverse_it(): void
    {
        $this->get('/')->assertOk()->assertDontSee('A note from James', false);
        $this->get('/cairns-minecraft')->assertOk();
        $this->get('/workshops/123412321')->assertNotFound();

        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        $this->actingAs($admin);
        $this->get(route('admin.site_option.index', ['search' => EndOfDays::OPTION]))
            ->assertOk()->assertSeeText(EndOfDays::OPTION);

        $option = SiteOption::query()->where('name', EndOfDays::OPTION)->firstOrFail();
        $this->assertSame('0', $option->value);
        $this->putJson(route('admin.site_option.update', $option), ['value' => '1'])->assertOk();
        $this->get('/')->assertOk()->assertSee('A note from James', false);
        $this->get('/admin/dashboard')->assertOk();
        $this->postJson(route('admin.site_option.reset-default', $option))->assertOk();
        $this->get('/')->assertOk()->assertDontSee('A note from James', false);
    }

    public function test_farewell_and_combined_archive_replace_the_public_site(): void
    {
        $this->enableMode();

        $this->get('/')->assertOk()
            ->assertSee('mailto:james@stemmechanics.com.au', false)
            ->assertSeeText('on to new adventures')
            ->assertSeeText('I might not get back to everyone')
            ->assertSee('href="/minecraft"', false)
            ->assertSee('aria-label="Minecraft and STEMCraft downloads"', false)
            ->assertSee('title="Minecraft and STEMCraft downloads"', false)
            ->assertDontSee('<nav', false);
        $this->get('/minecraft')->assertOk()
            ->assertSeeText('Minecraft World Archive')
            ->assertSee('href="/" aria-label="STEMMechanics home"', false)
            ->assertSeeText('STEMCraft')
            ->assertSeeText('Cairns Minecraft')
            ->assertSee('/downloads/2205-cm-creative.zip')
            ->assertSee('/downloads/2205-cm-creative-complete.zip')
            ->assertSee('/downloads/2103-cm-survival.zip')
            ->assertDontSee('<nav', false);

        foreach (['/cairns-minecraft', '/cairns-minecraft/cats', '/cairnsminecraft/anything', '/stemcraft/server', '/stemcraft-news'] as $path) {
            $this->get($path)->assertRedirect('/minecraft');
        }
        foreach (['/workshops', '/store', '/sponsor', '/register', '/unknown-old-page', '/sitemap.xml'] as $path) {
            $this->get($path)->assertRedirect('/');
        }
        $this->get('/workshops/123412321')->assertRedirect('/');
        $this->head('/workshops/123412321')->assertRedirect('/');
        $this->getJson('/workshops/123412321')->assertNotFound();
        $this->get('/pay/123412321')->assertNotFound();
        $this->get('/downloads/not-published.zip')->assertNotFound();
        $this->post('/register')->assertNotFound();
        $this->post('/sponsor/checkout')->assertNotFound();
    }

    public function test_farewell_and_normal_footer_link_the_deployed_release(): void
    {
        $commit = str_repeat('a', 40);
        config(['app.version' => '1.4.6', 'app.commit' => $commit]);

        $this->get('/')->assertOk()
            ->assertSee('href="https://github.com/STEMMechanics/website/releases/tag/1.4.6"', false)
            ->assertSeeText('v1.4.6 (aaaaaaaaaa)');

        $this->enableMode();

        $this->get('/')->assertOk()
            ->assertSee('class="build-version"', false)
            ->assertSee('href="https://github.com/STEMMechanics/website/releases/tag/1.4.6"', false)
            ->assertSeeText('v1.4.6 (aaaaaaaaaa)')
            ->assertSee('href="/portfolio"', false)
            ->assertSeeInOrder(['class="corner-controls"', 'class="corner-links"', 'class="gallery-link"', 'class="minecraft-link"', 'class="build-version"'], false);
    }

    public function test_farewell_links_main_build_to_its_exact_commit(): void
    {
        $commit = str_repeat('b', 40);
        config(['app.version' => 'main', 'app.commit' => $commit]);
        $this->enableMode();

        $this->get('/')->assertOk()
            ->assertSee('href="https://github.com/STEMMechanics/website/commit/'.$commit.'"', false)
            ->assertSeeText('main (bbbbbbbbbb)');
    }

    public function test_farewell_does_not_link_invalid_build_metadata(): void
    {
        config(['app.version' => '../../main', 'app.commit' => 'invalid/commit']);
        $this->enableMode();

        $this->get('/')->assertOk()
            ->assertSee('class="build-version"', false)
            ->assertDontSee('https://github.com/STEMMechanics/website/commit/', false)
            ->assertDontSee('https://github.com/STEMMechanics/website/releases/tag/', false)
            ->assertDontSee('../../main', false)
            ->assertDontSee('invalid/commit', false);
    }

    public function test_workshop_portfolio_is_available_only_in_closed_mode(): void
    {
        $this->get('/')->assertOk()->assertDontSee('See what we made');
        $this->get('/portfolio')->assertNotFound();
        $this->get('/work')->assertNotFound();

        $this->enableMode();

        $this->get('/')->assertOk()->assertSee('href="/portfolio"', false)
            ->assertSee('class="gallery-link"', false)
            ->assertSee('aria-label="See what we made"', false);
        $this->get('/portfolio')->assertOk()
            ->assertSeeText('See what we made')
            ->assertSeeText('Operation Game')
            ->assertSeeText('Popsicle Bridges')
            ->assertSeeText('Pinball Machines')
            ->assertSeeText('Paper Speakers')
            ->assertSeeText('micro:bit Rock Paper Scissors')
            ->assertSeeText('Piggy Strongholds')
            ->assertSee('href="/" aria-label="STEMMechanics home"', false)
            ->assertSee('data-gallery-return', false)
            ->assertSeeText('STEM Makers Day')
            ->assertSeeText('LEGO Battle Bots')
            ->assertDontSee('<header', false)
            ->assertDontSee('<nav', false)
            ->assertDontSee('/workshops/', false);
        $photos = config('workshop_portfolio.photos');
        $this->assertCount(60, $photos);
        foreach ($photos as [, $filename]) {
            $this->assertFileExists(public_path('finale/assets/work/'.$filename.'.webp'));
        }
        $this->head('/portfolio')->assertOk();
        $this->get('/work')->assertRedirect('/portfolio');
        $this->head('/work')->assertRedirect('/portfolio');
        $this->post('/portfolio')->assertStatus(405);
    }

    public function test_non_admin_cannot_sign_in_with_password_or_existing_email_link(): void
    {
        $this->enableMode();
        $user = User::factory()->create(['password' => Hash::make('test-password')]);
        $token = $user->tokens()->create(['type' => 'login', 'data' => []]);
        $this->get('/login')->assertOk()->assertSeeText('Sign-in is for administrators only.')
            ->assertDontSee('href="'.route('register').'"', false);
        $this->post('/login', ['login' => $user->email, 'password' => 'test-password', 'altcha' => 'valid'])->assertOk();
        $this->assertGuest();
        $this->get(route('login', ['token' => $token->id]))->assertOk();
        $this->assertGuest();

        Queue::fake([SendEmail::class]);
        $this->post('/login', ['login' => $user->email, 'method' => 'email', 'altcha' => 'valid'])->assertOk();
        Queue::assertNotPushed(SendEmail::class);
        $this->assertSame(1, $user->tokens()->count());

        $this->actingAs($user)->get('/account')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_admin_can_sign_in_and_still_needs_the_existing_mfa(): void
    {
        $this->enableMode();
        config(['security.admin_mfa_required' => true]);

        $admin = User::factory()->create(['password' => Hash::make('test-password'), 'tfa_secret' => 'JBSWY3DPEHPK3PXP']);
        $admin->groups()->create(['slug' => 'admin']);

        $this->get('/admin/dashboard')->assertRedirect(route('login'));
        $this->post('/login', ['login' => $admin->email, 'password' => 'test-password', 'altcha' => 'valid'])
            ->assertOk()->assertViewIs('auth.login-2fa');
        $this->assertGuest();
        $this->post('/login', [
            'login' => $admin->email,
            'totp' => AccountController::getTFAInstance()->getCode($admin->tfa_secret),
            'altcha' => 'valid',
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($admin);
        $this->get('/admin/dashboard')->assertOk();
    }

    public function test_already_issued_payment_and_quote_links_still_work(): void
    {
        $this->enableMode();
        $invoice = Invoice::factory()->create([
            'status' => Invoice::STATUS_ISSUED,
            'total_amount' => 110,
        ]);
        $this->get(route('invoice.public.pay.show', $invoice))
            ->assertOk()->assertSeeText('Invoice '.$invoice->invoice_number);
        $this->postJson(route('invoice.public.pay.process', $invoice))
            ->assertUnprocessable();

        $quote = Quote::factory()->create(['status' => Quote::STATUS_OPEN]);
        $this->get(URL::signedRoute('quote.magic.show', ['quote' => $quote]))->assertOk();
        $this->get(route('quote.magic.show', ['quote' => $quote]))->assertForbidden();
        $this->get('/tickets')->assertOk();
        $this->get('/sponsor/manage')->assertOk();
    }

    public function test_square_webhook_still_checks_signatures_and_processes_valid_events(): void
    {
        $this->enableMode();
        config([
            'services.square.enabled' => true,
            'services.square.webhook_signature_key' => 'test-secret',
            'services.square.webhook_url' => route('webhook.square'),
        ]);
        $this->postJson('/webhooks/square', ['event_id' => 'invalid'])->assertUnauthorized();
        $this->assertDatabaseMissing('square_webhook_events', ['event_id' => 'invalid']);
        $body = '{"event_id":"finale-test","type":"payout.paid","data":{"type":"payout"}}';
        $signature = base64_encode(hash_hmac('sha256', route('webhook.square').$body, 'test-secret', true));
        $this->call('POST', '/webhooks/square', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SQUARE_HMACSHA256_SIGNATURE' => $signature,
        ], $body)->assertOk()->assertJson(['ok' => true]);
        $this->assertNotNull(SquareWebhookEvent::query()->where('event_id', 'finale-test')->firstOrFail()->processed_at);
        $this->get('/up')->assertOk();
    }

    public function test_admin_can_edit_both_pages_without_enabling_mode_or_changing_downloads(): void
    {
        $url = route('admin.site_option.end-of-days');
        $save = route('admin.site_option.end-of-days.update');
        $values = [
            'farewell' => '<b>Thank you, Cairns!</b>',
            'future_projects' => '',
            'signoff' => "See you around,\nJames",
            'contact_email' => 'workshops+farewell@example.com',
            'archive_title' => 'Our Minecraft worlds',
            'archive_intro' => 'A new archive introduction.',
            'stemcraft_heading' => 'STEMCraft worlds',
            'stemcraft_availability' => 'Export in progress.',
            'cairns_heading' => 'Cairns Minecraft worlds',
            'cairns_intro' => 'These are the original Cairns maps.',
            'download_url' => 'https://example.com/unapproved.zip',
        ];

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->put($save, $values)->assertForbidden();

        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        $this->actingAs($admin)->get($url)->assertOk()
            ->assertSeeText('Farewell homepage')->assertSeeText('Minecraft archive')->assertSeeText('Save page text');
        $this->putJson($save, array_replace($values, ['contact_email' => 'not an email']))
            ->assertUnprocessable()->assertJsonValidationErrors('contact_email');
        $this->put($save, $values)->assertRedirect($url);

        $this->get('/')->assertOk()->assertDontSeeText('Thank you, Cairns!');
        $this->get('/minecraft')->assertOk()
            ->assertSeeText('Our Minecraft worlds')
            ->assertSeeText('A new archive introduction.')
            ->assertSeeText('Export in progress.')
            ->assertSeeText('These are the original Cairns maps.')
            ->assertSee('href="/downloads/2205-cm-creative.zip"', false)
            ->assertDontSee('unapproved.zip');

        $this->enableMode();
        $this->get('/')->assertOk()
            ->assertSee('&lt;b&gt;Thank you, Cairns!&lt;/b&gt;', false)
            ->assertDontSee('<b>Thank you, Cairns!</b>', false)
            ->assertDontSeeText('I may still take on the odd project')
            ->assertSee('mailto:workshops%2Bfarewell@example.com', false)
            ->assertDontSeeText('Our Minecraft worlds');
    }

    private function enableMode(): void
    {
        SiteOption::query()->create(['name' => EndOfDays::OPTION, 'value' => '1']);
    }
}
