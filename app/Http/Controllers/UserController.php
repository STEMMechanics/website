<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireFreshSecurityMfa;
use App\Models\Invoice;
use App\Models\Organisation;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\SecurityMonitor;
use App\Services\SiteListControls;
use App\Services\UserMergeService;
use App\Support\ListPageSize;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $accountState = $request->query('account_state', $request->boolean('show_ghost') ? 'all' : 'verified');
        $request->validate(['account_state' => ['nullable', Rule::in(['all', 'verified', 'ghost'])]]);
        $accountState = $accountState ?: 'all';
        $request->query->set('account_state', $accountState);
        $request->query->remove('show_ghost');
        $showGhostUsers = $accountState !== 'verified';
        $query = User::query();
        app(SiteListControls::class)->capturePresetCounts($query);
        if ($accountState === 'verified') {
            $query->whereNotNull('email_verified_at');
        }
        if ($accountState === 'ghost') {
            $query->whereNull('email_verified_at')->whereNull('anonymized_at');
        }

        if ($request->has('search')) {
            $search = trim((string) $request->search);
            if ($search !== '') {
                $query->where(function ($searchQuery) use ($search): void {
                    $searchQuery->where('firstname', 'like', '%'.$search.'%')
                        ->orWhere('surname', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%')
                        ->orWhereHas('organisations', fn ($query) => $query->where('name', 'like', '%'.$search.'%'));
                });
            }
        }

        $users = $query
            ->with([
                'groups' => function ($groupQuery): void {
                    $groupQuery->orderBy('slug');
                },
                'organisations' => function ($organisationQuery): void {
                    $organisationQuery->orderBy('name');
                },
                'primaryOrganisation',
            ])
            ->withCount('media')
            ->withSum('media', 'size')
            ->orderBy('created_at', 'desc')
            ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->paginate(ListPageSize::resolve(25))
            ->onEachSide(1);

        $users->getCollection()->transform(function (User $listedUser): User {
            $listedUser->setAttribute('account_credit_amount', $this->accountCreditForUser($listedUser));

            return $listedUser;
        });

        return view('admin.user.index', [
            'users' => $users,
            'showGhostUsers' => $showGhostUsers,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('admin.user.create', [
            'groupSuggestions' => $this->groupSuggestions(),
            'organisationSuggestions' => Organisation::query()->orderBy('name')->pluck('name')->all(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'firstname' => ['required', 'string', 'max:120'],
            'surname' => ['nullable', 'string', 'max:120'],
            'organisation_name' => 'nullable|string|max:255',
            'email' => ['nullable', 'email', 'max:255', 'unique:users,email'],
            'phone' => '',
            'subscribed' => 'nullable',
            'groups' => 'nullable|string|max:2000',
            'account_terms_days' => ['nullable', 'integer', Rule::in(User::ACCOUNT_TERMS_OPTIONS)],
            'use_organisation_billing_address' => ['nullable', 'boolean'],
            'use_organisation_shipping_address' => ['nullable', 'boolean'],
            'use_organisation_account_terms' => ['nullable', 'boolean'],

            'shipping_address' => 'required_with:shipping_city,shipping_postcode,shipping_country,shipping_state',
            'shipping_address2' => 'nullable|string|max:255',
            'shipping_city' => 'required_with:shipping_address,shipping_postcode,shipping_country,shipping_state',
            'shipping_postcode' => 'required_with:shipping_address,shipping_city,shipping_country,shipping_state',
            'shipping_country' => 'required_with:shipping_address,shipping_city,shipping_postcode,shipping_state',
            'shipping_state' => 'required_with:shipping_address,shipping_city,shipping_postcode,shipping_country',

            'billing_address' => 'required_with:billing_city,billing_postcode,billing_country,billing_state',
            'billing_address2' => 'nullable|string|max:255',
            'billing_city' => 'required_with:billing_address,billing_postcode,billing_country,billing_state',
            'billing_postcode' => 'required_with:billing_address,billing_city,billing_country,billing_state',
            'billing_country' => 'required_with:billing_address,billing_city,billing_postcode,billing_state',
            'billing_state' => 'required_with:billing_address,billing_city,billing_postcode,billing_country',
        ], [
            'firstname.required' => __('validation.custom_messages.firstname_required'),
            'surname.required' => __('validation.custom_messages.surname_required'),
            'email.required' => __('validation.custom_messages.email_required'),
            'email.email' => __('validation.custom_messages.email_invalid'),
            'phone.required' => __('validation.custom_messages.phone_required'),

            'shipping_address.required' => __('validation.custom_messages.shipping_address_required'),
            'shipping_city.required' => __('validation.custom_messages.shipping_city_required'),
            'shipping_postcode.required' => __('validation.custom_messages.shipping_postcode_required'),
            'shipping_country.required' => __('validation.custom_messages.shipping_country_required'),
            'shipping_state.required' => __('validation.custom_messages.shipping_state_required'),

            'billing_address.required' => __('validation.custom_messages.billing_address_required'),
            'billing_city.required' => __('validation.custom_messages.billing_city_required'),
            'billing_postcode.required' => __('validation.custom_messages.billing_postcode_required'),
            'billing_country.required' => __('validation.custom_messages.billing_country_required'),
            'billing_state.required' => __('validation.custom_messages.billing_state_required'),
        ]);

        $isAdminGrant = in_array('admin', $this->parseGroupSlugs((string) ($validated['groups'] ?? '')), true);
        if ($isAdminGrant && ($challenge = RequireFreshSecurityMfa::challenge($request, route('admin.user.create', absolute: false))) !== null) {
            return $challenge;
        }

        $payload = $this->userPayloadFromValidated($validated);
        $email = trim((string) ($payload['email'] ?? ''));
        $payload['email_verified_at'] = $email !== '' ? now() : null;
        $payload['subscribed'] = ($request->input('subscribed') === 'on');

        $user = User::create($payload);
        $user->syncPrimaryOrganisationByName((string) ($validated['organisation_name'] ?? ''));
        $this->syncGroups($user, (string) ($validated['groups'] ?? ''));

        if ($isAdminGrant) {
            app(SecurityMonitor::class)->record($request, 'admin_granted', 'allowed', 'high', $user);
        }

        session()->flash('message', 'User has been created');
        session()->flash('message-title', 'User created');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.user.index');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(User $user)
    {
        $accountCredit = $this->accountCreditForUser($user);
        $refundPayment = $this->refundPaymentForUser($user);
        $refundPaymentAvailableAmount = $refundPayment ? $this->refundAvailableAmountForPayment($refundPayment) : 0.0;

        return view('admin.user.edit', [
            'user' => $user->load(['groups', 'organisations', 'primaryOrganisation'])->loadCount('requestedWorkshops'),
            'availableOrganisations' => Organisation::query()->with('parent')->withCount('children')->orderBy('name')->get(),
            'accountCredit' => $accountCredit,
            'cardRefundableCredit' => $this->cardRefundableCreditForUser($user),
            'refundPayment' => $refundPayment,
            'refundPaymentAvailableAmount' => $refundPaymentAvailableAmount,
            'groupSuggestions' => $this->groupSuggestions(),
        ]);
    }

    public function payments(User $user)
    {
        $user->load('groups');

        $payments = Payment::query()->withoutIgnoredSquarePayments()
            ->where('user_id', $user->id)
            ->whereNull('refund_of_payment_id')
            ->where('kind', Payment::KIND_PAYMENT)
            ->with([
                'refunds',
                'refunds.allocations.invoice.tickets',
                'refunds.allocations.taxAdjustment.invoice.tickets',
                'allocations.invoice.tickets',
                'allocations.invoice.storeOrders',
                'allocations.taxAdjustment.invoice.tickets',
                'allocations.taxAdjustment.invoice.storeOrders',
            ])
            ->withSum('allocations as allocated_amount_sum', 'allocated_amount')
            ->withSum('refunds as refunded_amount_sum', 'total_amount')
            ->orderByDesc('received_on')
            ->orderByDesc('created_at')
            ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->paginate(ListPageSize::resolve(25))
            ->onEachSide(1);

        $payments->getCollection()->transform(function (Payment $payment): Payment {
            return $this->enrichPaymentForLedger($payment);
        });

        return view('admin.user.payments', [
            'user' => $user,
            'payments' => $payments,
            'accountCredit' => $accountCredit = $this->accountCreditForUser($user),
            'cardRefundableCredit' => $cardRefundableCredit = $this->cardRefundableCreditForUser($user),
            'manualCredit' => max(0, round($accountCredit - $cardRefundableCredit, 2)),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'firstname' => ['required', 'string', 'max:120'],
            'surname' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'phone' => '',
            'subscribed' => 'nullable',
            'groups' => 'nullable|string|max:2000',
            'account_terms_days' => ['nullable', 'integer', Rule::in(User::ACCOUNT_TERMS_OPTIONS)],
            'use_organisation_billing_address' => ['nullable', 'boolean'],
            'use_organisation_shipping_address' => ['nullable', 'boolean'],
            'use_organisation_account_terms' => ['nullable', 'boolean'],
            'organisation_access_submitted' => ['nullable', 'boolean'],
            'organisation_ids' => ['nullable', 'array', 'max:100'],
            'organisation_ids.*' => ['required', 'uuid', 'distinct', 'exists:organisations,id'],
            'primary_organisation_id' => ['nullable', 'uuid', 'exists:organisations,id'],
            'organisation_manager_ids' => ['nullable', 'array'],
            'organisation_manager_ids.*' => ['required', 'uuid', 'distinct', 'exists:organisations,id'],

            'shipping_address' => 'required_with:shipping_city,shipping_postcode,shipping_country,shipping_state',
            'shipping_address2' => 'nullable|string|max:255',
            'shipping_city' => 'required_with:shipping_address,shipping_postcode,shipping_country,shipping_state',
            'shipping_postcode' => 'required_with:shipping_address,shipping_city,shipping_country,shipping_state',
            'shipping_country' => 'required_with:shipping_address,shipping_city,shipping_postcode,shipping_state',
            'shipping_state' => 'required_with:shipping_address,shipping_city,shipping_postcode,shipping_country',

            'billing_address' => 'required_with:billing_city,billing_postcode,billing_country,billing_state',
            'billing_address2' => 'nullable|string|max:255',
            'billing_city' => 'required_with:billing_address,billing_postcode,billing_country,billing_state',
            'billing_postcode' => 'required_with:billing_address,billing_city,billing_country,billing_state',
            'billing_country' => 'required_with:billing_address,billing_city,billing_postcode,billing_state',
            'billing_state' => 'required_with:billing_address,billing_city,billing_postcode,billing_country',
        ], [
            'firstname.required' => __('validation.custom_messages.firstname_required'),
            'surname.required' => __('validation.custom_messages.surname_required'),
            'email.required' => __('validation.custom_messages.email_required'),
            'email.email' => __('validation.custom_messages.email_invalid'),
            'phone.required' => __('validation.custom_messages.phone_required'),

            'shipping_address.required' => __('validation.custom_messages.shipping_address_required'),
            'shipping_city.required' => __('validation.custom_messages.shipping_city_required'),
            'shipping_postcode.required' => __('validation.custom_messages.shipping_postcode_required'),
            'shipping_country.required' => __('validation.custom_messages.shipping_country_required'),
            'shipping_state.required' => __('validation.custom_messages.shipping_state_required'),

            'billing_address.required' => __('validation.custom_messages.billing_address_required'),
            'billing_city.required' => __('validation.custom_messages.billing_city_required'),
            'billing_postcode.required' => __('validation.custom_messages.billing_postcode_required'),
            'billing_country.required' => __('validation.custom_messages.billing_country_required'),
            'billing_state.required' => __('validation.custom_messages.billing_state_required'),
        ]);

        $wasAdmin = $user->isAdmin();
        $willBeAdmin = in_array('admin', $this->parseGroupSlugs((string) ($validated['groups'] ?? '')), true);
        if ($wasAdmin !== $willBeAdmin && ($challenge = RequireFreshSecurityMfa::challenge($request, route('admin.user.edit', $user, absolute: false))) !== null) {
            return $challenge;
        }

        $payload = $this->userPayloadFromValidated($validated);
        if ((bool) ($payload['use_organisation_billing_address'] ?? false)) {
            foreach (['billing_address', 'billing_address2', 'billing_city', 'billing_postcode', 'billing_country', 'billing_state'] as $field) {
                $payload[$field] = (string) ($user->{$field} ?? '');
            }
        }
        if ((bool) ($payload['use_organisation_shipping_address'] ?? false)) {
            foreach (['shipping_address', 'shipping_address2', 'shipping_city', 'shipping_postcode', 'shipping_country', 'shipping_state'] as $field) {
                $payload[$field] = (string) ($user->{$field} ?? '');
            }
        }
        $email = trim((string) ($payload['email'] ?? ''));
        $payload['email_verified_at'] = $email !== '' ? now() : null;
        $payload['subscribed'] = ($request->input('subscribed') === 'on');

        if ($user->isAdmin()) {
            $payload['dashboard_email_opt_in'] = $request->boolean('dashboard_email_opt_in');
        }
        if ($request->boolean('organisation_access_submitted')) {
            $organisationIds = array_values(array_map('strval', $validated['organisation_ids'] ?? []));
            $managerIds = array_values(array_map('strval', $validated['organisation_manager_ids'] ?? []));
            $primaryOrganisationId = filled($validated['primary_organisation_id'] ?? null)
                ? (string) $validated['primary_organisation_id']
                : null;
        } else {
            $organisationIds = $user->organisations()->pluck('organisations.id')->map(fn ($id): string => (string) $id)->all();
            $managerIds = $user->organisations()->wherePivot('role', 'contact')->pluck('organisations.id')->map(fn ($id): string => (string) $id)->all();
            $primaryOrganisationId = $user->primary_organisation_id !== null ? (string) $user->primary_organisation_id : null;
        }

        if (array_diff($managerIds, $organisationIds) !== []) {
            throw ValidationException::withMessages([
                'organisation_manager_ids' => 'Manager access can only be assigned to linked organisations.',
            ]);
        }
        if ($primaryOrganisationId !== null && ! in_array($primaryOrganisationId, $organisationIds, true)) {
            throw ValidationException::withMessages([
                'primary_organisation_id' => 'Choose a primary organisation that is linked to this user.',
            ]);
        }

        $primaryOrganisationChanged = (string) ($user->primary_organisation_id ?? '') !== (string) ($primaryOrganisationId ?? '');
        if ($primaryOrganisationChanged) {
            $payload['use_organisation_billing_address'] = false;
            $payload['use_organisation_shipping_address'] = false;
        }

        DB::transaction(function () use ($user, $payload, $validated, $organisationIds, $managerIds, $primaryOrganisationId): void {
            $this->syncOrganisationAccess($user, $organisationIds, $managerIds);
            $user->update($payload);
            $user->updateQuietly(['primary_organisation_id' => $primaryOrganisationId]);
            $this->syncGroups($user, (string) ($validated['groups'] ?? ''));
        });

        if ($wasAdmin !== $willBeAdmin) {
            app(SecurityMonitor::class)->record($request, $willBeAdmin ? 'admin_granted' : 'admin_removed', 'allowed', 'high', $user);
        }

        session()->flash('message', 'User details have been updated');
        session()->flash('message-title', 'Details updated');
        session()->flash('message-type', 'success');

        return redirect()->back();
    }

    /**
     * Synchronize the organisation memberships and manager roles shown on the admin user profile.
     *
     * @param  array<int, string>  $organisationIds
     * @param  array<int, string>  $managerIds
     */
    private function syncOrganisationAccess(User $user, array $organisationIds, array $managerIds): void
    {
        $organisationIds = array_values(array_unique(array_map('strval', $organisationIds)));
        $managerIds = array_values(array_unique(array_map('strval', $managerIds)));
        sort($organisationIds);
        sort($managerIds);

        if (array_diff($managerIds, $organisationIds) !== []) {
            throw ValidationException::withMessages([
                'organisation_manager_ids' => 'Manager access can only be assigned to linked organisations.',
            ]);
        }

        $currentMemberships = DB::table('organisation_user')
            ->where('user_id', $user->id)
            ->orderBy('organisation_id')
            ->lockForUpdate()
            ->get(['organisation_id', 'role']);
        $affectedOrganisationIds = collect($currentMemberships)
            ->pluck('organisation_id')
            ->map(fn ($id): string => (string) $id)
            ->merge($organisationIds)
            ->unique()
            ->values();
        $membershipRows = $affectedOrganisationIds->isEmpty()
            ? collect()
            : DB::table('organisation_user')
                ->whereIn('organisation_id', $affectedOrganisationIds)
                ->orderBy('organisation_id')
                ->orderBy('user_id')
                ->lockForUpdate()
                ->get(['organisation_id', 'user_id', 'role']);

        foreach ($currentMemberships as $membership) {
            $organisationId = (string) $membership->organisation_id;
            $willRemainManager = in_array($organisationId, $organisationIds, true)
                && in_array($organisationId, $managerIds, true);
            if ($membership->role !== 'contact' || $willRemainManager) {
                continue;
            }

            $hasAnotherManager = $membershipRows->contains(fn ($row): bool => (string) $row->organisation_id === $organisationId
                && (string) $row->user_id !== (string) $user->id
                && $row->role === 'contact'
            );
            if (! $hasAnotherManager) {
                throw ValidationException::withMessages([
                    'organisation_manager_ids' => 'Keep at least one manager for each linked organisation.',
                ]);
            }
        }

        $syncData = [];
        foreach ($organisationIds as $organisationId) {
            $syncData[$organisationId] = [
                'role' => in_array($organisationId, $managerIds, true) ? 'contact' : 'member',
            ];
        }
        $user->organisations()->sync($syncData);
    }

    public function merge(Request $request, User $user, UserMergeService $mergeService)
    {
        $validated = $request->validate([
            'target_user_id' => [
                'required',
                'uuid',
                Rule::exists('users', 'id'),
                Rule::notIn([(string) $user->id]),
            ],
            'confirm_merge' => ['accepted'],
        ]);

        if ((string) auth()->id() === (string) $user->id) {
            throw ValidationException::withMessages([
                'target_user_id' => 'You cannot merge the account you are currently logged in with.',
            ]);
        }

        if ($user->isAnonymized()) {
            throw ValidationException::withMessages([
                'target_user_id' => 'An anonymized account cannot be used as the source of a merge.',
            ]);
        }

        $destination = User::query()->findOrFail($validated['target_user_id']);
        if ($destination->isAnonymized()) {
            throw ValidationException::withMessages([
                'target_user_id' => 'The surviving account cannot be anonymized.',
            ]);
        }

        $movesAdminAccess = $user->isAdmin();
        $grantsAdminAccess = $movesAdminAccess && ! $destination->isAdmin();
        if ($movesAdminAccess && ($challenge = RequireFreshSecurityMfa::challenge($request, route('admin.user.edit', $user, absolute: false))) !== null) {
            return $challenge;
        }

        $sourceLabel = $user->getName();
        $mergeService->merge($user, $destination);
        if ($grantsAdminAccess) {
            app(SecurityMonitor::class)->record($request, 'admin_granted', 'allowed', 'high', $destination);
        }

        return redirect()->route('admin.user.edit', $destination)
            ->with('message', $sourceLabel.' has been merged into this account.')
            ->with('message-title', 'Users merged')
            ->with('message-type', 'success');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, User $user)
    {
        if ($user->id === '1') {
            return $this->respondDeleteBlocked(
                $request,
                'You cannot delete the main admin user.'
            );
        }

        $blockingCounts = [
            'workshops' => (int) DB::table('workshops')->where('user_id', (string) $user->id)->count(),
            'posts' => (int) DB::table('posts')->where('user_id', (string) $user->id)->count(),
        ];

        $blocking = collect($blockingCounts)
            ->filter(fn (int $count) => $count > 0)
            ->map(fn (int $count, string $label) => $count.' '.$label)
            ->values()
            ->all();

        if ($blocking !== []) {
            return $this->respondDeleteBlocked(
                $request,
                'User cannot be deleted because they own: '.implode(', ', $blocking).'. Reassign or remove those records first.'
            );
        }

        $user->delete();

        session()->flash('message', 'User has been deleted');
        session()->flash('message-title', 'User deleted');
        session()->flash('message-type', 'success');

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'redirect' => route('admin.user.index'),
            ]);
        }

        return redirect()->route('admin.user.index');
    }

    private function respondDeleteBlocked(Request $request, string $message): JsonResponse|RedirectResponse
    {
        session()->flash('message', $message);
        session()->flash('message-title', 'User not deleted');
        session()->flash('message-type', 'danger');

        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => $message,
                'redirect' => route('admin.user.index'),
            ], 422);
        }

        return redirect()->route('admin.user.index');
    }

    public function storeInline(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'firstname' => ['required', 'string', 'max:120'],
            'surname' => ['nullable', 'string', 'max:120'],
            'organisation_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:120'],
            'shipping_address' => ['nullable', 'string', 'max:255', 'required_with:shipping_city,shipping_postcode,shipping_country,shipping_state'],
            'shipping_address2' => ['nullable', 'string', 'max:255'],
            'shipping_city' => ['nullable', 'string', 'max:120', 'required_with:shipping_address,shipping_postcode,shipping_country,shipping_state'],
            'shipping_postcode' => ['nullable', 'string', 'max:40', 'required_with:shipping_address,shipping_city,shipping_country,shipping_state'],
            'shipping_country' => ['nullable', 'string', 'max:120', 'required_with:shipping_address,shipping_city,shipping_postcode,shipping_state'],
            'shipping_state' => ['nullable', 'string', 'max:120', 'required_with:shipping_address,shipping_city,shipping_postcode,shipping_country'],
            'billing_address' => ['nullable', 'string', 'max:255', 'required_with:billing_city,billing_postcode,billing_country,billing_state'],
            'billing_address2' => ['nullable', 'string', 'max:255'],
            'billing_city' => ['nullable', 'string', 'max:120', 'required_with:billing_address,billing_postcode,billing_country,billing_state'],
            'billing_postcode' => ['nullable', 'string', 'max:40', 'required_with:billing_address,billing_city,billing_country,billing_state'],
            'billing_country' => ['nullable', 'string', 'max:120', 'required_with:billing_address,billing_city,billing_postcode,billing_state'],
            'billing_state' => ['nullable', 'string', 'max:120', 'required_with:billing_address,billing_city,billing_postcode,billing_country'],
        ]);

        $user = User::create([
            'firstname' => trim((string) ($validated['firstname'] ?? '')),
            'surname' => trim((string) ($validated['surname'] ?? '')),
            'email' => $this->normalizedNullableEmail($validated['email'] ?? null),
            'phone' => trim((string) ($validated['phone'] ?? '')),
            'shipping_address' => trim((string) ($validated['shipping_address'] ?? '')),
            'shipping_address2' => trim((string) ($validated['shipping_address2'] ?? '')),
            'shipping_city' => trim((string) ($validated['shipping_city'] ?? '')),
            'shipping_postcode' => trim((string) ($validated['shipping_postcode'] ?? '')),
            'shipping_country' => trim((string) ($validated['shipping_country'] ?? '')),
            'shipping_state' => trim((string) ($validated['shipping_state'] ?? '')),
            'billing_address' => trim((string) ($validated['billing_address'] ?? '')),
            'billing_address2' => trim((string) ($validated['billing_address2'] ?? '')),
            'billing_city' => trim((string) ($validated['billing_city'] ?? '')),
            'billing_postcode' => trim((string) ($validated['billing_postcode'] ?? '')),
            'billing_country' => trim((string) ($validated['billing_country'] ?? '')),
            'billing_state' => trim((string) ($validated['billing_state'] ?? '')),
        ]);
        $user->email_verified_at = $user->email !== null ? now() : null;
        $user->save();
        $user->syncPrimaryOrganisationByName((string) ($validated['organisation_name'] ?? ''));
        $user->load('primaryOrganisation');

        $label = trim((string) $user->getName());
        $organisationName = trim((string) $user->primaryOrganisation()->value('name'));
        if ($organisationName !== '') {
            $label .= ' - '.$organisationName;
        }
        if ((string) $user->email !== '') {
            $label .= ' ('.$user->email.')';
        }

        return response()->json([
            'success' => true,
            'user' => [
                'id' => (string) $user->id,
                'label' => $label,
            ],
        ]);
    }

    private function userPayloadFromValidated(array $validated): array
    {
        return [
            'firstname' => trim((string) ($validated['firstname'] ?? '')),
            'surname' => trim((string) ($validated['surname'] ?? '')),
            'email' => $this->normalizedNullableEmail($validated['email'] ?? null),
            'phone' => trim((string) ($validated['phone'] ?? '')),
            'shipping_address' => trim((string) ($validated['shipping_address'] ?? '')),
            'shipping_address2' => trim((string) ($validated['shipping_address2'] ?? '')),
            'shipping_city' => trim((string) ($validated['shipping_city'] ?? '')),
            'shipping_postcode' => trim((string) ($validated['shipping_postcode'] ?? '')),
            'shipping_country' => trim((string) ($validated['shipping_country'] ?? '')),
            'shipping_state' => trim((string) ($validated['shipping_state'] ?? '')),
            'billing_address' => trim((string) ($validated['billing_address'] ?? '')),
            'billing_address2' => trim((string) ($validated['billing_address2'] ?? '')),
            'billing_city' => trim((string) ($validated['billing_city'] ?? '')),
            'billing_postcode' => trim((string) ($validated['billing_postcode'] ?? '')),
            'billing_country' => trim((string) ($validated['billing_country'] ?? '')),
            'billing_state' => trim((string) ($validated['billing_state'] ?? '')),
            'account_terms_days' => (int) ($validated['account_terms_days'] ?? 0),
            'use_organisation_billing_address' => (bool) ($validated['use_organisation_billing_address'] ?? false),
            'use_organisation_shipping_address' => (bool) ($validated['use_organisation_shipping_address'] ?? false),
            'use_organisation_account_terms' => (bool) ($validated['use_organisation_account_terms'] ?? false),
        ];
    }

    private function groupSuggestions(): array
    {
        return UserGroup::query()
            ->select('slug')
            ->distinct()
            ->orderBy('slug')
            ->pluck('slug')
            ->map(fn ($slug) => (string) $slug)
            ->filter(fn ($slug) => $slug !== '')
            ->values()
            ->all();
    }

    private function normalizedNullableEmail(mixed $email): ?string
    {
        $email = trim((string) $email);

        return $email !== '' ? $email : null;
    }

    /** @return list<string> */
    private function parseGroupSlugs(string $raw): array
    {
        return collect(preg_split('/[\s,]+/', $raw) ?: [])
            ->map(fn ($value) => UserGroup::normalizeSlug((string) $value))
            ->filter(fn ($slug) => $slug !== '')
            ->unique()
            ->values()
            ->all();

    }

    private function syncGroups(User $user, string $raw): void
    {
        $slugs = $this->parseGroupSlugs($raw);
        $user->groups()->whereNotIn('slug', $slugs)->delete();

        foreach ($slugs as $slug) {
            $user->groups()->firstOrCreate([
                'slug' => $slug,
            ]);
        }
    }

    private function accountCreditForUser(User $user): float
    {
        $creditPayments = Payment::query()->withoutIgnoredSquarePayments()
            ->where('user_id', $user->id)
            ->whereNull('refund_of_payment_id')
            ->where('kind', Payment::KIND_PAYMENT)
            ->withSum('allocations as allocated_amount_sum', 'allocated_amount')
            ->withSum('refunds as refunded_amount_sum', 'total_amount')
            ->get();

        return (float) $creditPayments->sum(function (Payment $payment): float {
            $total = (float) $payment->total_amount;
            $allocated = (float) ($payment->allocated_amount_sum ?? 0);
            $refunded = (float) ($payment->refunded_amount_sum ?? 0);

            return max(0, round($total - $allocated - $refunded, 2));
        });
    }

    private function cardRefundableCreditForUser(User $user): float
    {
        $creditPayments = Payment::query()->withoutIgnoredSquarePayments()
            ->where('user_id', $user->id)
            ->whereNull('refund_of_payment_id')
            ->where('kind', Payment::KIND_PAYMENT)
            ->withSum('allocations as allocated_amount_sum', 'allocated_amount')
            ->withSum('refunds as refunded_amount_sum', 'total_amount')
            ->get();

        return (float) $creditPayments->sum(function (Payment $payment): float {
            return $this->refundableSquareAmountForPayment($payment);
        });
    }

    private function refundPaymentForUser(User $user): ?Payment
    {
        return Payment::query()->withoutIgnoredSquarePayments()
            ->where('user_id', $user->id)
            ->whereNull('refund_of_payment_id')
            ->where('kind', Payment::KIND_PAYMENT)
            ->withSum('allocations as allocated_amount_sum', 'allocated_amount')
            ->withSum('refunds as refunded_amount_sum', 'total_amount')
            ->orderByRaw('CASE WHEN payment_method = ? THEN 0 ELSE 1 END', [Payment::PAYMENT_METHOD_CREDIT])
            ->orderByDesc('received_on')
            ->orderByDesc('created_at')
            ->get()
            ->first(function (Payment $payment): bool {
                $total = (float) $payment->total_amount;
                $allocated = (float) ($payment->allocated_amount_sum ?? 0);
                $refunded = (float) ($payment->refunded_amount_sum ?? 0);

                return max(0, round($total - $allocated - $refunded, 2)) > 0.0001;
            });
    }

    private function refundAvailableAmountForPayment(Payment $payment): float
    {
        $total = max(0, round((float) $payment->total_amount, 2));
        $allocated = (float) ($payment->allocated_amount_sum ?? 0);
        $refunded = (float) ($payment->refunded_amount_sum ?? 0);

        return max(0, round($total - $allocated - $refunded, 2));
    }

    private function refundableSquareAmountForPayment(Payment $payment): float
    {
        if (trim((string) ($payment->square_payment_id ?? '')) === ''
            && strtolower(trim((string) ($payment->gateway_provider ?? ''))) !== 'square') {
            return 0.0;
        }

        $remainingSquareCents = (int) $payment->square_remaining_refundable_money;
        if ($remainingSquareCents <= 0) {
            return 0.0;
        }

        $allocated = (float) ($payment->allocated_amount_sum ?? 0);
        $refunded = (float) ($payment->refunded_amount_sum ?? 0);
        $total = (float) $payment->total_amount;
        $unallocatedBeforeRefund = max(0, round($total - $allocated, 2));
        $remainingByRecords = max(0, round($total - $refunded, 2));
        $remainingUnallocated = max(0, round($unallocatedBeforeRefund - $refunded, 2));

        return max(0, round(min($remainingSquareCents / 100, $remainingByRecords, $remainingUnallocated), 2));
    }

    private function enrichPaymentForLedger(Payment $payment): Payment
    {
        $payment->setAttribute('card_refundable_amount', $this->refundableSquareAmountForPayment($payment));
        $payment->setAttribute('linked_invoice_contexts', $this->linkedInvoiceContextsForPayment($payment));
        $payment->setAttribute('movement_summary', $this->paymentMovementSummary($payment));

        $payment->setRelation('refunds', $payment->refunds->map(function (Payment $refund): Payment {
            return $this->enrichPaymentForLedger($refund);
        })->values());

        return $payment;
    }

    /**
     * @return array<int, array{
     *     invoice: Invoice,
     *     ticket_label: string,
     *     ticket_summary: string,
     *     has_cancelled_ticket: bool,
     *     has_active_ticket: bool,
     *     created_at: int
     * }>
     */
    private function linkedInvoiceContextsForPayment(Payment $payment): array
    {
        $contexts = $payment->allocations
            ->map(function ($allocation): ?Invoice {
                return $allocation->invoice ?? $allocation->taxAdjustment?->invoice;
            })
            ->filter()
            ->unique(fn (Invoice $invoice): string => (string) $invoice->id)
            ->values()
            ->map(function (Invoice $invoice) use ($payment): array {
                $invoice->loadMissing('tickets');
                $ticketSummaries = $invoice->tickets
                    ->sortBy(fn (Ticket $ticket): int => (int) $ticket->id)
                    ->values()
                    ->map(function (Ticket $ticket): string {
                        $reference = trim((string) ($ticket->reference_code ?: $ticket->id));
                        $statusLabel = trim((string) $ticket->customer_status_label);

                        return $statusLabel !== '' ? $reference.' ('.$statusLabel.')' : $reference;
                    })
                    ->filter()
                    ->values();

                $hasCancelledTicket = $invoice->tickets->contains(fn (Ticket $ticket): bool => (int) $ticket->status === Ticket::STATUS_CANCELLED);
                $hasActiveTicket = $invoice->tickets->contains(fn (Ticket $ticket): bool => in_array((int) $ticket->status, Ticket::activePurchasedStatuses(), true));

                return [
                    'invoice' => $invoice,
                    'ticket_label' => $ticketSummaries->count() === 1 ? 'Ticket' : 'Tickets',
                    'ticket_summary' => $ticketSummaries->implode(', '),
                    'has_cancelled_ticket' => $hasCancelledTicket,
                    'has_active_ticket' => $hasActiveTicket,
                    'linked_amount' => max(0, round((float) $payment->allocations
                        ->filter(fn ($allocation) => (string) $allocation->invoice_id === (string) $invoice->id)
                        ->sum(fn ($allocation) => (float) $allocation->allocated_amount), 2)),
                    'created_at' => (int) ($invoice->created_at->timestamp ?? $invoice->id),
                ];
            })
            ->sortBy('created_at')
            ->values();

        return $contexts
            ->map(function (array $context) use ($contexts): array {
                $invoice = $context['invoice'];
                $linkedAmount = (float) $context['linked_amount'];

                $context['relation_label'] = (string) $invoice->status === Invoice::STATUS_CANCELLED || $context['has_cancelled_ticket']
                    ? 'Cancelled'
                    : ($contexts->count() > 1
                        ? 'Linked'.($linkedAmount > 0.0001 ? ' - '.money($linkedAmount) : '')
                        : 'Paid');

                return $context;
            })
            ->all();
    }

    private function paymentMovementSummary(Payment $payment): ?array
    {
        $invoiceContexts = collect($this->linkedInvoiceContextsForPayment($payment));
        if ($invoiceContexts->count() < 2) {
            return null;
        }

        $original = $invoiceContexts->first();
        $destination = $invoiceContexts->last();

        if (! $original || ! $destination) {
            return null;
        }

        if ($original['has_cancelled_ticket'] && $destination['has_active_ticket']) {
            return [
                'label' => 'Reallocated after cancellation',
                'message' => 'Moved from '.$this->describeInvoiceTickets($original['invoice'], true).' on invoice #'.($original['invoice']->invoice_number ?? $original['invoice']->id).' to '.$this->describeInvoiceTickets($destination['invoice'], false).' on invoice #'.($destination['invoice']->invoice_number ?? $destination['invoice']->id).'.',
            ];
        }

        return [
            'label' => 'Linked invoices',
            'message' => 'Allocated across invoices '.$invoiceContexts
                ->map(function (array $context): string {
                    return '#'.($context['invoice']->invoice_number ?? $context['invoice']->id);
                })
                ->implode(', '),
        ];
    }

    private function describeInvoiceTickets(Invoice $invoice, bool $preferCancelledTicket): string
    {
        $tickets = collect($invoice->tickets)
            ->sortBy(fn (Ticket $ticket): int => (int) $ticket->id)
            ->values()
            ->map(function (Ticket $ticket): array {
                return [
                    'reference' => trim((string) ($ticket->reference_code ?: $ticket->id)),
                    'status' => (int) $ticket->status,
                    'status_label' => trim((string) $ticket->customer_status_label),
                ];
            })
            ->filter(fn (array $ticket): bool => $ticket['reference'] !== '');

        if ($preferCancelledTicket) {
            $cancelledTicket = $tickets->first(fn (array $ticket): bool => $ticket['status'] === Ticket::STATUS_CANCELLED);
            if ($cancelledTicket) {
                return 'cancelled ticket '.$cancelledTicket['reference'];
            }
        }

        $activeTicket = $tickets->first(fn (array $ticket): bool => in_array($ticket['status'], Ticket::activePurchasedStatuses(), true));
        if ($activeTicket) {
            return 'ticket '.$activeTicket['reference'];
        }

        $firstTicket = $tickets->first();
        if ($firstTicket) {
            return 'ticket '.$firstTicket['reference'];
        }

        return 'ticket';
    }
}
