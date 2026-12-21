@if(auth()->user()?->isAdmin() && ! request()->routeIs('security.mfa.*'))
    <div
        id="sm-background-run-notice"
        x-data="smBackgroundRunNotice($el)"
        x-show="hasNotice()"
        x-cloak
        data-status-url="{{ route('admin.server.background-runs') }}"
        data-dismiss-url="{{ route('admin.server.background-runs.dismiss', ['backupRun' => '__RUN_ID__']) }}"
        class="pointer-events-none fixed left-4 right-4 z-[3200] mx-auto max-w-md"
        style="top: var(--sm-background-run-top, 5rem)"
        aria-live="polite"
    >
        <section x-show="currentRun()" data-background-run-card class="pointer-events-auto overflow-hidden rounded-xl border border-sky-200 bg-white text-sm shadow-lg" aria-label="Background operation">
            <div class="relative flex items-start gap-3 px-4 py-3 pr-10">
                <div class="min-w-0 flex-1">
                    <div class="truncate font-semibold leading-5 text-slate-900" data-background-run-title>Background operation</div>
                    <p class="mt-1 truncate text-xs leading-4 text-slate-600" data-background-run-message>Checking progress…</p>
                </div>
                <button type="button" x-on:click="dismiss()" class="absolute right-2 top-2 inline-flex h-7 w-7 items-center justify-center rounded-full text-slate-400 transition hover:bg-slate-100 hover:text-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-500" x-bind:aria-label="currentRun() && currentRun().finished ? 'Dismiss completed notification' : 'Hide all active progress'" x-bind:title="currentRun() && currentRun().finished ? 'Dismiss completed notification' : 'Hide all active progress'">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>
            <div x-show="currentRun() && !currentRun().finished" class="mx-4 mb-3 h-3 overflow-hidden rounded-full bg-sky-100" role="progressbar" aria-label="Background operation progress" aria-valuemin="0" aria-valuemax="100" x-bind:aria-valuenow="currentRun() ? currentRun().progress : 0">
                <div class="h-full rounded-full bg-sky-600 sm-progress-flow transition-[width] duration-700" style="width: 0%" x-bind:style="progressStyle()"></div>
            </div>
            <div x-show="currentRun() && (currentRun().finished || currentRun().download_url || currentRun().archive_prepare_url)" class="border-t border-slate-100 px-4 py-2.5">
                <template x-for="run in currentRun() ? [currentRun()] : []" x-bind:key="run.id">
                    <x-admin.background-run-actions />
                </template>
            </div>

            <div x-show="otherRuns().length > 0" class="max-h-[35vh] overflow-y-auto border-t border-slate-100">
                <template x-for="run in otherRuns()" x-bind:key="run.id">
                    <div class="border-b border-slate-100 px-4 py-2.5 last:border-b-0">
                        <div class="flex items-start gap-2">
                            <div class="min-w-0 flex-1 text-left">
                                <span class="block truncate text-sm font-medium text-slate-800" x-bind:title="notificationTitle(run)" x-text="notificationTitle(run)"></span>
                                <span class="block truncate text-xs text-slate-500" x-bind:title="otherRunSummary(run)" x-text="otherRunSummary(run)"></span>
                                <span x-show="!run.finished" class="mt-1 block h-3 overflow-hidden rounded-full bg-sky-100">
                                    <span class="block h-full rounded-full bg-sky-600 sm-progress-flow transition-[width] duration-700" x-bind:style="runProgressStyle(run)"></span>
                                </span>
                            </div>
                            <button type="button" x-on:click="dismissRun(run.id)" class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-slate-400 transition hover:bg-slate-100 hover:text-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-500" x-bind:aria-label="run.finished ? 'Dismiss ' + notificationTitle(run) : 'Hide all active progress'" x-bind:title="run.finished ? 'Dismiss completed task' : 'Hide all active progress'">
                                <i class="fa-solid fa-xmark text-xs" aria-hidden="true"></i>
                            </button>
                        </div>
                        <div x-show="run.download_url || run.archive_prepare_url || run.finished" class="mt-2">
                            <x-admin.background-run-actions />
                        </div>
                    </div>
                </template>
            </div>
        </section>

        <button
            x-show="hiddenRuns().length > 0"
            x-transition.opacity
            type="button"
            x-on:click="restoreHidden()"
            data-background-run-hidden-tab
            class="pointer-events-auto fixed right-0 top-0 z-[3200] flex h-14 w-14 items-center justify-center rounded-bl-full border-b border-l border-sky-700 bg-sky-600 text-white shadow-lg transition hover:bg-sky-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-500"
            x-bind:aria-label="'Show ' + hiddenSummary()"
            x-bind:title="'Show ' + hiddenSummary()"
        >
            <span x-show="hiddenActiveCount() > 0" class="absolute right-1 top-1 grid h-8 w-8 place-items-center" aria-hidden="true">
                <i class="fa-solid fa-spinner animate-spin text-3xl motion-reduce:animate-none"></i>
                <span class="absolute inset-0 grid place-items-center text-xs font-semibold leading-none text-white" x-text="hiddenRuns().length">1</span>
            </span>
            <span x-show="hiddenActiveCount() === 0" class="relative grid h-8 w-8 place-items-center" aria-hidden="true">
                <i class="fa-solid fa-check text-lg"></i>
                <span class="absolute -bottom-1 -right-1 rounded-full bg-sky-100 px-1 text-xs font-medium leading-none text-slate-700" x-text="hiddenRuns().length">1</span>
            </span>
        </button>
    </div>
@endif
