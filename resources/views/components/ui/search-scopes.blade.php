@props(['products' => true, 'workshops' => true, 'media' => false, 'finance' => false, 'showAdminScopes' => false, 'autoSubmit' => false, 'allowAdminOnly' => false])
<fieldset class="mt-3" x-on:change="$SM.validateSearchScopeChange($el, {{ $autoSubmit ? 'true' : 'false' }}, {{ $allowAdminOnly ? 'true' : 'false' }})">
    <input type="hidden" name="include_products" value="{{ $products ? 1 : 0 }}" x-bind:value="searchProducts ? 1 : 0">
    <input type="hidden" name="include_workshops" value="{{ $workshops ? 1 : 0 }}" x-bind:value="searchWorkshops ? 1 : 0">
    @if($showAdminScopes)
        <input type="hidden" name="include_media" value="{{ $media ? 1 : 0 }}" x-bind:value="searchMedia ? 1 : 0">
        <input type="hidden" name="include_finance" value="{{ $finance ? 1 : 0 }}" x-bind:value="searchFinance ? 1 : 0">
    @endif
    <div class="flex flex-wrap gap-x-6 gap-y-3 items-center">
        <x-ui.checkbox :id="'search-products-'.Str::uuid()" label="Store" :checked="$products" x-model="searchProducts" noWrapper inline />
        <x-ui.checkbox :id="'search-workshops-'.Str::uuid()" label="Workshops" :checked="$workshops" x-model="searchWorkshops" noWrapper inline />
        @if($showAdminScopes)
            <x-ui.checkbox :id="'search-media-'.Str::uuid()" label="Media" :checked="$media" x-model="searchMedia" noWrapper inline />
            <x-ui.checkbox :id="'search-finance-'.Str::uuid()" label="Quotes and invoices" :checked="$finance" x-model="searchFinance" noWrapper inline />
        @endif
        <p role="alert" class="text-sm text-red-700" x-show="searchScopeError" x-cloak>{{ $showAdminScopes ? 'Select at least one search area.' : 'Choose Store or Workshops to include public results.' }}</p>
    </div>
</fieldset>
