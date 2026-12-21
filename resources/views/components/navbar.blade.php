<div x-data="$SM.shopNavbarController($SM.shopNavbarConfig)" x-on:open-site-search.window="openSearchOverlay($event.detail ? $event.detail.scope : null)">
@php
    $isTestSite = request()->getHost() === 'test.stemmechanics.com.au';
    $navClass = $isTestSite
        ? 'relative z-120 isolate border-b border-purple-300 shadow bg-purple-50'
        : 'relative z-120 isolate shadow bg-white';
    $navStyle = $isTestSite
        ? 'background-image: repeating-linear-gradient(45deg, rgba(126, 34, 206, 0.08) 0 10px, rgba(255, 255, 255, 0.05) 10px 20px);'
        : '';
@endphp
<nav data-site-navbar class="{{ $navClass }}" @if($navStyle !== '') style="{{ $navStyle }}" @endif>
    @php
        $navUser = auth()->user();
        $hasMyOrders = $navUser ? $navUser->storeOrders()->exists() : false;
        $hasMyQuotes = $navUser ? $navUser->quotes()->visibleToCustomer()->exists() : false;
        $hasMyPayments = $navUser ? $navUser->payments()->exists() : false;
        $hasMyInvoices = $navUser ? $navUser->invoices()->exists() : false;
        $hasMySponsorships = $navUser ? \App\Models\Sponsor::query()->where('user_id', $navUser->id)->exists() : false;
        $hasMyMedia = $navUser ? $navUser->media()->exists() : false;
        $hasMyWorkshopReports = $navUser ? $navUser->requestedWorkshops()->exists() : false;
        $linkedOrganisationIds = $navUser ? $navUser->organisations()->pluck('organisations.id') : collect();
        $hasLinkedOrganisation = $linkedOrganisationIds->isNotEmpty();
        $managedOrganisations = $navUser
            ? $navUser->organisations()->wherePivot('role', 'contact')->get()
            : collect();
        $managedOrganisationIds = $managedOrganisations->map(fn ($organisation): string => (string) $organisation->id);
        $managedDescendantIds = $managedOrganisations
            ->flatMap(fn ($organisation): array => $organisation->descendantIds())
            ->map(fn ($id): string => (string) $id)
            ->unique();
        $organisationRequestScopeIds = ($navUser?->isAdmin() ? $linkedOrganisationIds : collect())
            ->merge($managedOrganisationIds)
            ->merge($managedDescendantIds)
            ->unique();
        $organisationJoinRequestCount = $navUser && ($navUser->isAdmin() || $managedOrganisationIds->isNotEmpty())
            ? \App\Models\OrganisationMembershipRequest::query()
                ->whereIn('organisation_id', $organisationRequestScopeIds)
                ->where('status', 'pending')
                ->count()
            : 0;
        $shopCart = app(\App\Services\StoreCartService::class);
        $shopCartPayload = $shopCart->payload([
            'shipping_country' => 'Australia',
            'user' => $navUser,
        ]);
        $workshopBookings = app(\App\Services\WorkshopCheckoutCart::class)->bookings();
        $shopCartCount = (int) ($shopCartPayload['summary']['item_count'] ?? 0);
        $isAdmin = (bool) ($navUser?->isAdmin() ?? false);
        $operationCounts = $isAdmin ? app(\App\Support\AdminBadgeCache::class)->remember('operations', fn () => [
            'refunds' => \App\Models\SquareRefundOperation::whereIn('status', [\App\Models\SquareRefundOperation::STATUS_FAILED, \App\Models\SquareRefundOperation::STATUS_MANUAL_REQUIRED])->unfinished()->whereNull('notification_silenced_at')->count(),
            'orders' => \App\Models\StoreOrder::actionRequiredCount(),
            'sms' => \App\Models\InboundSms::where('provider', 'smsflow')->where('topic', 'sms.incoming')->whereNull('acknowledged_at')->count(),
        ]) : ['refunds' => 0, 'orders' => 0, 'sms' => 0];
        $manualRefundQueueCount = $operationCounts['refunds'];
        $squarePaymentReviewCount = $isAdmin ? app(\App\Services\SquarePaymentReview::class)->count() : 0;
        $financeAttention = $isAdmin ? app(\App\Services\Finance\FinanceAttention::class)->counts() : ['invoices' => 0, 'expenses' => 0];
        $workshopAttentionCount = $isAdmin
            ? (int) app(\App\Support\AdminBadgeCache::class)->remember('workshop-attention', fn () => app(\App\Services\WorkshopActionAttention::class)->count())
            : 0;
        $sponsorshipApprovalCount = $isAdmin
            ? app(\App\Support\AdminBadgeCache::class)->remember('sponsorships', fn () => app(\App\Services\SponsorshipRecognitionService::class)->pendingApprovalCount())
            : 0;
        $storeOrderActionCount = $operationCounts['orders'];
        $productAttentionCount = $isAdmin ? app(\App\Services\ProductAttention::class)->counts()['total'] : 0;
        $mediaDuplicateCount = $isAdmin
            ? app(\App\Services\MediaDuplicateService::class)->attentionCount(app(\App\Services\ImagePerceptualHash::class))
            : 0;
        $unacknowledgedSmsReplyCount = $operationCounts['sms'];
        $unseenSecurityCount = $isAdmin ? app(\App\Services\SecurityEventViews::class)->unseenCount(request()) : 0;
        $adminNavSections = $isAdmin ? [
                [
                    'title' => 'Store',
                    'items' => [
                    ['label' => 'Orders', 'route' => route('admin.shop.order.index'), 'icon' => 'fa-solid fa-box-open', 'active' => ['admin.shop.order.*'], 'badge' => $storeOrderActionCount, 'badge_title' => $storeOrderActionCount.' store '.($storeOrderActionCount === 1 ? 'order requires' : 'orders require').' action'],
                    ['label' => 'Products', 'route' => route('admin.shop.product.index'), 'icon' => 'fa-solid fa-bag-shopping', 'active' => ['admin.shop.product.*'], 'badge' => $productAttentionCount, 'badge_title' => $productAttentionCount.' '.($productAttentionCount === 1 ? 'product needs' : 'products need').' stock or allocation attention'],
                    ['label' => 'Categories', 'route' => route('admin.shop.category.index'), 'icon' => 'fa-solid fa-tags', 'active' => ['admin.shop.category.*']],
                    ['label' => 'Vouchers', 'route' => route('admin.shop.coupon.index'), 'icon' => 'fa-solid fa-tags', 'active' => ['admin.shop.coupon.*']],
                    ['label' => 'Settings', 'route' => route('admin.shop.settings.edit'), 'icon' => 'fa-solid fa-boxes-stacked', 'active' => ['admin.shop.settings.*']],
                ],
            ],
                [
                    'title' => 'People & Content',
                    'items' => [
                    ['label' => 'Users', 'route' => route('admin.user.index'), 'icon' => 'fa-solid fa-users', 'active' => ['admin.user.*']],
                    ['label' => 'Subscriptions', 'route' => route('admin.subscription.index'), 'icon' => 'fa-solid fa-envelope-open-text', 'active' => ['admin.subscription.index', 'admin.subscription.create', 'admin.subscription.edit']],
                    ['label' => 'Newsletter', 'route' => route('admin.newsletter.index'), 'icon' => 'fa-solid fa-newspaper', 'active' => ['admin.newsletter.*', 'admin.subscription.theme.*']],
                    ['label' => 'Media', 'route' => route('admin.media.index'), 'icon' => 'fa-solid fa-photo-film', 'active' => ['admin.media.*'], 'badge' => $mediaDuplicateCount, 'badge_title' => $mediaDuplicateCount.' media duplicate '.($mediaDuplicateCount === 1 ? 'finding needs' : 'findings need').' review'],
                    ['label' => 'Pages', 'route' => route('admin.custom-page.index'), 'icon' => 'fa-regular fa-file-lines', 'active' => ['admin.custom-page.*']],
                    ['label' => 'Locations', 'route' => route('admin.location.index'), 'icon' => 'fa-solid fa-location-dot', 'active' => ['admin.location.*']],
                    ['label' => 'Organisations', 'route' => route('admin.organisation.index'), 'icon' => 'fa-solid fa-building', 'active' => ['admin.organisation.*']],
                ],
            ],
                [
                    'title' => 'Workshops & Community',
                    'items' => [
                    ['label' => 'Workshops', 'route' => route('admin.workshop.index'), 'icon' => 'fa-solid fa-bullhorn', 'active' => ['admin.workshop.*'], 'badge' => $workshopAttentionCount, 'badge_title' => $workshopAttentionCount.' '.($workshopAttentionCount === 1 ? 'workshop needs' : 'workshops need').' attention'],
                    ['label' => 'Workshop Flyers', 'route' => route('admin.workshop-flyer.create'), 'icon' => 'fa-solid fa-print', 'active' => ['admin.workshop-flyer.*']],
                    ['label' => 'Workshop History', 'route' => route('admin.workshop.history'), 'icon' => 'fa-solid fa-clock-rotate-left', 'active' => ['admin.workshop.history*']],
                    ['label' => 'Categories', 'route' => route('admin.workshop-category.index'), 'icon' => 'fa-solid fa-tags', 'active' => ['admin.workshop-category.*']],
                    ['label' => 'STEMCraft', 'route' => route('admin.stemcraft-content.edit'), 'icon' => 'fa-solid fa-cubes', 'active' => ['admin.stemcraft-content.*']],
                    ['label' => 'Tickets', 'route' => route('admin.ticket.index'), 'icon' => 'fa-solid fa-ticket', 'active' => ['admin.ticket.*']],
                    ['label' => 'Workshop Blueprints', 'route' => route('admin.workshop-blueprint.index'), 'icon' => 'fa-solid fa-clipboard-list', 'active' => ['admin.workshop-blueprint.*', 'admin.workshop-template.*', 'admin.pick-list-template.*']],
                    ['label' => 'Reminders', 'route' => route('admin.reminder.index'), 'icon' => 'fa-regular fa-bell', 'active' => ['admin.reminder.*']],
                ],
            ],
                [
                    'title' => 'Finance',
                    'items' => [
                    ['label' => 'BAS', 'route' => route('admin.bas.index'), 'icon' => 'fa-solid fa-calculator', 'active' => ['admin.bas.*']],
                    ['label' => 'Suppliers', 'route' => route('admin.supplier.index'), 'icon' => 'fa-solid fa-truck', 'active' => ['admin.supplier.*']],
                    ['label' => 'Expenses', 'route' => route('admin.expense.index'), 'icon' => 'fa-solid fa-receipt', 'active' => ['admin.expense.*'], 'badge' => $financeAttention['expenses']],
                    ['label' => 'Refunds', 'route' => route('admin.payment.refunds'), 'icon' => 'fa-solid fa-coins', 'active' => ['admin.payment.refunds*'], 'badge' => $manualRefundQueueCount],
                    ['label' => 'Invoices', 'route' => route('admin.invoice.index'), 'icon' => 'fa-solid fa-file-invoice-dollar', 'active' => ['admin.invoice.*', 'admin.tax_adjustment.*'], 'badge' => $financeAttention['invoices']],
                    ['label' => 'Payments', 'route' => route('admin.payment.index'), 'icon' => 'fa-solid fa-money-check-dollar', 'active' => ['admin.payment.index', 'admin.payment.create', 'admin.payment.edit', 'admin.payment.receipt', 'admin.payment.square.*', 'admin.payment.refund.manual'], 'badge' => $squarePaymentReviewCount, 'badge_title' => $squarePaymentReviewCount.' Square '.($squarePaymentReviewCount === 1 ? 'payment needs' : 'payments need').' review'],
                    ['label' => 'Sponsorships', 'route' => route('admin.sponsorship.index'), 'icon' => 'fa-solid fa-heart', 'active' => ['admin.sponsorship.*'], 'badge' => $sponsorshipApprovalCount, 'badge_title' => $sponsorshipApprovalCount.' sponsorship recognition '.($sponsorshipApprovalCount === 1 ? 'approval' : 'approvals').' pending'],
                    ['label' => 'Quotes', 'route' => route('admin.quote.index'), 'icon' => 'fa-regular fa-file-lines', 'active' => ['admin.quote.*']],
                    ['label' => 'Cost centres', 'route' => route('admin.cost-centre.index'), 'icon' => 'fa-solid fa-coins', 'active' => ['admin.cost-centre.*']],
                    ['label' => 'Workshop costings', 'route' => route('admin.workshop-costing.index'), 'icon' => 'fa-solid fa-calculator', 'active' => ['admin.workshop-costing.*']],
                    ['label' => 'Owner finances', 'route' => route('admin.timesheet.index'), 'icon' => 'fa-solid fa-clock', 'active' => ['admin.timesheet.*']],
                    ['label' => 'Square Events', 'route' => route('admin.server.square-events'), 'icon' => 'fa-solid fa-plug-circle-bolt', 'active' => ['admin.server.square-events*', 'admin.server.square-webhooks*']],
                ],
            ],
            [
                'title' => 'Site & Server',
                'items' => [
                    ['label' => 'Analytics', 'route' => route('admin.analytics.index'), 'icon' => 'fa-solid fa-chart-line', 'active' => ['admin.analytics.*']],
                    ['label' => 'Audit Log', 'route' => route('admin.server.audit'), 'icon' => 'fa-solid fa-clipboard-list', 'active' => ['admin.server.audit*', 'admin.server.security.*'], 'badge' => $unseenSecurityCount, 'badge_title' => trans_choice('{1} :count unseen security alert|[2,*] :count unseen security alerts', $unseenSecurityCount)],
                    ['label' => 'Sent Emails', 'route' => route('admin.server.sent-emails'), 'icon' => 'fa-solid fa-envelope-circle-check', 'active' => ['admin.server.sent-emails*']],
                    ['label' => 'Sent SMS', 'route' => route('admin.server.sent-sms'), 'icon' => 'fa-solid fa-comment-sms', 'active' => ['admin.server.sent-sms*'], 'badge' => $unacknowledgedSmsReplyCount],
                    ['label' => 'Orphaned Files', 'route' => route('admin.server.orphans'), 'icon' => 'fa-solid fa-link-slash', 'active' => ['admin.server.orphans*']],
                    ['label' => 'Verification files', 'route' => route('admin.well-known.index'), 'icon' => 'fa-solid fa-file-shield', 'active' => ['admin.well-known.*']],
                    ['label' => 'Site Options', 'route' => route('admin.site_option.index'), 'icon' => 'fa-solid fa-sliders', 'active' => ['admin.site_option.*']],
                    ['label' => 'Backups & Downloads', 'route' => route('admin.server.backups'), 'icon' => 'fa-solid fa-box-archive', 'active' => ['admin.server.backups']],
                    ['label' => 'Server Info', 'route' => route('admin.server.index'), 'icon' => 'fa-solid fa-server', 'active' => ['admin.server.index']],
                ],
            ],
        ] : [];
        $pageMenuAttentionCount = $isAdmin
            ? collect($adminNavSections)
                ->flatMap(fn ($section) => (array) ($section['items'] ?? []))
                ->sum(fn ($item) => max(0, (int) ($item['badge'] ?? 0)))
            : 0;
    @endphp
    <div class="mx-auto max-w-7xl px-2 relative">
        <div class="relative flex h-16 items-center justify-between">
            <div class="ml-2 sm:ml-4 mr-2 flex shrink-0 gap-3 items-center">
                <x-ui.button variant="plain" size="icon-small" type="button" x-on:click="pageMenuOpen=!pageMenuOpen" x-on:keydown.escape="pageMenuOpen=false" class="relative text-gray-400 hover:text-white {{ $isAdmin ? '' : 'lg:hidden' }}" id="page-menu-button" x-bind:aria-expanded="pageMenuOpen" aria-haspopup="true">
                    <span class="sr-only">Open page menu</span>
                    <i class="fa fa-bars text-gray-800 hover:text-sky-500 transition" aria-hidden="true"></i>
                    @if($pageMenuAttentionCount > 0)
                        <x-ui.badge color="warning" variant="solid" size="count" class="absolute -right-1 -top-1">{{ $pageMenuAttentionCount }}</x-ui.badge>
                    @endif
                </x-ui.button>
                <x-ui.button variant="plain" size="icon-small" type="button" class="text-gray-900 hover:text-sky-500 text-sm font-medium transition duration-300 ease-in-out lg:inline-flex hidden" x-on:click.prevent="openSearchOverlay()" aria-label="Search">
                    <i class="fa fa-search" aria-hidden="true"></i>
                </x-ui.button>
            </div>
            <div class="flex min-w-0 flex-1 items-center justify-center sm:justify-start ml-2">
                <div class="flex min-w-0 w-40 sm:w-56 items-center">
                    <a class="block w-full" href="{{ route('index') }}">
                        @includeSVG('logo.svg', 'width:100%;margin-top:-0.2rem;color:black')
                    </a>
                </div>
            </div>
            <div class="flex shrink-0 items-center space-x-3 sm:space-x-6 mr-2 sm:mr-6">
                {{-- <a href="{{ route('post.index') }}" class="text-gray-900 hover:text-sky-500 px-3 py-2 text-sm font-medium transition duration-300 ease-in-out" aria-current="page">Blog</a>--}}
                <a href="{{ route('about') }}" class="hidden md:block text-gray-900 hover:text-sky-500 text-sm font-medium transition duration-300 ease-in-out">About</a>
                @if($publicShopAvailable)
                    <a href="{{ route('shop.index') }}" class="hidden md:block text-gray-900 hover:text-sky-500 text-sm font-medium transition duration-300 ease-in-out">Store</a>
                @endif
                <a href="{{ route('workshop.index') }}" class="hidden md:block text-gray-900 hover:text-sky-500 text-sm font-medium transition duration-300 ease-in-out">Workshops</a>
                <a href="{{ route('contact') }}" class="hidden md:block text-gray-900 hover:text-sky-500 text-sm font-medium transition duration-300 ease-in-out">Contact</a>
                <x-ui.button variant="plain" size="icon-small" type="button" x-on:click="userMenuOpen=!userMenuOpen" x-on:keydown.escape="userMenuOpen=false" class="relative text-gray-400 hover:text-white" id="user-menu-button" x-bind:aria-expanded="userMenuOpen" aria-haspopup="true">
                    <span class="sr-only">Open user menu</span>
                    <i class="fa-regular fa-user-circle text-gray-800 hover:text-sky-500 transition" aria-hidden="true"></i>
                </x-ui.button>
                @if($publicShopAvailable || $workshopBookings !== [])
                    <x-ui.button variant="plain" size="icon-small"
                            type="button"
                            x-on:click.prevent="openCartDrawer()"
                            x-show="publicShopAvailable || workshopTicketCount() > 0"
                            class="text-gray-900 hover:text-sky-500 text-sm font-medium transition duration-300 ease-in-out relative"
                            title="Cart"
                            aria-label="Cart"
                    >
                        <i class="fa-solid fa-cart-shopping text-base" aria-hidden="true"></i>
                        <x-ui.badge color="danger" variant="solid" x-cloak x-show="cartCount() > 0" x-text="cartCount()" class="absolute -right-3 -top-2 min-w-4 px-1 py-0 text-[11px] leading-4"></x-ui.badge>
                    </x-ui.button>
                @endif
            </div>
        </div>

        <div x-show="pageMenuOpen" @click.away="pageMenuOpen=false" x-cloak class="fixed left-0 top-0 h-full w-full z-180" role="menu" aria-labelledby="page-menu-button" tabindex="-1" data-sidebar-navigation>
            <div x-show="pageMenuOpen" @click="pageMenuOpen=false" class="absolute inset-0 bg-black/40 backdrop-blur-sm"
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="transition ease-in duration-300"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"></div>
            <div x-show="pageMenuOpen" class="relative h-full left-0 top-0 w-96 max-w-full bg-white z-190 shadow-lg p-4 pb-18 overflow-y-auto"
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0 transform -translate-x-full"
                x-transition:enter-end="opacity-100 transform translate-x-0"
                x-transition:leave="transition ease-in duration-300"
                x-transition:leave-start="opacity-100 transform translate-x-0"
                x-transition:leave-end="opacity-0 transform -translate-x-full">
                <div class="flex justify-between mb-4">
                    <div>
                        @includeSVG('logo.svg', 'width:10em;color:black')
                    </div>
                    <x-ui.button size="icon-small" aria-label="Close menu" variant="plain" x-on:click="pageMenuOpen=false" class="hover:text-red-500">
                        <i class="fa fa-times" aria-hidden="true"></i>
                    </x-ui.button>
                </div>
                @if($isAdmin)
                    <form method="GET" action="{{ route('search.index') }}" class="mb-2" data-sidebar-search>
                        <x-ui.input type="search" class="mb-0" name="q" error="" placeholder="Search menu or site…" aria-label="Search menu or site" aria-describedby="sidebar-search-help" :noWrapper="true" autocomplete="off" maxlength="255" />
                        <span id="sidebar-search-help" class="sr-only">Use Up and Down to select a menu item, then Enter to open it. Without a selection, Enter searches the site. Escape clears the selection.</span>
                        <span data-sidebar-selection-status role="status" class="sr-only"></span>
                    </form>
                    <p data-sidebar-empty hidden class="px-4 py-2 text-sm text-gray-500">No matching menu items. Press Enter to search the site.</p>
                    <a href="{{ route('admin.dashboard') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-gauge-high w-4 mr-2"></i>Dashboard</a>
                    <button type="button" data-open-dialog="admin-view-as-dialog" class="block w-full px-4 py-2 text-left text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1" x-on:click="pageMenuOpen=false">
                        <i class="fa-solid fa-user-secret w-4 mr-2" aria-hidden="true"></i>View As
                    </button>
                    @else
                <div class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1" @click.prevent="openSearchOverlay()">
                    <i class="fa fa-search w-4 mr-2"></i>Search
                </div>
                @endif
                {{-- <a href="{{ route('post.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-regular fa-newspaper w-4 mr-2"></i>Blog</a>--}}
                <a href="{{ route('about') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-circle-info w-4 mr-2"></i>About</a>
                @if($publicShopAvailable)
                    <a href="{{ route('shop.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-bag-shopping w-4 mr-2"></i>Store</a>
                @endif
                <a href="{{ route('workshop.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-bullhorn w-4 mr-2"></i>Workshops</a>
                <a href="{{ route('contact') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-regular fa-envelope w-4 mr-2"></i>Contact</a>
                @if($isAdmin)
                    @foreach($adminNavSections as $section)
                        <div data-sidebar-heading="{{ $section['title'] }}" class="border-t border-gray-200 mt-4 pt-4 px-2">
                            <div class="block text-xs font-semibold uppercase tracking-[0.16em] text-gray-500">{{ $section['title'] }}</div>
                            @isset($section['description'])
                                <div class="mt-1 text-xs text-gray-500">{{ $section['description'] }}</div>
                            @endisset
                        </div>
                        @foreach($section['items'] as $item)
                            @php
                                $isActiveAdminLink = collect($item['active'] ?? [])
                                    ->contains(fn ($pattern) => request()->routeIs($pattern));
                            @endphp
                            <a
                                href="{{ $item['route'] }}"
                                class="sm-admin-nav-link mt-1 flex items-center gap-2 px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white"
                                @if($isActiveAdminLink) aria-current="page" @endif
                                role="menuitem"
                                tabindex="-1"
                            >
                                <i class="{{ $item['icon'] }} w-4 shrink-0" aria-hidden="true"></i><span class="min-w-0 flex-1">{{ $item['label'] }}</span>
                                @if((int) ($item['badge'] ?? 0) > 0)
                                    <x-ui.nav-count :count="$item['badge']" :label="$item['badge_title'] ?? null" />
                                @endif
                            </a>
                        @endforeach
                    @endforeach
                @endif
            </div>
        </div>

        <div
            x-show="userMenuOpen"
            @click.away="userMenuOpen=false"
            x-cloak>
            <div x-show="userMenuOpen" @click="userMenuOpen=false" class="fixed left-0 w-screen z-180 h-screen bg-black/40 backdrop-blur-sm"
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="transition ease-in duration-300"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"></div>
            <div
                x-show="userMenuOpen"
                class="absolute w-full right-0 sm:right-5 sm:top-12 z-190 sm:mt-2 sm:w-64 origin-top-right sm:rounded-md bg-white py-3 px-2 shadow-lg border-t border-gray-200 sm:ring-1 ring-black/25 focus:outline-none">
                @if(auth()->guest())
                <a href="{{ route('register') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-pen-to-square w-4 mr-2"></i>Register</a>
                <a href="{{ route('login') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-right-to-bracket w-4 mr-2"></i>Log in</a>
                @else
                <div class="text-lg font-semibold px-4 py-1 text-gray-700">Welcome {{ auth()->user()->firstname ?? strstr(auth()->user()->email, '@', true) }}</div>
                <div class="border-t border-gray-200 my-2"></div>
                <a href="{{ route('account.show') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-user-pen w-4 mr-2"></i>Account</a>
                @if($hasLinkedOrganisation)
                    <a href="{{ route('account.organisation.show') }}" class="flex items-center gap-2 px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1">
                        <i class="fa-solid fa-building w-4" aria-hidden="true"></i><span class="flex-1">Organisation</span>
                        <x-ui.nav-count :count="$organisationJoinRequestCount" :label="$organisationJoinRequestCount.' organisation requests need review'" />
                    </a>
                @endif
                <div class="border-t border-gray-200 my-2"></div>
                <a href="{{ route('account.ticket.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-ticket w-4 mr-2"></i>Tickets</a>
                @if($hasMyWorkshopReports)
                    <a href="{{ route('account.workshop-report.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-chart-column w-4 mr-2"></i>Workshop Reports</a>
                @endif
                @if($hasMyOrders)
                <a href="{{ route('account.order.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-box-open w-4 mr-2"></i>Orders</a>
                @endif
                @if($hasMyPayments)
                <a href="{{ route('account.payment.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-money-check-dollar w-4 mr-2"></i>Payments</a>
                @endif
                @if($hasMyQuotes)
                    <a href="{{ route('account.quote.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-regular fa-file-lines w-4 mr-2"></i>Quotes</a>
                @endif
                @if($hasMyInvoices)
                    <a href="{{ route('account.invoice.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-file-invoice-dollar w-4 mr-2"></i>Invoices</a>
                @endif
                @if($hasMySponsorships)
                    <a href="{{ route('sponsor.account.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-heart w-4 mr-2"></i>Sponsorships</a>
                @endif
                @if($hasMyMedia)
                    <a href="{{ route('account.media.index') }}" class="block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-photo-film w-4 mr-2"></i>Media</a>
                @endif
                <div class="border-t border-gray-200 my-2"></div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <x-ui.button variant="plain" type="submit" class="w-full text-left block px-4 py-2 text-sm text-gray-700 rounded transition hover:bg-sky-600 hover:text-white" role="menuitem" tabindex="-1"><i class="fa-solid fa-right-from-bracket w-4 mr-2" aria-hidden="true"></i>Log out</x-ui.button>
                </form>
                @endif
            </div>
        </div>
    </div>

</nav>

    @if($isAdmin)
        <x-ui.list-dialog id="admin-view-as-dialog" title="View website as another user" kind="filters" size="small">
            <form method="POST" action="{{ route('admin.view-as.start') }}" data-initial-email="{{ old('email', '') }}" x-data="smCspAdminViewAs">
                @csrf
                <div class="p-5">
                    <label for="admin-view-as-email" class="mb-2 block text-sm font-medium text-slate-700">User email address</label>
                    <div class="relative">
                        <input id="admin-view-as-email" name="email" type="email" required maxlength="255" autocomplete="off" value="{{ old('email', '') }}" data-select-on-dialog-open data-suggestions-url="{{ route('admin.view-as.suggestions') }}" x-ref="email" x-model="email" role="combobox" aria-autocomplete="list" x-on:input.debounce.250ms="searchUsers()" x-on:keydown.arrow-down.prevent="moveSuggestion(1)" x-on:keydown.arrow-up.prevent="moveSuggestion(-1)" x-on:keydown.enter="chooseHighlighted($event)" x-on:keydown.escape="clearSuggestions()" x-bind:aria-expanded="suggestions.length > 0" aria-controls="admin-view-as-suggestions" x-bind:aria-activedescendant="highlightedIndex >= 0 ? 'admin-view-as-option-' + highlightedIndex : null" placeholder="name@example.com" class="block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-gray-900 focus:border-sky-500 focus:outline-none focus:ring-2 focus:ring-sky-200">
                        <div id="admin-view-as-suggestions" x-cloak x-show="suggestions.length > 0" class="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto rounded-lg border border-slate-200 bg-white p-1 shadow-xl" role="listbox" aria-label="User email suggestions">
                            <template x-for="(user, index) in suggestions" :key="user.email">
                                <button type="button" x-bind:id="'admin-view-as-option-' + index" x-on:mouseenter="highlightedIndex = index" x-on:mousedown.prevent x-on:click="chooseUser(user.email)" x-bind:aria-selected="highlightedIndex === index" x-bind:class="highlightedIndex === index ? 'bg-sky-50' : ''" class="block w-full rounded-md px-3 py-2 text-left hover:bg-sky-50" role="option">
                                    <span class="block text-sm font-medium text-slate-900" x-text="user.email"></span>
                                    <span class="block text-xs text-slate-500" x-text="user.name"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                    <p class="mt-2 text-xs text-slate-500">Use the arrow keys to choose a suggestion, then press Enter. No login details are changed.</p>
                    @if(isset($errors))
                        @error('email', 'viewAs')<p class="mt-2 text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                    @endif
                </div>
                <div class="sm-dialog-footer flex-col items-stretch sm:flex-row sm:items-center">
                    <x-ui.button color="outline" type="button" data-close-dialog class="w-full sm:w-auto">Cancel</x-ui.button>
                    <x-ui.button type="submit" icon="fa-solid fa-eye" label="View" class="w-full sm:w-auto" />
                </div>
            </form>
        </x-ui.list-dialog>
        @if(isset($errors) && $errors->getBag('viewAs')->any())
            <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
                document.addEventListener('DOMContentLoaded', () => {
                    const dialog = document.getElementById('admin-view-as-dialog');
                    if (!dialog) return;
                    dialog.showModal();
                    requestAnimationFrame(() => {
                        const input = dialog.querySelector('[data-select-on-dialog-open]');
                        if (!dialog.open || !(input instanceof HTMLInputElement)) return;
                        input.focus();
                        input.select();
                    });
                });
            </script>
        @endif
    @endif

    @if($publicShopAvailable || $workshopBookings !== [])
        <div x-show="cartOpen" @click.away="cartOpen=false" @keydown.escape.window="$SM.setDataValueWhen($el, 'cartOpen', false, cartOpen)" x-cloak class="fixed inset-0 z-260" aria-labelledby="cart-drawer-title" role="dialog" aria-modal="true">
            <div
                x-show="cartOpen"
                @click="cartOpen=false"
                class="absolute inset-0 bg-black/40 backdrop-blur-sm"
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="transition ease-in duration-300"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
            ></div>
            <div
                x-show="cartOpen"
                class="absolute right-0 top-0 h-full w-md max-w-full bg-white z-270 shadow-2xl p-5 overflow-y-auto"
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0 translate-x-full"
                x-transition:enter-end="opacity-100 translate-x-0"
                x-transition:leave="transition ease-in duration-300"
                x-transition:leave-start="opacity-100 translate-x-0"
                x-transition:leave-end="opacity-0 translate-x-full"
            >
                <div class="flex items-start justify-between gap-4 mb-5">
                    <div>
                        <h2 id="cart-drawer-title" class="text-2xl font-bold text-gray-900">Cart</h2>
                    </div>
                    <x-ui.button size="icon-small" aria-label="Close cart" variant="text" color="secondary" type="button" x-on:click="cartOpen=false" >
                        <i class="fa fa-times" aria-hidden="true"></i>
                    </x-ui.button>
                </div>

                <div x-show="workshopExpiryNotice" x-cloak role="status" class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" x-text="workshopExpiryNotice"></div>
                <template x-for="booking in workshopBookings" :key="booking.url + booking.expires_at + booking.count">
                    <div class="mb-4 rounded-xl border border-sky-200 bg-sky-50 p-4" x-data="$SM.workshopHoldCountdown(booking.expires_at, booking.id)" x-show="remainingSeconds > 0" x-cloak>
                        <div class="mb-2 flex items-center gap-2 font-semibold"><i class="fa-solid fa-ticket text-primary-color" aria-hidden="true"></i> Workshop booking</div>
                        <p class="text-sm font-semibold" x-text="booking.title"></p>
                        <p class="mt-1 text-sm text-gray-600"><span x-text="workshopDisplayCount(booking) + (workshopDisplayCount(booking) === 1 ? ' ticket' : ' tickets')"></span> <span x-text="($SM.get(workshopSelection, 'bookingId') === booking.id || booking.selection_pending) ? 'selected' : 'reserved'"></span> · <span x-text="timeRemaining"></span> remaining</p>
                        <x-ui.button href="#" x-bind:href="booking.url" class="mt-3">Continue booking</x-ui.button>
                    </div>
                </template>
                <div x-show="cartState.is_empty && workshopTicketCount() === 0" x-cloak class="rounded-2xl border border-dashed border-gray-300 bg-gray-50 px-5 py-8 text-center">
                    <div class="text-lg font-semibold text-gray-900">Your cart is empty</div>
                    <p class="mt-2 text-sm text-gray-600">Add a few items from the store and they will appear here.</p>
                    <div class="mt-4">
                        <x-ui.button type="link" href="{{ route('shop.index') }}" x-on:click="cartOpen=false">Browse store</x-ui.button>
                    </div>
                </div>

                <div x-show="!cartState.is_empty" x-cloak>
                    <div x-show="$SM.isArray(cartState.inventory_change_notices) && cartState.inventory_change_notices.length > 0" x-cloak class="mb-4 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">
                        <div class="font-semibold text-amber-900">Stock availability changed</div>
                        <div class="mt-1">Your cart has been updated to match current stock.</div>
                        <div class="mt-3 space-y-2">
                            <template x-for="notice in cartState.inventory_change_notices" :key="('' + (notice.type) + '-' + (notice.key) + '')">
                                <div class="rounded-xl border border-amber-200 bg-white/80 px-3 py-2 text-xs" x-text="notice.message"></div>
                            </template>
                        </div>
                    </div>

                    <div x-show="cartUpdateNotice !== ''" x-cloak class="mb-4 rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900" role="status" x-text="cartUpdateNotice"></div>
                    <div x-show="cartUpdateError !== ''" x-cloak class="mb-4 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert" x-text="cartUpdateError"></div>

                    <div class="space-y-4">
                        <template x-for="line in cartState.lines" :key="line.key">
                            <div class="flex items-start gap-4 rounded-2xl border border-gray-200 p-3">
                                <img :src="line.product.image_url" :alt="line.display_title" class="h-20 w-20 rounded-2xl object-cover bg-gray-100" />
                                <div class="min-w-0 flex-1">
                                    <a :href="line.product.url" class="block font-semibold text-gray-900 hover:text-primary-color" @click="cartOpen=false" x-text="line.product.title"></a>
                                    <div x-show="line.variant_name" class="text-sm text-gray-600" x-text="line.variant_name"></div>
                                    <div class="mt-1 text-sm text-gray-500" x-text="('' + (formatMoney(line.unit_price)) + ' each')"></div>
                                    <div class="mt-3">
                                        <div class="shop-catalog-stepper flex items-center gap-2 rounded border border-gray-300 bg-white">
                                            <x-ui.button variant="plain"
                                                type="button"
                                                class="shop-catalog-stepper-button inline-flex h-9 w-9 p-1 items-center justify-center border-r border-r-gray-300 text-gray-700 transition hover:bg-white hover:text-primary-color disabled:cursor-not-allowed disabled:opacity-40"
                                                x-bind:disabled="busyCartLineKey === line.key"
                                                x-on:click="changeCartQuantity(line.key, $SM.number(line.quantity || 1) - 1, line.max_quantity, null, line.quantity)"
                                            >-</x-ui.button>
                                            <input
                                                type="text"
                                                inputmode="numeric"
                                                pattern="[0-9]*"
                                                autocomplete="off"
                                                :value="line.quantity"
                                                class="shop-catalog-stepper-input h-9 min-w-14 flex-1 border-0 bg-transparent px-0 text-center text-sm font-semibold text-gray-900 focus:outline-none focus:ring-0"
                                                :disabled="busyCartLineKey === line.key"
                                                @input="sanitizeCartQuantityInput($event.target)"
                                                @change="changeCartQuantity(line.key, $event.target.value, line.max_quantity, $event.target, line.quantity)"
                                            />
                                            <x-ui.button variant="plain"
                                                type="button"
                                                class="shop-catalog-stepper-button inline-flex h-9 w-9 p-1 items-center justify-center border-l border-l-gray-300 text-gray-700 transition hover:bg-white hover:text-primary-color disabled:cursor-not-allowed disabled:opacity-40"
                                                x-bind:disabled="busyCartLineKey === line.key || $SM.number(line.quantity || 0) >= $SM.number(line.max_quantity || 99)"
                                                x-on:click="changeCartQuantity(line.key, $SM.number(line.quantity || 0) + 1, line.max_quantity, null, line.quantity)"
                                            >+</x-ui.button>
                                        </div>
                                    </div>
                                </div>
                                <div class="text-right">
                                    <div class="font-semibold text-gray-900" x-text="formatMoney(line.line_price)"></div>
                                    <x-ui.button variant="plain"
                                        type="button"
                                        class="mt-2 text-xs text-red-600 hover:underline disabled:cursor-not-allowed disabled:opacity-40"
                                        x-bind:disabled="busyCartLineKey === line.key"
                                        x-on:click="removeCartLine(line.key)"
                                    >Remove</x-ui.button>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="mt-5 rounded-2xl border border-gray-200 bg-gray-50 p-4 space-y-3 text-sm text-gray-700">
                        <div class="flex items-center justify-between gap-4">
                            <span x-text="'Items (' + (cartState.summary.item_count || 0) + ')' "></span>
                            <span x-text="formatMoney(cartState.summary.subtotal)"></span>
                        </div>
                        <div class="flex items-center justify-between gap-4">
                            <span>Shipping</span>
                            <span x-text="drawerHasShippingPrice() ? ($SM.number(cartState.summary.shipping) === 0 ? 'Free' : formatMoney(cartState.summary.shipping)) : 'TBD'"></span>
                        </div>
                        <div x-show="drawerDiscountAmount() > 0" class="flex items-center justify-between gap-4 text-emerald-700">
                            <span x-text="cartState.summary.coupon_code ? 'Voucher (' + cartState.summary.coupon_code + ')' : 'Discount'"></span>
                            <span x-text="'- ' + formatMoney(drawerDiscountAmount())"></span>
                        </div>
                        <div class="flex items-center justify-between gap-4 text-gray-500">
                            <span>GST included</span>
                            <span x-text="formatMoney(drawerGstAmount())"></span>
                        </div>
                        <div class="border-t border-gray-200 pt-3 flex items-center justify-between gap-4">
                            <span class="text-base font-bold text-gray-900" x-text="drawerHasShippingPrice() ? 'Total' : 'Sub-Total'"></span>
                            <span class="text-right text-xl font-bold text-gray-900" x-text="formatMoney(drawerDisplayedTotal())"></span>
                        </div>
                    </div>

                    <div class="mt-5">
                        <template x-if="!cartUpdateLocked()">
                            <x-ui.button href="{{ route('shop.checkout') }}" class="block" x-on:click="cartOpen=false">Checkout</x-ui.button>
                        </template>
                        <template x-if="cartUpdateLocked()">
                            <x-ui.button variant="plain" type="button" disabled class="inline-flex w-full cursor-not-allowed items-center justify-center rounded-md bg-gray-300 px-8 py-1.5 text-sm font-semibold leading-6 text-gray-600 shadow-sm">Updating cart...</x-ui.button>
                        </template>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <div class="fixed inset-0 z-300 flex items-center justify-center" x-cloak x-show="showSearch" x-on:click="showSearch=false" x-on:keydown.escape.window="showSearch=false">
        <div class="absolute inset-0 backdrop-blur-sm bg-black/40"></div>
        <div class="relative w-full mx-8 max-w-2xl bg-gray-50 p-2 rounded-lg shadow-lg" x-on:click.stop>
            <x-ui.button type="button" variant="plain" size="icon" aria-label="Close site search" class="sm-dialog-close absolute right-1 top-1 rounded-lg text-slate-500" x-on:click="showSearch = false"><i class="fa-solid fa-xmark" aria-hidden="true"></i></x-ui.button>
            <form method="GET" action="{{ route('search.index') }}" class="p-3 sm:p-4" x-on:submit="$SM.validateSearchScopes($el, $event, {{ \Illuminate\Support\Js::encode($isAdmin) }})">
                <div class="mb-3 pr-10">
                    <label for="site-search-query" class="block text-lg font-semibold text-gray-900">Search</label>
                </div>
                <div class="flex">
                    <x-ui.input-control id="site-search-query" x-ref="siteSearchInput" type="search" name="q" placeholder="Search the site" class="min-w-0 flex-1 rounded-r-none" />
                    <x-ui.button type="submit" class="rounded-l-none shrink-0 px-4" aria-label="Search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></x-ui.button>
                </div>
                <x-ui.search-scopes :media="$isAdmin" :finance="$isAdmin" :show-admin-scopes="$isAdmin" :allow-admin-only="$isAdmin" />
            </form>
        </div>
    </div>
</div>

<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    window.shopNavbarConfig = {
        workshopBookings: @js($workshopBookings),
        publicShopAvailable: {{ $publicShopAvailable ? 'true' : 'false' }},
        isAdmin: @js($isAdmin),
        cartOpen: {{ (session('store-cart-open') || session('shop-cart-open')) && $publicShopAvailable ? 'true' : 'false' }},
        cartState: @js($shopCartPayload),
        routes: {
            show: @js(route('shop.cart.show')),
            update: @js(route('shop.cart.update')),
            remove: @js(route('shop.cart.remove')),
            preferences: @js(route('shop.cart.preferences')),
        },
    };

    function shopNavbarController(config) {
        return {
            showSearch: false,
            searchProducts: true,
            searchWorkshops: true,
            isAdmin: Boolean(config.isAdmin),
            searchMedia: Boolean(config.isAdmin),
            searchFinance: Boolean(config.isAdmin),
            searchScopeError: false,
            pageMenuOpen: false,
            userMenuOpen: false,
            publicShopAvailable: Boolean(config.publicShopAvailable),
            workshopBookings: config.workshopBookings || [],
            bookingNow: Date.now(),
            bookingTimer: null,
            workshopExpiryNotice: '',
            workshopUpdateHandler: null,
            workshopSelection: null,
            workshopSelectionHandler: null,
            cartOpen: Boolean(config.cartOpen),
            cartState: config.cartState || {},
            busyCartLineKey: null,
            pendingCartUpdate: null,
            cartUpdateError: '',
            cartUpdateErrorTimer: null,
            cartUpdateNotice: '',
            cartUpdateDebounceTimer: null,
            consolidateShipments: Boolean(config.cartState?.summary?.consolidate_shipments ?? config.cartState?.consolidate_shipments ?? false),
            drawerDeliveryUpdateBusy: false,
            drawerDeliveryUpdateError: '',
            scrollLockY: 0,
            keyboardShortcutHandler: null,

            refreshWorkshopBookings() {
                this.bookingNow = Date.now();
                const expired = this.workshopBookings.filter(booking => Date.parse(booking.expires_at) <= this.bookingNow);
                if (!expired.length) return;

                this.workshopBookings = this.workshopBookings.filter(booking => Date.parse(booking.expires_at) > this.bookingNow);
                this.workshopExpiryNotice = 'Your tickets expired. Please select your workshops again.';
                window.SM?.banner('Workshop tickets expired', this.workshopExpiryNotice, 'warning');
            },

            workshopDisplayCount(booking) {
                return this.workshopSelection?.bookingId === booking.id ? this.workshopSelection.count : booking.count;
            },

            workshopTicketCount() {
                return this.workshopBookings.filter(booking => Date.parse(booking.expires_at) > this.bookingNow)
                    .reduce((count, booking) => count + this.workshopDisplayCount(booking), 0);
            },

            cartCount() {
                return Number(this.cartState?.summary?.item_count || 0) + this.workshopTicketCount();
            },

            setCartState(cart) {
                if (!cart || typeof cart !== 'object') {
                    return;
                }

                this.cartState = cart;
                this.pendingCartUpdate = null;
                this.cartUpdateError = '';
                this.cartUpdateNotice = '';
                this.clearCartUpdateErrorTimer();
                this.clearCartUpdateDebounceTimer();
                this.drawerDeliveryUpdateError = '';
                this.syncDrawerDeliverySelections();
            },

            formatMoney(value) {
                const amount = Number(value || 0);
                return `$${amount.toFixed(2)}`;
            },

            clearCartUpdateErrorTimer() {
                if (this.cartUpdateErrorTimer !== null) {
                    window.clearTimeout(this.cartUpdateErrorTimer);
                    this.cartUpdateErrorTimer = null;
                }
            },

            clearCartUpdateDebounceTimer() {
                if (this.cartUpdateDebounceTimer !== null) {
                    window.clearTimeout(this.cartUpdateDebounceTimer);
                    this.cartUpdateDebounceTimer = null;
                }
            },

            setCartUpdateError(message, durationMs = 12000) {
                this.cartUpdateError = String(message || '').trim();
                this.clearCartUpdateErrorTimer();

                if (this.cartUpdateError === '') {
                    return;
                }

                this.cartUpdateErrorTimer = window.setTimeout(() => {
                    this.cartUpdateError = '';
                    this.cartUpdateErrorTimer = null;
                }, durationMs);
            },

            setCartUpdateNotice(message) {
                this.cartUpdateNotice = String(message || '').trim();
            },

            cartUpdateLocked() {
                return Boolean(this.busyCartLineKey || this.pendingCartUpdate || this.cartUpdateNotice !== '');
            },

            sanitizeCartQuantityInput(input) {
                if (!window.SM?.shopCart) {
                    return;
                }

                window.SM.shopCart.stripNonNumericQuantityInput(input);
            },

            async recoverCartAfterFailedUpdate(message) {
                this.setCartUpdateNotice('Checking cart...');

                await new Promise((resolve) => {
                    window.setTimeout(resolve, 1200);
                });

                try {
                    await window.SM.shopCart.refresh(this.cartState?.shipping_country || 'Australia', {
                        showError: false,
                    });
                    this.setCartUpdateNotice('');
                    return true;
                } catch (_error) {
                    this.setCartUpdateNotice('');
                    this.setCartUpdateError(message);
                    return false;
                }
            },

            async submitPendingCartQuantityUpdate() {
                if (!this.pendingCartUpdate || this.busyCartLineKey || !window.SM?.shopCart) {
                    return;
                }

                const pending = this.pendingCartUpdate;
                this.pendingCartUpdate = null;
                this.clearCartUpdateDebounceTimer();
                this.busyCartLineKey = pending.lineKey;

                try {
                    await window.SM.shopCart.updateQuantity(pending.lineKey, pending.quantity, {
                        max: pending.maxQuantity,
                        shippingCountry: this.cartState?.shipping_country || 'Australia',
                        showNotice: false,
                        showError: false,
                    });
                    this.setCartUpdateNotice('');
                } catch (error) {
                    await this.recoverCartAfterFailedUpdate(error?.message || 'Unable to update the cart right now.');
                } finally {
                    this.busyCartLineKey = null;
                    if (!this.pendingCartUpdate) {
                        this.clearCartUpdateDebounceTimer();
                    }
                }
            },

            hasOpenOverlay() {
                return Boolean(this.showSearch || this.pageMenuOpen || this.userMenuOpen || this.cartOpen);
            },

            syncScrollLock() {
                const root = document.documentElement;
                const body = document.body;

                if (!root || !body) {
                    return;
                }

                if (this.hasOpenOverlay()) {
                    if (body.dataset.smScrollLocked === 'true') {
                        return;
                    }

                    this.scrollLockY = window.scrollY || window.pageYOffset || 0;
                    body.dataset.smScrollLocked = 'true';
                    root.style.overflow = 'hidden';
                    body.style.position = 'fixed';
                    body.style.top = `-${this.scrollLockY}px`;
                    body.style.left = '0';
                    body.style.right = '0';
                    body.style.width = '100%';
                    body.style.overflow = 'hidden';

                    return;
                }

                if (body.dataset.smScrollLocked !== 'true') {
                    return;
                }

                const topOffset = Number.parseInt(body.style.top || '0', 10);
                const scrollY = Number.isFinite(topOffset) ? Math.abs(topOffset) : this.scrollLockY;

                delete body.dataset.smScrollLocked;
                root.style.overflow = '';
                body.style.position = '';
                body.style.top = '';
                body.style.left = '';
                body.style.right = '';
                body.style.width = '';
                body.style.overflow = '';
                window.scrollTo(0, scrollY);
            },

            drawerSubtotalAmount() {
                const subtotal = Number(this.cartState?.summary?.subtotal || 0);
                const discount = this.drawerDiscountAmount();

                return Math.max(0, subtotal - discount);
            },

            drawerDiscountAmount() {
                if (!this.drawerHasShippingPrice() && this.cartState?.summary?.coupon_type === 'free_shipping') {
                    return 0;
                }

                return Number(this.cartState?.summary?.discount || 0);
            },

            drawerHasShippingPrice() {
                const summary = this.cartState?.summary;
                const shipping = summary?.shipping;

                return Boolean(summary?.can_checkout)
                    && !Boolean(summary?.shipping_quote?.requires_manual_quote)
                    && shipping !== null
                    && shipping !== undefined
                    && Number.isFinite(Number(shipping));
            },

            drawerDisplayedTotal() {
                if (this.drawerHasShippingPrice()) {
                    return Number(this.cartState?.summary?.total || 0);
                }

                return this.drawerSubtotalAmount();
            },

            drawerGstAmount() {
                if (this.drawerHasShippingPrice()) {
                    return Number(this.cartState?.summary?.gst || 0);
                }

                const itemGst = Number(this.cartState?.summary?.item_gst || 0);
                const discountGst = this.cartState?.summary?.coupon_type === 'free_shipping'
                    ? 0
                    : Number(this.cartState?.summary?.discount_gst || 0);

                return Math.max(0, itemGst - discountGst);
            },

            currentShippingMethodCode() {
                return String(this.cartState?.summary?.shipping_method_code || this.cartState?.shipping_method_code || '').trim();
            },

            currentShippingMethodIsPickup() {
                const currentCode = this.currentShippingMethodCode();
                const methods = Array.isArray(this.cartState?.summary?.shipping_methods)
                    ? this.cartState.summary.shipping_methods
                    : [];
                const currentMethod = methods.find((method) => String(method?.code || '') === currentCode);

                return Boolean(currentMethod?.is_pickup || this.cartState?.summary?.shipping_quote?.is_pickup);
            },

            syncDrawerDeliverySelections() {
                if (!this.showDrawerConsolidationToggle() || this.currentShippingMethodIsPickup()) {
                    this.consolidateShipments = false;
                    return;
                }

                this.consolidateShipments = Boolean(this.cartState?.summary?.consolidate_shipments);
            },

            showDrawerConsolidationToggle() {
                return Boolean(this.cartState?.summary?.shipping_quote?.offers_consolidation) && !this.currentShippingMethodIsPickup();
            },

            showDrawerShipmentBreakdown() {
                const shipments = this.cartState?.summary?.shipping_quote?.shipments;

                return Array.isArray(shipments)
                    && shipments.length > 0
                    && (
                        Boolean(this.cartState?.summary?.shipping_quote?.split_shipments)
                        || Boolean(this.cartState?.summary?.shipping_quote?.consolidate_shipments)
                    );
            },

            drawerShipmentSummary(shipment) {
                if (!shipment || typeof shipment !== 'object') {
                    return '';
                }

                const parts = [String(shipment.title || '').trim()];

                if (String(shipment.dispatch_label || '').trim() !== '') {
                    parts.push(String(shipment.dispatch_label).trim());
                }

                if (String(shipment.delivery_estimate_label || '').trim() !== '') {
                    parts.push(`ETA ${String(shipment.delivery_estimate_label).trim()}`);
                }

                return parts.filter((part) => part !== '').join(' · ');
            },

            drawerConsolidationStatus() {
                const shipmentCount = Number(this.cartState?.summary?.shipping_quote?.shipment_count || 0);

                if (!this.showDrawerConsolidationToggle()) {
                    return '';
                }

                if (Boolean(this.cartState?.summary?.shipping_quote?.consolidate_shipments)) {
                    return 'This order is set to wait so everything ships together once all items are available.';
                }

                if (shipmentCount > 1) {
                    return `Currently split into ${shipmentCount} shipments. The later shipment adds ${this.formatMoney(this.cartState?.summary?.shipping_quote?.second_shipment_charge_amount || 0)} in extra shipping.`;
                }

                return `A later shipment currently adds ${this.formatMoney(this.cartState?.summary?.shipping_quote?.second_shipment_charge_amount || 0)} in extra shipping.`;
            },

            openSearchOverlay(scope = 'all') {
                this.searchProducts = true;
                this.searchWorkshops = scope !== 'store';
                this.searchMedia = this.isAdmin;
                this.searchFinance = this.isAdmin;
                this.searchScopeError = false;
                this.pageMenuOpen = false;
                this.userMenuOpen = false;
                this.cartOpen = false;
                this.showSearch = true;
            },

            async updateDrawerDeliveryPreferences() {
                if (this.drawerDeliveryUpdateBusy || !window.SM?.shopCart) {
                    return;
                }

                if (this.currentShippingMethodIsPickup()) {
                    this.consolidateShipments = false;
                }

                this.drawerDeliveryUpdateBusy = true;
                this.drawerDeliveryUpdateError = '';

                try {
                    await window.SM.shopCart.updatePreferences({
                        shippingMethodCode: this.currentShippingMethodCode(),
                        consolidateShipments: this.consolidateShipments,
                        shippingCountry: this.cartState?.shipping_country || 'Australia',
                        showNotice: false,
                    });
                } catch (error) {
                    this.drawerDeliveryUpdateError = error?.message || 'Unable to update shipping right now.';
                } finally {
                    this.drawerDeliveryUpdateBusy = false;
                }
            },

            openCartDrawer() {
                if (!this.publicShopAvailable && this.workshopTicketCount() === 0) {
                    return;
                }

                this.pageMenuOpen = false;
                this.userMenuOpen = false;
                this.showSearch = false;
                this.cartOpen = true;
            },

            async changeCartQuantity(lineKey, nextQuantity, maxQuantity = 99, input = null, currentQuantity = 1) {
                if (this.busyCartLineKey || !window.SM?.shopCart) {
                    return;
                }

                const update = window.SM.shopCart.prepareQuantityUpdate(nextQuantity, {
                    input,
                    max: maxQuantity,
                    fallbackQuantity: currentQuantity,
                });
                if (!update.shouldSubmit) {
                    if (this.pendingCartUpdate && this.pendingCartUpdate.lineKey === lineKey) {
                        this.pendingCartUpdate = null;
                        this.clearCartUpdateDebounceTimer();
                        this.setCartUpdateNotice('');
                    }
                    return;
                }

                if (this.pendingCartUpdate && this.pendingCartUpdate.lineKey !== lineKey) {
                    return;
                }

                this.cartUpdateError = '';
                this.clearCartUpdateErrorTimer();
                this.pendingCartUpdate = {
                    lineKey,
                    quantity: update.quantity,
                    maxQuantity,
                };
                this.clearCartUpdateDebounceTimer();
                this.cartUpdateDebounceTimer = window.setTimeout(() => {
                    this.submitPendingCartQuantityUpdate();
                }, 500);
            },

            async removeCartLine(lineKey) {
                if (this.busyCartLineKey || !window.SM?.shopCart) {
                    return;
                }

                this.pendingCartUpdate = null;
                this.clearCartUpdateDebounceTimer();
                this.busyCartLineKey = lineKey;
                this.cartUpdateError = '';
                this.clearCartUpdateErrorTimer();
                try {
                    await window.SM.shopCart.removeLine(lineKey, {
                        shippingCountry: this.cartState?.shipping_country || 'Australia',
                        showNotice: false,
                        showError: false,
                    });
                    this.setCartUpdateNotice('');
                } catch (error) {
                    await this.recoverCartAfterFailedUpdate(error?.message || 'Unable to update the cart right now.');
                } finally {
                    this.busyCartLineKey = null;
                }
            },

            destroy() {
                if (this.bookingTimer) clearInterval(this.bookingTimer);
                window.removeEventListener('workshop-cart-updated', this.workshopUpdateHandler);
                window.removeEventListener('workshop-selection-updated', this.workshopSelectionHandler);
            },

            init() {
                this.workshopSelectionHandler = event => { this.workshopSelection = event.detail; };
                window.addEventListener('workshop-selection-updated', this.workshopSelectionHandler);
                this.workshopUpdateHandler = event => {
                    this.workshopSelection = null;
                    this.workshopBookings = event.detail;
                    if (this.workshopBookings.length) this.workshopExpiryNotice = '';
                    this.refreshWorkshopBookings();
                };
                window.addEventListener('workshop-cart-updated', this.workshopUpdateHandler);
                this.refreshWorkshopBookings();
                this.bookingTimer = setInterval(() => this.refreshWorkshopBookings(), 1000);
                this.$watch('showSearch', (isOpen) => {
                    this.syncScrollLock();
                    if (!isOpen) return;

                    requestAnimationFrame(() => requestAnimationFrame(() => {
                        const input = this.$refs.siteSearchInput;
                        if (!input) return;
                        input.focus({ preventScroll: true });
                        if (typeof input.select === 'function') input.select();
                        if (input.setSelectionRange) input.setSelectionRange(0, input.value.length);
                    }));
                });
                this.$watch('pageMenuOpen', isOpen => {
                    this.syncScrollLock();
                    if (isOpen) {
                        this.$nextTick(() => this.$el.querySelector('[data-sidebar-search] input[name="q"]')?.focus());
                    } else {
                        this.$el.querySelector('[data-sidebar-search] input[name="q"]')?.blur();
                    }
                });
                this.$watch('userMenuOpen', () => this.syncScrollLock());
                this.$watch('cartOpen', () => this.syncScrollLock());
                this.syncScrollLock();

                if (window.SM?.shopCart) {
                    window.SM.shopCart.configure({
                        showUrl: config.routes.show,
                        updateUrl: config.routes.update,
                        removeUrl: config.routes.remove,
                        preferencesUrl: config.routes.preferences,
                        initialState: config.cartState,
                    });
                    window.SM.shopCart.subscribe((cart) => this.setCartState(cart));
                }

                window.addEventListener('shop-cart-open', () => {
                    this.openCartDrawer();
                });

            },
        };
    }

    window.SM.shopNavbarController = shopNavbarController;
    window.SM.shopNavbarConfig = window.shopNavbarConfig;
</script>
