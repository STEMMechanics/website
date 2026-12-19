<section id="stemcraft-downloads" class="mt-8 rounded-2xl border border-gray-200 bg-white p-5" aria-labelledby="stemcraft-downloads-title">
    <h2 id="stemcraft-downloads-title" class="text-lg font-bold text-gray-900">STEMCraft downloads</h2>
    <p class="mb-4 mt-1 text-sm text-slate-600">Put reviewed exports in the private archive folder. A ZIP only becomes public after you select Publish download.</p>

    @if($publishedFiles->isNotEmpty())
        <ul class="mb-5 divide-y divide-slate-200 border-y border-slate-200">
            @foreach($publishedFiles as $item)
                @php($archive = $item['archive'])
                <li class="flex flex-wrap items-center justify-between gap-2 py-3">
                    <div>
                        <p class="font-semibold">{{ $archive->title }}</p>
                        <p class="text-sm text-slate-600">{{ $archive->filename }} · {{ $archive->edition }} {{ $archive->version }}</p>
                        @if($item['available'])
                            <a class="link text-sm" href="{{ route('minecraft.archive.download', ['filename' => $archive->filename]) }}">Published download</a>
                            @if($archive->magnet_uri)
                                <span class="text-sm text-slate-600">· Torrent link published</span>
                            @endif
                        @else
                            <p class="text-sm text-amber-800">Unavailable: the ZIP is missing or has changed.</p>
                        @endif
                    </div>
                    <form method="POST" action="{{ route('admin.site_option.end-of-days.downloads.unpublish', $archive) }}">
                        @csrf
                        @method('DELETE')
                        <x-ui.button color="outline" type="submit">Unpublish</x-ui.button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif

    @if(! $archiveFolderReady)
        <p class="text-sm text-amber-800">The private archive folder is missing or not readable by the website.</p>
    @elseif($unpublishedFiles === [])
        <p class="text-sm text-slate-600">No unpublished ZIPs in the private archive folder.</p>
    @else
        <form method="POST" action="{{ route('admin.site_option.end-of-days.downloads.publish') }}">
            @csrf
            <div class="grid gap-x-5 sm:grid-cols-2">
                <x-ui.select name="filename" label="Archive ZIP" required>
                    <option value="">Select a ZIP</option>
                    @foreach($unpublishedFiles as $filename)
                        <option value="{{ $filename }}" @selected(old('filename') === $filename)>{{ $filename }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.input name="title" label="Download title" :value="old('title')" maxlength="120" required />
                <x-ui.select name="edition" label="Minecraft edition" required>
                    <option value="Java" @selected(old('edition') === 'Java')>Java</option>
                    <option value="Bedrock" @selected(old('edition') === 'Bedrock')>Bedrock</option>
                </x-ui.select>
                <x-ui.input name="version" label="Minecraft version" :value="old('version')" maxlength="40" required />
            </div>
            <x-ui.input name="magnet_uri" label="Torrent magnet link (optional)" :value="old('magnet_uri')" maxlength="2048" />
            <x-ui.checkbox name="reviewed" label="I’ve checked the ZIP for private data and it’s ready to share publicly." value="1" required />
            <x-ui.button type="submit">Publish download</x-ui.button>
        </form>
    @endif
</section>
