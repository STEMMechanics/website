<?php

namespace Tests\Feature;

use App\Jobs\SendEmail;
use App\Mail\WebsiteReleaseUpdated;
use App\Models\SiteOption;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\OnlineVisitors;
use App\Services\WebsiteReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebsiteReleaseUpdateTest extends TestCase
{
    use RefreshDatabase;

    private const VERSION = '1.4.5';

    private const COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function allowUpdates(?int $visitors = 0): void
    {
        SiteOption::query()->updateOrCreate(['name' => WebsiteReleaseService::OPTION], ['value' => '1']);
        $this->mock(OnlineVisitors::class)->shouldReceive('count')->andReturn($visitors);
        config(['app.commit' => str_repeat('b', 40)]);
    }

    private const NOTES = "## Changes\n\n- Updated dependency to **11.26.40**.";

    private function fakeRelease(array $changes = [], ?array $ref = null): void
    {
        $release = Http::response(array_replace([
            'draft' => false,
            'prerelease' => false,
            'published_at' => '2026-12-29T00:00:00Z',
            'tag_name' => self::VERSION,
            'target_commitish' => self::COMMIT,
            'author' => ['login' => 'github-actions[bot]'],
            'html_url' => WebsiteReleaseService::RELEASE_URL.self::VERSION,
            'body' => self::NOTES,
        ], $changes));
        Http::fake([
            WebsiteReleaseService::API.'/releases/latest' => $release,
            WebsiteReleaseService::API.'/releases/tags/'.self::VERSION => $release,
            WebsiteReleaseService::API.'/git/ref/tags/'.self::VERSION => Http::response($ref ?? [
                'ref' => 'refs/tags/'.self::VERSION,
                'object' => ['type' => 'commit', 'sha' => self::COMMIT],
            ]),
        ]);
        Http::preventStrayRequests();
    }

    public function test_default_disabled_does_not_request_release_or_start_a_process(): void
    {
        Http::fake();
        Process::fake();
        $this->assertSame('0', SiteOption::defaultValue(WebsiteReleaseService::OPTION));
        $this->artisan('website:release-update')->assertSuccessful();
        Http::assertNothingSent();
        Process::assertNothingRan();
    }

    public function test_active_visitors_defer_updates(): void
    {
        $this->allowUpdates(1);
        Http::fake();
        Process::fake();
        $this->artisan('website:release-update')->assertSuccessful();
        Http::assertNothingSent();
        Process::assertNothingRan();
    }

    public function test_visitor_count_unavailable_defers_updates(): void
    {
        $this->allowUpdates(null);
        Http::fake();
        Process::fake();
        $this->artisan('website:release-update')->assertSuccessful();
        Http::assertNothingSent();
        Process::assertNothingRan();
    }

    public function test_fetches_published_release_and_passes_only_pinned_arguments(): void
    {
        $this->allowUpdates();
        $this->fakeRelease();
        Process::fake();
        Queue::fake();
        $this->artisan('website:release-update')->assertSuccessful();
        Process::assertRan([(string) config('services.deploy.script_path'), '--auto-release', self::VERSION, self::COMMIT]);
        Queue::assertNothingPushed(); // The fresh post-deploy command sends mail, not the old app.
    }

    public function test_unchanged_commit_skips_the_deployment(): void
    {
        $this->allowUpdates();
        config(['app.commit' => self::COMMIT]);
        $this->fakeRelease();
        Process::fake();
        $this->artisan('website:release-update')->assertSuccessful();
        Process::assertNothingRan();
    }

    public function test_no_published_release_is_a_noop(): void
    {
        $this->allowUpdates();
        Http::fake([WebsiteReleaseService::API.'/releases/latest' => Http::response([], 404)]);
        Process::fake();
        $this->artisan('website:release-update')->assertSuccessful();
        Process::assertNothingRan();
    }

    public function test_prerelease_is_rejected(): void
    {
        $this->allowUpdates();
        $this->fakeRelease(['prerelease' => true]);
        Process::fake();
        $this->artisan('website:release-update')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_malformed_version_or_release_link_is_rejected(): void
    {
        $this->allowUpdates();
        $this->fakeRelease(['tag_name' => '1.4.5; touch /tmp/injected']);
        Process::fake();
        $this->artisan('website:release-update')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_deployment_failure_reports_failure_without_notifying(): void
    {
        $this->allowUpdates();
        $this->fakeRelease();
        Process::fake(['*' => Process::result(exitCode: 1)]);
        Queue::fake();
        $this->artisan('website:release-update')->assertFailed();
        Queue::assertNothingPushed();
    }

    public function test_mismatched_tag_ref_is_rejected(): void
    {
        $this->allowUpdates();
        $this->fakeRelease(ref: [
            'ref' => 'refs/tags/1.4.3',
            'object' => ['type' => 'commit', 'sha' => self::COMMIT],
        ]);
        Process::fake();
        $this->artisan('website:release-update')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_moved_tag_is_rejected_even_if_it_resolves_to_another_valid_commit(): void
    {
        $this->allowUpdates();
        $this->fakeRelease(ref: [
            'ref' => 'refs/tags/'.self::VERSION,
            'object' => ['type' => 'commit', 'sha' => str_repeat('b', 40)],
        ]);
        Process::fake();
        $this->artisan('website:release-update')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_release_with_branch_target_is_not_eligible(): void
    {
        $this->allowUpdates();
        $this->fakeRelease(['target_commitish' => 'main']);
        Process::fake();
        $this->artisan('website:release-update')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_human_published_release_does_not_trigger_unattended_update(): void
    {
        $this->allowUpdates();
        $this->fakeRelease(['author' => ['login' => 'website-maintainer']]);
        Process::fake();
        $this->artisan('website:release-update')->assertFailed();
        Process::assertNothingRan();
    }

    public function test_release_email_goes_to_every_admin_once_and_contains_versions_and_notes(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        UserGroup::query()->create(['user_id' => $first->id, 'slug' => 'admin']);
        UserGroup::query()->create(['user_id' => $second->id, 'slug' => 'admin']);
        User::factory()->create();
        config(['app.version' => self::VERSION, 'app.commit' => self::COMMIT]);
        Queue::fake();
        $this->fakeRelease();
        $this->assertSame('', SiteOption::defaultValue(WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION));

        for ($i = 0; $i < 2; $i++) {
            $this->artisan('website:release-notify', ['from' => '1.4.4', 'to' => self::VERSION, 'commit' => self::COMMIT])
                ->assertSuccessful();
        }

        Queue::assertPushed(SendEmail::class, 2);
        foreach ([$first, $second] as $admin) {
            Queue::assertPushed(SendEmail::class, function (SendEmail $job) use ($admin): bool {
                return $job->to === strtolower($admin->email) && $job->mailable instanceof WebsiteReleaseUpdated
                    && $job->mailable->fromVersion === '1.4.4' && $job->mailable->toVersion === self::VERSION
                    && $job->mailable->releaseNotes === self::NOTES;
            });
        }
        $mail = new WebsiteReleaseUpdated('1.4.4', self::VERSION, self::NOTES);
        $mail->assertSeeInHtml('1.4.4')->assertSeeInHtml(self::VERSION)
            ->assertSeeInHtml(WebsiteReleaseService::RELEASE_URL.self::VERSION)
            ->assertSeeInHtml('Updated dependency to')
            ->assertSeeInHtml('>11.26.40</strong>', false)
            ->assertSeeInText('Updated dependency to');
    }

    public function test_configured_recipient_list_replaces_admins_and_deduplicates_addresses(): void
    {
        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        // Configured address does not need to belong to a site account.
        SiteOption::query()->create([
            'name' => WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION,
            'value' => "ADMIN@STEMMechanics.com.au, admin@stemmechanics.com.au\nrelease@example.test",
        ]);
        config(['app.version' => self::VERSION, 'app.commit' => self::COMMIT]);
        $this->fakeRelease();
        Queue::fake();

        $this->artisan('website:release-notify', ['from' => '1.4.4', 'to' => self::VERSION, 'commit' => self::COMMIT])->assertSuccessful();

        Queue::assertPushed(SendEmail::class, 2);
        foreach (['admin@stemmechanics.com.au', 'release@example.test'] as $address) {
            Queue::assertPushed(SendEmail::class, fn (SendEmail $job): bool => $job->to === $address
                && $job->mailable->releaseNotes === self::NOTES);
        }
        Http::assertSent(fn ($request): bool => $request->url() === WebsiteReleaseService::API.'/releases/tags/'.self::VERSION);
        Http::assertNotSent(fn ($request): bool => $request->url() === WebsiteReleaseService::API.'/releases/latest');
    }

    public function test_invalid_nonblank_override_does_not_fall_back_to_administrators(): void
    {
        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        SiteOption::query()->create(['name' => WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION, 'value' => 'invalid-address']);
        config(['app.version' => self::VERSION, 'app.commit' => self::COMMIT]);
        Http::fake();
        Queue::fake();
        $this->artisan('website:release-notify', ['from' => '1.4.4', 'to' => self::VERSION, 'commit' => self::COMMIT])->assertFailed();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_site_option_validates_address_list_and_allows_blank(): void
    {
        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        $option = SiteOption::query()->create(['name' => WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION, 'value' => '']);
        $this->actingAs($admin)->putJson(route('admin.site_option.update', $option), ['value' => 'admin@stemmechanics.com.au, invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('value');
        $this->putJson(route('admin.site_option.update', $option), ['value' => 'admin@stemmechanics.com.au'])->assertOk();
        $this->assertSame('admin@stemmechanics.com.au', $option->fresh()->value);
        $this->putJson(route('admin.site_option.update', $option), ['value' => ''])->assertOk();
        $this->assertSame([], WebsiteReleaseService::notificationAddresses($option->fresh()->value));
    }

    public function test_notes_failure_still_queues_email_with_canonical_link(): void
    {
        SiteOption::query()->create(['name' => WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION, 'value' => 'admin@stemmechanics.com.au']);
        config(['app.version' => self::VERSION, 'app.commit' => self::COMMIT]);
        Http::fake([WebsiteReleaseService::API.'/releases/tags/'.self::VERSION => Http::response([], 503)]);
        Http::preventStrayRequests();
        Queue::fake();
        $this->artisan('website:release-notify', ['from' => '1.4.4', 'to' => self::VERSION, 'commit' => self::COMMIT])->assertSuccessful();
        Queue::assertPushed(SendEmail::class, fn (SendEmail $job): bool => $job->to === 'admin@stemmechanics.com.au' && $job->mailable->releaseNotes === null);
        (new WebsiteReleaseUpdated('1.4.4', self::VERSION))->assertSeeInHtml(WebsiteReleaseService::RELEASE_URL.self::VERSION);
    }

    public function test_notes_from_other_commit_are_not_included(): void
    {
        SiteOption::query()->create(['name' => WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION, 'value' => 'admin@example.test']);
        config(['app.version' => self::VERSION, 'app.commit' => self::COMMIT]);
        $this->fakeRelease(['target_commitish' => str_repeat('b', 40)]);
        Queue::fake();
        $this->artisan('website:release-notify', ['from' => '1.4.4', 'to' => self::VERSION, 'commit' => self::COMMIT])->assertSuccessful();
        Queue::assertPushed(SendEmail::class, fn (SendEmail $job): bool => $job->mailable->releaseNotes === null);
    }

    public function test_release_notes_do_not_render_unsanitized_html_images_or_external_links(): void
    {
        $notes = "## Changes\n\n- Safe change\n\n<script>alert(1)</script>\n\n![image](https://example.test/tracking.png)\n\n[external](https://example.test/link)";
        (new WebsiteReleaseUpdated('1.4.4', self::VERSION, $notes))
            ->assertSeeInHtml('Safe change')
            ->assertDontSeeInHtml('<script', false)
            ->assertDontSeeInHtml('https://example.test/tracking.png')
            ->assertDontSeeInHtml('https://example.test/link')
            ->assertSeeInHtml(WebsiteReleaseService::RELEASE_URL.self::VERSION);
    }

    public function test_notification_requires_matching_installed_version_and_commit(): void
    {
        config(['app.version' => '1.4.4', 'app.commit' => self::COMMIT]);
        Queue::fake();
        $this->artisan('website:release-notify', ['from' => '1.4.3', 'to' => self::VERSION, 'commit' => self::COMMIT])
            ->assertFailed();
        Queue::assertNothingPushed();
    }
}
