<?php

namespace Tests\Feature;

use App\Models\SiteOption;
use App\Models\User;
use App\Support\SponsorshipVisibility;
use Database\Seeders\SponsorshipProjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SponsorshipVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_sponsorship_is_visible_by_default(): void
    {
        $this->seed(SponsorshipProjectSeeder::class);

        $this->get('/sponsor')->assertOk();
        $this->get('/sponsors')->assertOk();
        $this->get('/sponsorship')->assertRedirect(route('sponsor.index'));
        $this->get('/sponsorships')->assertRedirect(route('sponsors.index'));

        $this->get('/')
            ->assertOk()
            ->assertSee('href="'.route('sponsor.index').'"', false)
            ->assertSee('href="'.route('sponsors.index').'"', false)
            ->assertSee('href="'.route('sponsor.manage.request').'"', false);

        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertSee('<loc>'.route('sponsor.index').'</loc>', false)
            ->assertSee('<loc>'.route('sponsors.index').'</loc>', false);
    }

    public function test_hiding_sponsorship_blocks_public_pages_and_new_checkout_requests(): void
    {
        SiteOption::query()->create(['name' => SponsorshipVisibility::HIDE_PUBLIC_PAGES_OPTION, 'value' => '1']);

        foreach ([
            '/sponsor', '/sponsors', '/sponsorship', '/sponsorships', '/sponsor/bitcoin',
            '/sponsor/community-support', '/sponsor/coffee', '/sponsor/start', '/sponsor/details',
            '/sponsor/payment', '/sponsor/checkout', '/sponsor/invoice-request/sent',
            '/sponsor/invoice-request/test-token', '/sponsorship/assets/project/1',
        ] as $path) {
            $this->get($path)->assertNotFound();
        }

        foreach ([
            '/sponsor/community-support', '/sponsor/coffee', '/sponsor/details', '/sponsor/payment',
            '/sponsor/checkout', '/sponsor/invoice-request/test-token',
        ] as $path) {
            $this->post($path)->assertNotFound();
        }

        $this->get('/')
            ->assertOk()
            ->assertDontSeeText('Sponsorships')
            ->assertDontSee('href="'.route('sponsor.index').'"', false)
            ->assertDontSee('href="'.route('sponsors.index').'"', false)
            ->assertDontSee('href="'.route('sponsor.manage.request').'"', false);

        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertDontSee('<loc>'.route('sponsor.index').'</loc>', false)
            ->assertDontSee('<loc>'.route('sponsors.index').'</loc>', false)
            ->assertSee('<loc>'.route('workshop.index').'</loc>', false);
    }

    public function test_existing_sponsors_can_still_request_a_management_link(): void
    {
        SiteOption::query()->create(['name' => SponsorshipVisibility::HIDE_PUBLIC_PAGES_OPTION, 'value' => '1']);

        $this->get('/sponsor/manage')
            ->assertOk()
            ->assertSeeText('Manage My Sponsorship')
            ->assertSee('content="noindex, nofollow"', false);

        $this->post('/sponsor/manage', ['email' => 'existing-sponsor@example.com'])
            ->assertRedirect(route('sponsor.manage.request'))
            ->assertSessionHas('manage_link_requested', true);
    }

    public function test_admin_can_enable_and_restore_the_default_in_site_options(): void
    {
        $this->seed(SponsorshipProjectSeeder::class);

        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        $this->actingAs($admin);

        $this->get(route('admin.site_option.index', ['search' => SponsorshipVisibility::HIDE_PUBLIC_PAGES_OPTION]))
            ->assertOk()
            ->assertSeeText(SponsorshipVisibility::HIDE_PUBLIC_PAGES_OPTION);

        $option = SiteOption::query()->where('name', SponsorshipVisibility::HIDE_PUBLIC_PAGES_OPTION)->firstOrFail();
        $this->assertSame('0', $option->value);
        $this->putJson(route('admin.site_option.update', $option), ['value' => 'maybe'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');
        $this->putJson(route('admin.site_option.update', $option), ['value' => '1'])->assertOk();
        $this->get('/sponsor')->assertNotFound();

        $this->postJson(route('admin.site_option.reset-default', $option))->assertOk();
        $this->get('/sponsor')->assertOk();
    }
}
