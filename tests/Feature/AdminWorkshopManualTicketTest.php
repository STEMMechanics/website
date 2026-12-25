<?php

namespace Tests\Feature;

use App\Jobs\SendEmail;
use App\Mail\TicketOrderConfirmation;
use App\Models\Invoice;
use App\Models\Location;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Workshop;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminWorkshopManualTicketTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    public function test_admin_can_create_free_ticket_from_workshop_ticket_screen(): void
    {
        Queue::fake();

        $admin = $this->createAdminUser();
        $user = User::factory()->create([
            'email' => 'holder@example.com',
        ]);
        $workshop = $this->createTicketWorkshop([
            'price' => '$45.00',
            'ticket_group_slug' => 'ticket-holders',
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.workshop.tickets.store', $workshop), [
                'manual_ticket_type' => 'free',
                'firstname' => 'Free',
                'surname' => 'Holder',
                'email' => 'holder@example.com',
                'phone' => '0400 111 222',
            ]);

        $response->assertRedirect(route('admin.workshop.tickets', $workshop));
        $response->assertSessionHas('message-title', 'Ticket created');

        $ticket = Ticket::query()->where('workshop_id', $workshop->id)->firstOrFail();

        $this->assertSame(Ticket::STATUS_PAID, (int) $ticket->status);
        $this->assertSame((string) $user->id, (string) $ticket->user_id);
        $this->assertNull($ticket->invoice_id);
        $this->assertNotSame('', trim((string) $ticket->reference_code));
        Queue::assertPushed(SendEmail::class, function (SendEmail $job): bool {
            return $job->to === 'holder@example.com'
                && $job->mailable instanceof TicketOrderConfirmation
                && $job->mailable->paymentMethodLabel === 'Free'
                && $job->mailable->ticketAttachmentCount === 1
                && $job->mailable->hasInvoiceAttachment === false;
        });
        $this->assertDatabaseHas('user_groups', [
            'user_id' => $user->id,
            'slug' => 'ticket-holders',
        ]);
    }

    public function test_admin_can_create_free_ticket_without_linked_user_account(): void
    {
        Queue::fake();

        $admin = $this->createAdminUser();
        $workshop = $this->createTicketWorkshop([
            'price' => '$45.00',
            'ticket_group_slug' => 'ticket-holders',
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.workshop.tickets.store', $workshop), [
                'manual_ticket_type' => 'free',
                'firstname' => 'Guest',
                'surname' => 'Holder',
                'email' => 'guest@example.com',
                'phone' => '0400 777 888',
            ]);

        $response->assertRedirect(route('admin.workshop.tickets', $workshop));
        $response->assertSessionHas('message-title', 'Ticket created');

        $ticket = Ticket::query()->where('workshop_id', $workshop->id)->firstOrFail();

        $this->assertSame(Ticket::STATUS_PAID, (int) $ticket->status);
        $this->assertNull($ticket->user_id);
        $this->assertNull($ticket->invoice_id);
        Queue::assertPushed(SendEmail::class, function (SendEmail $job): bool {
            return $job->to === 'guest@example.com'
                && $job->mailable instanceof TicketOrderConfirmation
                && $job->mailable->paymentMethodLabel === 'Free';
        });
        $this->assertDatabaseMissing('user_groups', [
            'slug' => 'ticket-holders',
        ]);
    }

    public function test_admin_workshop_ticket_screen_shows_create_ticket_modal_trigger_and_email_option(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createTicketWorkshop();

        $response = $this->actingAs($admin)->get(route('admin.workshop.tickets', $workshop));

        $response->assertOk();
        $response->assertDontSee('@js(', false);
        $response->assertSee('x-on:open-create-workshop-ticket.window="openCreateTicket()"', false);
        $response->assertSee('Email ticket to this email address');
        $response->assertSee('<dialog id="workshop-create-ticket-dialog"', false);
        $response->assertSee('aria-labelledby="workshop-create-ticket-title"', false);
        $response->assertSee('x-on:close="onCreateTicketClosed()"', false);
        $response->assertSee('id="manual-ticket-email"', false);
        $response->assertSee('role="combobox"', false);
        $response->assertDontSee('Free tickets are created as active tickets with no invoice.');
        $response->assertSee('Email customer about this cancellation');

        foreach (['edit', 'allocation.edit', 'run-sheet', 'attendance'] as $section) {
            $response->assertSee('href="'.route('admin.workshop.'.$section, $workshop).'"', false);
        }
        foreach (['files', 'photos'] as $section) {
            $response->assertSee('href="'.route('admin.workshop.media', ['workshop' => $workshop, 'section' => $section]).'"', false);
        }
    }

    public function test_admin_workshop_ticket_screen_links_invoiced_tickets_to_the_invoice_edit_page(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createTicketWorkshop();
        $invoice = Invoice::factory()->create([
            'status' => Invoice::STATUS_ISSUED,
        ]);

        Ticket::factory()->create([
            'workshop_id' => $workshop->id,
            'status' => Ticket::STATUS_PAID,
            'invoice_id' => $invoice->id,
            'phone' => '0400 123 456',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.workshop.tickets', $workshop));

        $response->assertOk();
        $response->assertSee(route('admin.invoice.edit', $invoice), false);
        $response->assertSee($invoice->invoice_number);
        $response->assertSee('0400 123 456');
    }

    public function test_admin_workshop_ticket_screen_marks_early_bird_tickets(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createTicketWorkshop();

        Ticket::factory()->create([
            'workshop_id' => $workshop->id,
            'status' => Ticket::STATUS_PAID,
            'is_early_bird' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.workshop.tickets', $workshop));

        $response->assertOk();
        $response->assertSee('data-early-bird-badge="true"', false);
        $response->assertSee('Early Bird', false);
    }

    public function test_admin_workshop_ticket_screen_shows_both_standard_and_discounted_prices_when_early_bird_is_active(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createTicketWorkshop([
            'price' => '$25.00',
            'early_bird_price' => '20.00',
            'early_bird_ticket_limit' => 5,
            'early_bird_ends_at' => now()->addDay(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.workshop.tickets', $workshop));

        $response->assertOk();
        $response->assertSee('$25.00', false);
        $response->assertSee('$20.00', false);
        $response->assertDontSee('Save $5.00 with earlybird pricing', false);
    }

    public function test_admin_workshop_ticket_screen_keeps_showing_discount_price_after_early_bird_sells_out(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createTicketWorkshop([
            'price' => '$25.00',
            'early_bird_price' => '20.00',
            'early_bird_ticket_limit' => 1,
            'early_bird_ends_at' => now()->addDay(),
        ]);

        Ticket::factory()->create([
            'workshop_id' => $workshop->id,
            'status' => Ticket::STATUS_PAID,
            'is_early_bird' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.workshop.tickets', $workshop));

        $response->assertOk();
        $response->assertSee('$25.00', false);
        $response->assertSee('$20.00', false);
        $response->assertDontSee('Save $5.00 with earlybird pricing', false);
    }

    public function test_admin_can_create_reserved_ticket_with_invoice_from_workshop_ticket_screen(): void
    {
        $admin = $this->createAdminUser();
        $user = User::factory()->create([
            'email' => 'reserve@example.com',
        ]);
        $workshop = $this->createTicketWorkshop([
            'price' => '$30.00',
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.workshop.tickets.store', $workshop), [
                'manual_ticket_type' => 'reserve',
                'firstname' => 'Reserve',
                'surname' => 'Holder',
                'email' => 'reserve@example.com',
                'phone' => '0400 222 333',
                'email_ticket' => '0',
            ]);

        $response->assertRedirect(route('admin.workshop.tickets', $workshop));

        $ticket = Ticket::query()
            ->with(['invoice.lines'])
            ->where('workshop_id', $workshop->id)
            ->firstOrFail();

        $this->assertSame(Ticket::STATUS_PENDING_DOOR, (int) $ticket->status);
        $this->assertSame((string) $user->id, (string) $ticket->user_id);
        $this->assertNotNull($ticket->invoice_id);
        $this->assertNotNull($ticket->invoice_line_id);
        $this->assertSame('issued', (string) $ticket->invoice?->status);
        $this->assertSame((string) $ticket->invoice_line_id, (string) $ticket->invoice?->lines->first()?->id);
    }

    public function test_admin_cannot_create_manual_ticket_when_workshop_is_full(): void
    {
        Queue::fake();

        $admin = $this->createAdminUser();
        $workshop = $this->createTicketWorkshop([
            'max_tickets' => 1,
            'price' => '$20.00',
        ]);

        Ticket::factory()->create([
            'workshop_id' => $workshop->id,
            'status' => Ticket::STATUS_PAID,
        ]);

        $response = $this->actingAs($admin)
            ->from(route('admin.workshop.tickets', $workshop))
            ->post(route('admin.workshop.tickets.store', $workshop), [
                'manual_ticket_type' => 'free',
                'firstname' => 'Late',
                'surname' => 'Registrant',
                'email' => 'late@example.com',
                'phone' => '0400 333 444',
                'email_ticket' => '0',
            ]);

        $response->assertRedirect(route('admin.workshop.tickets', $workshop));
        $response->assertSessionHasErrors('manual_ticket_type');
        $this->assertSame(1, Ticket::query()->where('workshop_id', $workshop->id)->count());
        Queue::assertNotPushed(SendEmail::class);
    }

    public function test_admin_can_create_manual_ticket_without_email_when_checkbox_is_disabled(): void
    {
        Queue::fake();

        $admin = $this->createAdminUser();
        $user = User::factory()->create([
            'email' => 'no-email@example.com',
        ]);
        $workshop = $this->createTicketWorkshop();

        $response = $this->actingAs($admin)
            ->post(route('admin.workshop.tickets.store', $workshop), [
                'manual_ticket_type' => 'free',
                'firstname' => 'No',
                'surname' => 'Email',
                'email' => 'no-email@example.com',
                'phone' => '0400 444 555',
                'email_ticket' => '0',
            ]);

        $response->assertRedirect(route('admin.workshop.tickets', $workshop));
        $this->assertDatabaseHas('tickets', [
            'workshop_id' => $workshop->id,
            'user_id' => $user->id,
            'email' => 'no-email@example.com',
        ]);
        Queue::assertNotPushed(SendEmail::class);
    }

    public function test_admin_can_look_up_attendee_details_by_email_prefix(): void
    {
        // Explicitly keep fixture accounts outside the searched email prefix.
        $workshop = $this->createTicketWorkshop(ownerEmail: 'workshop-owner@example.test');
        $admin = $this->createAdminUser(email: 'admin@example.test');
        $customer = User::factory()->create([
            'email' => 'casey@example.test',
            'firstname' => 'Casey',
            'surname' => 'Taylor',
            'phone' => '0400 000 123',
        ]);
        User::factory()->create(['email' => 'caseydisabled@example.test', 'anonymized_at' => now()]);
        User::factory()->create(['email' => 'othercasey@example.test']);

        $options = route('admin.workshop.tickets.attendee-options', $workshop);
        $this->actingAs($admin)->getJson($options.'?search=CAS')
            ->assertOk()
            ->assertExactJson(['users' => [[
                'id' => (string) $customer->id,
                'email' => 'casey@example.test',
                'firstname' => 'Casey',
                'surname' => 'Taylor',
                'phone' => '0400 000 123',
            ]]]);

        $this->getJson($options.'?search=ca')->assertOk()->assertExactJson(['users' => []]);
        $this->getJson($options.'?search=cas%25')->assertOk()->assertExactJson(['users' => []]);
    }

    public function test_attendee_lookup_is_not_available_to_regular_customers(): void
    {
        $workshop = $this->createTicketWorkshop();
        $this->actingAs(User::factory()->create())
            ->getJson(route('admin.workshop.tickets.attendee-options', [$workshop, 'search' => 'cas']))
            ->assertForbidden();
    }

    private function createAdminUser(?string $email = null): User
    {
        $admin = User::factory()->create($email === null ? [] : ['email' => $email]);
        UserGroup::query()->create([
            'user_id' => $admin->id,
            'slug' => 'admin',
        ]);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createTicketWorkshop(array $overrides = [], ?string $ownerEmail = null): Workshop
    {
        $owner = User::factory()->create($ownerEmail === null ? [] : ['email' => $ownerEmail]);
        $location = Location::factory()->create();
        $heroName = 'hero-'.Str::lower(Str::random(8)).'.png';

        \App\Models\Media::query()->create([
            'name' => $heroName,
            'title' => 'Hero',
            'hash' => str_repeat('c', 64),
            'mime_type' => 'image/png',
            'size' => 1024,
            'user_id' => $owner->id,
        ]);

        return Workshop::query()->create(array_merge([
            'title' => 'Manual Ticket Workshop',
            'content' => '<p>Workshop content</p>',
            'starts_at' => now()->addDays(5),
            'ends_at' => now()->addDays(5)->addHours(2),
            'publish_at' => now()->subDay(),
            'closes_at' => now()->addDays(4),
            'status' => 'open',
            'registration' => 'tickets',
            'location_id' => $location->id,
            'user_id' => $owner->id,
            'hero_media_name' => $heroName,
            'price' => '$25.00',
            'max_tickets' => 10,
            'ticket_group_slug' => null,
        ], $overrides));
    }
}
