@php($hasSearch = trim((string) $search) !== '')
@php($isAdmin = (bool) (auth()->user()?->isAdmin() ?? false))
@php($searchScopeLabel = $isAdmin ? 'media, quotes, invoices, expenses, workshops and store products' : ($storeSearchEnabled && $searchProducts ? ($searchWorkshops ? 'workshops and store products' : 'store products') : 'workshops'))

<x-layout
    :title="$hasSearch ? ('Search: ' . $search) : 'Search'"
    :description="$hasSearch ? ('Search results for ' . $search) : ('Search ' . $searchScopeLabel . ' across STEMMechanics')"
    :canonical="route('search.index', $hasSearch ? ['q' => $search] : [])"
    :noindex="true"
>
    <x-mast title="Search" :description="$hasSearch ? ('Results for \"' . $search . '\"') : ('Search ' . $searchScopeLabel . ' across the site')" />
    <x-container class="py-8">
        <x-ui.dynamic-list name="search">

        <div x-data="{ searchProducts: {{ \Illuminate\Support\Js::encode($searchProducts) }}, searchWorkshops: {{ \Illuminate\Support\Js::encode($searchWorkshops) }}, searchMedia: {{ \Illuminate\Support\Js::encode($searchMedia) }}, searchFinance: {{ \Illuminate\Support\Js::encode($searchFinance) }}, searchScopeError: {{ \Illuminate\Support\Js::encode($searchScopeError) }} }">
        <section class="mb-8 rounded-2xl border border-gray-200 bg-gray-50 p-4 sm:p-6">
            <form method="GET" action="{{ route('search.index') }}" x-ref="searchForm" x-on:submit="$SM.validateSearchAndOpenFilters($el, $event, {{ \Illuminate\Support\Js::encode($isAdmin) }})">
                <label for="results-search-query" class="sr-only">Search the site</label>
                <div class="flex items-center gap-2 sm:gap-3">
                    <div class="relative min-w-0 flex-1">
                        <x-ui.input-control id="results-search-query" type="search" name="q" :value="$search" placeholder="Search the site" class="min-h-11 pr-11!" />
                        <x-ui.button variant="plain" type="submit" class="absolute inset-y-0 right-0 flex w-11 items-center justify-center text-slate-500 hover:text-primary-color" aria-label="Search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></x-ui.button>
                    </div>
                    <x-ui.button color="outline" class="h-11 shrink-0 rounded-lg px-3 sm:px-4" data-open-dialog="search-filters" aria-haspopup="dialog"><i class="fa-solid fa-filter hidden sm:inline sm:mr-2" aria-hidden="true"></i>Filters</x-ui.button>
                    <x-ui.button color="outline" class="h-11 shrink-0 rounded-lg px-3 sm:px-4" data-open-dialog="search-sort" aria-haspopup="dialog"><i class="fa-solid fa-arrow-down-short-wide hidden sm:inline sm:mr-2" aria-hidden="true"></i>Sort<i class="fa-solid fa-chevron-down ml-2 text-xs" aria-hidden="true"></i></x-ui.button>
                </div>
                <x-ui.list-dialog id="search-filters" title="Filter results">
                    <div class="space-y-5 p-5">
                        <div>
                            <h3 class="font-semibold text-gray-900">Search in</h3>
                            <x-ui.search-scopes :products="$searchProducts" :workshops="$searchWorkshops" :media="$searchMedia" :finance="$searchFinance" :show-admin-scopes="$isAdmin" :allow-admin-only="$isAdmin" />
                            @if(!$storeSearchEnabled)
                                <p x-show="searchProducts" class="mt-3 text-sm text-gray-600">Store search is currently unavailable.</p>
                            @endif
                        </div>
                        @if($storeSearchEnabled)
                            @include('search.partials.filters', ['scope' => 'search_products', 'selection' => 'searchProducts', 'enabled' => $searchProducts, 'title' => 'Store filters', 'description' => 'store products'])
                        @endif
                        @include('search.partials.filters', ['scope' => 'search_workshops', 'selection' => 'searchWorkshops', 'enabled' => $searchWorkshops, 'title' => 'Workshop filters', 'description' => 'workshops'])
                        @if($isAdmin)
                            <fieldset class="min-w-0 rounded-xl border border-gray-200 bg-white p-4" x-show="searchMedia" x-bind:disabled="!searchMedia" @disabled(!$searchMedia)>
                                <legend class="px-1 font-semibold text-gray-900">Media filters</legend>
                                <p class="mb-4 text-sm text-gray-500">These controls apply only to Media results.</p>
                                <div class="grid gap-4 sm:grid-cols-2">
                                    <x-ui.select data-search-filter id="media_type" name="media_type" label="File type" class="mb-0">
                                        <option value="" @selected(!request('media_type'))>Any type</option>
                                        <option value="image" @selected(request('media_type') === 'image')>Images</option>
                                        <option value="video" @selected(request('media_type') === 'video')>Videos</option>
                                        <option value="audio" @selected(request('media_type') === 'audio')>Audio</option>
                                        <option value="pdf" @selected(request('media_type') === 'pdf')>PDFs</option>
                                        <option value="other" @selected(request('media_type') === 'other')>Other files</option>
                                    </x-ui.select>
                                    <x-ui.select data-search-filter id="media_visibility" name="media_visibility" label="Visibility" class="mb-0">
                                        <option value="" @selected(!request('media_visibility'))>Any visibility</option>
                                        <option value="public" @selected(request('media_visibility') === 'public')>Public</option>
                                        <option value="protected" @selected(request('media_visibility') === 'protected')>Protected</option>
                                        <option value="private" @selected(request('media_visibility') === 'private')>Private</option>
                                    </x-ui.select>
                                </div>
                            </fieldset>
                            <fieldset class="min-w-0 rounded-xl border border-gray-200 bg-white p-4" x-show="searchFinance" x-bind:disabled="!searchFinance" @disabled(!$searchFinance)>
                                <legend class="px-1 font-semibold text-gray-900">Finance filters</legend>
                                <p class="mb-4 text-sm text-gray-500">These controls apply only to quote, invoice, and expense results.</p>
                                <div class="grid gap-4 sm:grid-cols-2">
                                    <x-ui.select data-search-filter id="finance_type" name="finance_type" label="Record type" class="mb-0">
                                        <option value="" @selected(!request('finance_type'))>Quotes, invoices and expenses</option>
                                        <option value="quote" @selected(request('finance_type') === 'quote')>Quotes</option>
                                        <option value="invoice" @selected(request('finance_type') === 'invoice')>Invoices</option>
                                        <option value="expense" @selected(request('finance_type') === 'expense')>Expenses</option>
                                    </x-ui.select>
                                </div>
                            </fieldset>
                        @endif
                    </div>
                    <div class="sm-dialog-footer">
                        <x-ui.button color="outline" x-on:click="$SM.clearSearchFilters($refs.searchForm)">Clear filters</x-ui.button>
                        <x-ui.button type="submit">Apply filters</x-ui.button>
                    </div>
                </x-ui.list-dialog>
                <x-ui.list-dialog id="search-sort" title="Sort results" kind="sort">
                    <div class="space-y-5 p-5">
                        @if($storeSearchEnabled)
                            @include('search.partials.sort', ['scope' => 'search_products', 'selection' => 'searchProducts', 'enabled' => $searchProducts, 'title' => 'Store products'])
                        @endif
                        @include('search.partials.sort', ['scope' => 'search_workshops', 'selection' => 'searchWorkshops', 'enabled' => $searchWorkshops, 'title' => 'Workshops'])
                        @if($isAdmin)
                            <fieldset x-show="searchMedia" x-bind:disabled="!searchMedia" @disabled(!$searchMedia)>
                                <legend class="mb-3 font-semibold text-gray-900">Media</legend>
                                <x-ui.select name="media_sort" label="Sort by" aria-label="Media sort by" class="mb-0">
                                    <option value="newest" @selected(request('media_sort', 'newest') === 'newest')>Newest first</option>
                                    <option value="oldest" @selected(request('media_sort') === 'oldest')>Oldest first</option>
                                    <option value="name" @selected(request('media_sort') === 'name')>Name A–Z</option>
                                    <option value="filename" @selected(request('media_sort') === 'filename')>Filename A–Z</option>
                                </x-ui.select>
                            </fieldset>
                            <fieldset x-show="searchFinance" x-bind:disabled="!searchFinance" @disabled(!$searchFinance)>
                                <legend class="mb-3 font-semibold text-gray-900">Finance records</legend>
                                <x-ui.select name="finance_sort" label="Sort by" aria-label="Finance records sort by" class="mb-0">
                                    <option value="newest" @selected(request('finance_sort', 'newest') === 'newest')>Newest first</option>
                                    <option value="oldest" @selected(request('finance_sort') === 'oldest')>Oldest first</option>
                                    <option value="number_asc" @selected(request('finance_sort') === 'number_asc')>Reference A–Z</option>
                                    <option value="number_desc" @selected(request('finance_sort') === 'number_desc')>Reference Z–A</option>
                                </x-ui.select>
                            </fieldset>
                        @endif
                        <p x-show="!searchProducts && !searchWorkshops && !(searchMedia || searchFinance)" class="text-sm text-gray-600">Select a search area to choose its sort order.</p>
                    </div>
                    <div class="sm-dialog-footer"><x-ui.button color="outline" data-close-dialog>Cancel</x-ui.button><x-ui.button type="submit">Apply sort</x-ui.button></div>
                </x-ui.list-dialog>
            </form>
        </section>

        @if($searchScopeError)
            <p class="text-sm text-gray-600">{{ $isAdmin ? 'Select at least one search area in Filters.' : 'Choose Store or Workshops in Filters to include public results.' }}</p>
        @elseif(!$hasSearch)
            <section class="rounded-3xl border border-dashed border-gray-300 bg-gray-50 px-6 py-10">
                <x-none-found
                    title="Start a new search"
                    :message="'Use the search bar above to find '.$searchScopeLabel.' across the site.'"
                    search=""
                />
            </section>
        @else
            @if($isAdmin && $searchMedia)
                <section class="mb-8 rounded-3xl border border-gray-200 bg-gray-50 p-4 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <h2 class="my-1 text-2xl font-bold">Media</h2>
                        <div class="text-sm text-gray-500">{{ number_format($adminMedia->count()) }} results</div>
                    </div>
                    @if($adminMedia->isEmpty())
                        <p class="mt-4 text-sm text-gray-600">No media matched this search.</p>
                    @else
                        <div class="mt-4 divide-y divide-gray-200 rounded-xl border border-gray-200 bg-white">
                            @foreach($adminMedia as $media)
                                <a href="{{ route('admin.media.edit', $media) }}" class="flex items-center gap-3 p-3 first:rounded-t-xl last:rounded-b-xl hover:bg-sky-50 sm:p-4">
                                    <i class="fa-solid fa-photo-film w-5 shrink-0 text-center text-slate-500" aria-hidden="true"></i>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate font-semibold text-gray-900">{{ $media->title ?: $media->name }}</span>
                                        <span class="block truncate text-sm text-gray-600">{{ $media->name }} · {{ $media->file_type }}</span>
                                    </span>
                                    <i class="fa-solid fa-chevron-right text-xs text-gray-400" aria-hidden="true"></i>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </section>

            @endif

            @if($isAdmin && $searchFinance)
                <section class="mb-8 rounded-3xl border border-gray-200 bg-gray-50 p-4 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <h2 class="my-1 text-2xl font-bold">Quotes, invoices and expenses</h2>
                        <div class="text-sm text-gray-500">{{ number_format($adminFinance->count()) }} results</div>
                    </div>
                    @if($adminFinance->isEmpty())
                        <p class="mt-4 text-sm text-gray-600">No finance records matched this search.</p>
                    @else
                        <div class="mt-4 divide-y divide-gray-200 rounded-xl border border-gray-200 bg-white">
                            @foreach($adminFinance as $result)
                                <a href="{{ $result['url'] }}" class="flex items-center gap-3 p-3 first:rounded-t-xl last:rounded-b-xl hover:bg-sky-50 sm:p-4">
                                    <x-ui.badge :color="$result['kind'] === 'Quote' ? 'purple' : ($result['kind'] === 'Invoice' ? 'sky' : 'emerald')" size="xs" class="w-20">{{ $result['kind'] }}</x-ui.badge>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate font-semibold text-gray-900">{{ $result['number'] }}</span>
                                        <span class="block truncate text-sm text-gray-600">{{ $result['customer'] }} · {{ $result['status'] }}</span>
                                        <span class="block truncate text-xs text-gray-500">{{ $result['match'] }}</span>
                                    </span>
                                    <i class="fa-solid fa-chevron-right text-xs text-gray-400" aria-hidden="true"></i>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif

            @if($storeSearchEnabled && $searchProducts)
                <section x-show="searchProducts" class="mb-8 rounded-3xl border border-gray-200 bg-gray-50 p-4 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <h2 class="text-2xl font-bold my-1">Store Products</h2>
                        <div class="text-sm text-gray-500">
                            {{ number_format((int) $products->total()) }} results
                        </div>
                    </div>
                    @if(!$products->isEmpty())
                        @include('search.partials.store-products', [
                            'products' => $products,
                            'cartPayload' => $cartPayload,
                            'isAdmin' => $isAdmin,
                            'bestSellerProductIds' => $bestSellerProductIds,
                        ])
                    @else
                        <p class="mt-4 text-sm text-gray-600">No store products matched this search.</p>
                    @endif
                </section>
            @endif

            @if($searchWorkshops)
            <section x-show="searchWorkshops" class="bg-gray-50 rounded-3xl border border-gray-200 p-4 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <h2 class="text-2xl font-bold my-1">Workshops</h2>
                        <div class="text-sm text-gray-500">
                            {{ number_format((int) $workshops->total()) }} results
                        </div>
                    </div>
                    @if(!$workshops->isEmpty())
                        <x-container data-list-results class="mt-4" inner-class="grid md:grid-cols-2 lg:grid-cols-3 gap-8 w-full">
                            @foreach ($workshops as $workshop)
                                <x-panel-workshop :workshop="$workshop" />
                            @endforeach
                        </x-container>
                        <x-container>
                            {{ $workshops->appends(request()->except('workshop'))->links('', ['pageName' => 'workshop']) }}
                        </x-container>
                    @else
                        <p class="mt-4 text-sm text-gray-600">No workshops matched this search.</p>
                    @endif
                </section>
            @endif

        @endif

        </div>
        </x-ui.dynamic-list>
    </x-container>
</x-layout>
