<x-layout>
    <x-admin.settings-mast active="end-of-days" title="End of Days" />
    <x-container class="py-5 sm:py-8" inner-class="max-w-[1000px]">
        <p class="mb-5 text-sm text-slate-600">Edit the farewell homepage and Minecraft archive. Saving text does not enable End of Days or publish any downloads.</p>
        <form method="POST" action="{{ route('admin.site_option.end-of-days.update') }}">
            @csrf
            @method('PUT')
            <div class="grid gap-6 lg:grid-cols-2">
                @foreach($groups as $title => $fields)
                    <fieldset class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5">
                        <legend class="px-2 text-lg font-bold text-gray-900">{{ $title }}</legend>
                        @foreach($fields as $name => $field)
                            <x-ui.input
                                :type="$field['type']"
                                :name="$name"
                                :label="$field['label']"
                                :value="old($name, $copy[$name])"
                                :maxlength="$field['max']"
                                :required="$field['required'] ?? false"
                                rows="3"
                            />
                        @endforeach
                    </fieldset>
                @endforeach
            </div>
            <x-ui.editor-actions>
                <x-ui.button type="submit">Save page text</x-ui.button>
            </x-ui.editor-actions>
        </form>
        @include('admin.site-option.stemcraft-downloads')
    </x-container>
</x-layout>
