<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountController;
use App\Http\Middleware\RequirePrivilegedMfa;
use App\Jobs\SendEmail;
use App\Mail\WebsiteSecurityAlert;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebsiteSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_bad_passwords_trigger_only_one_alert_and_a_short_cooldown(): void
    {
        $this->withoutVite();
        Queue::fake();
        config(['security.altcha_enabled' => false]);
        $user = $this->admin();
        $this->triggerCooldown($user);
        $this->assertDatabaseCount('security_events', 6);
        $event = SecurityEvent::query()->where('kind', 'login_cooldown')->sole();
        $this->assertSame('high', $event->severity);
        $this->assertSame((string) $user->id, $event->subject_id);
        Queue::assertPushed(SendEmail::class, fn (SendEmail $job) => $job->to === $user->email
            && $job->mailable instanceof WebsiteSecurityAlert && $job->mailable->eventId === $event->id);
        Queue::assertPushed(SendEmail::class, 1);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.4'])
            ->post(route('login.store'), ['login' => $user->email, 'password' => 'invalid-password'])->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->travel(121)->seconds();
        $this->post(route('login.store'), ['login' => $user->email, 'password' => 'invalid-password'])->assertOk();
    }

    public function test_review_link_does_not_unblock_and_release_requires_fresh_admin_mfa(): void
    {
        $this->withoutVite();
        Queue::fake();
        config(['security.altcha_enabled' => false]);
        $user = $this->admin();
        $this->triggerCooldown($user);
        $event = SecurityEvent::query()->where('kind', 'login_cooldown')->sole();
        $review = route('admin.server.security.show', $event);
        $release = route('admin.server.security.release', $event);
        $this->get($review)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($review)->assertForbidden();

        $this->actingAs($user)->get($review)->assertOk()->assertSee('Lift cooldown');
        $this->assertTrue($event->fresh()->isBlocked());
        $this->get($release)->assertNotFound();
        $this->post($release)->assertRedirect(route('security.mfa.show'));
        $this->assertTrue($event->fresh()->isBlocked());

        $code = AccountController::getTFAInstance()->getCode($user->tfa_secret);
        $this->post(route('security.mfa.verify'), ['code' => $code])->assertRedirect($review);
        $this->post($release)->assertRedirect($review);
        $this->assertFalse($event->fresh()->isBlocked());
        $this->assertDatabaseHas('security_events', ['kind' => 'cooldown_released', 'actor_id' => $user->id]);
        $this->post($release)->assertStatus(409);
        $this->post(route('admin.server.security.review', $event))->assertRedirect($review);
        $this->assertNotNull($event->fresh()->reviewed_at);
    }

    public function test_database_downloads_and_admin_grants_require_fresh_mfa_before_running(): void
    {
        $this->withoutVite();
        config(['security.sensitive_action_mfa' => true]);
        $admin = $this->admin();
        $this->actingAs($admin)->withSession(['privileged_mfa' => [
            'fingerprint' => RequirePrivilegedMfa::fingerprint($admin),
            'expires' => now()->addHours(10)->timestamp,
            'confirmed_at' => now()->subMinutes(6)->timestamp,
        ]]);
        $this->get(route('admin.server.database.download', 'missing.sql.gz'))->assertRedirect(route('security.mfa.show'));
        $this->post(route('admin.user.store'), ['firstname' => 'Test', 'email' => 'new-admin@example.test', 'groups' => 'Admin'])
            ->assertRedirect(route('security.mfa.show'));
        $this->assertDatabaseMissing('users', ['email' => 'new-admin@example.test']);
        $this->assertDatabaseHas('security_events', ['kind' => 'step_up_required']);

        $this->withSession(['privileged_mfa' => [
            'fingerprint' => RequirePrivilegedMfa::fingerprint($admin),
            'expires' => now()->addHours(10)->timestamp,
            'confirmed_at' => now()->timestamp,
        ]])->get(route('admin.server.database.download', 'missing.sql.gz'))->assertNotFound();
        $this->assertDatabaseMissing('security_events', ['kind' => 'database_export']);
    }

    public function test_an_invalid_square_signature_is_not_releasable(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        config([
            'services.square.enabled' => true,
            'services.square.webhook_signature_key' => 'test-signature-key',
            'services.square.webhook_url' => route('webhook.square'),
        ]);
        $this->postJson('/webhooks/square', ['event_id' => 'untrusted-event-content'])->assertStatus(401);
        $event = SecurityEvent::query()->where('kind', 'square_signature_failed')->sole();
        $this->assertFalse($event->isBlocked());
        $this->actingAs($admin)->post(route('admin.server.security.release', $event))->assertStatus(409);
    }

    public function test_security_uses_the_audit_mast_tabs_and_standard_filtered_listing(): void
    {
        $event = SecurityEvent::create([
            'kind' => 'admin_granted', 'severity' => 'high', 'outcome' => 'allowed',
        ]);
        SecurityEvent::create([
            'kind' => 'admin_login', 'severity' => 'info', 'outcome' => 'allowed',
        ]);

        $this->actingAs($this->admin());
        foreach ([
            'admin.server.audit' => [[], 'Audit Log'],
            'admin.server.security.index' => [['severity' => 'high', 'per_page' => 10], 'Website Security'],
            'admin.server.security.show' => [[$event], 'Website Security'],
        ] as $name => [$parameters, $activeTab]) {
            $response = $this->get(route($name, $parameters))->assertOk();
            $document = new \DOMDocument;
            @$document->loadHTML($response->getContent());
            $xpath = new \DOMXPath($document);
            $tabs = '//div[contains(concat(" ", normalize-space(@class), " "), " sm-mast-tabs ")]';
            $this->assertSame(2, (int) $xpath->evaluate('count('.$tabs.'//a)'));
            $this->assertSame($activeTab, $xpath->evaluate('normalize-space('.$tabs.'//a[@aria-current="page"])'));

            if ($name === 'admin.server.security.index') {
                $response->assertSee('Website security events')
                    ->assertSee('Administrator access granted')
                    ->assertDontSee('Administrator signed in</a>', false);
                $this->assertSame(10, $response->viewData('events')->perPage());
                $this->assertSame(1, $response->viewData('events')->total());
            }
            if ($name === 'admin.server.security.show') {
                $response->assertSee('Event details')->assertSee('Mark reviewed');
            }
        }
    }

    private function triggerCooldown(User $user): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), ['login' => $user->email, 'password' => 'invalid-password'])->assertOk();
        }
        $this->post(route('login.store'), ['login' => $user->email, 'password' => 'invalid-password'])
            ->assertStatus(429)->assertHeader('Retry-After', '120');
    }

    private function admin(): User
    {
        $user = User::factory()->create([
            'tfa_secret' => 'JBSWY3DPEHPK3PXP', 'dashboard_email_opt_in' => true,
        ]);
        $user->groups()->create(['slug' => 'admin']);

        return $user;
    }
}
