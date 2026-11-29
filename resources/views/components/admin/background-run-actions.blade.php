<div class="flex flex-wrap items-center justify-end gap-2">
    <a x-show="run.download_url" x-bind:href="run.download_url" x-bind:download="run.download_name" x-bind:title="downloadLabel(run)" class="inline-flex items-center gap-1 rounded-md border border-slate-300 px-2 py-1 text-xs font-normal text-slate-700 hover:bg-slate-50">
        <i class="fa-solid fa-download text-[10px]" aria-hidden="true"></i> Download ZIP
    </a>
    <button x-show="run.archive_prepare_url" x-bind:disabled="isPreparingZip(run.id)" type="button" x-on:click="prepareZip(run.id)" class="inline-flex items-center gap-1 rounded-md border border-slate-300 px-2 py-1 text-xs font-normal text-slate-700 hover:bg-slate-50 disabled:cursor-wait disabled:opacity-60">
        <i class="fa-solid fa-download text-[10px]" aria-hidden="true"></i> <span x-text="isPreparingZip(run.id) ? 'Preparing ZIP…' : 'Prepare ZIP'">Prepare ZIP</span>
    </button>
    <button x-show="run.finished" type="button" x-on:click="returnToPage(run.id)" class="inline-flex items-center gap-1 rounded-md bg-slate-900 px-2 py-1 text-xs font-normal text-white hover:bg-slate-800">
        <i class="fa-solid fa-arrow-up-right-from-square text-[10px]" aria-hidden="true"></i> Return to page
    </button>
</div>
