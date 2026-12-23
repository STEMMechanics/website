<x-layout>
    @push('head')
        @vite('resources/js/workshop-pick-list.js')
    @endpush
    @php
        $workshopTabs = \App\Support\WorkshopNavigation::tabs($workshop);
    @endphp
    <x-mast :title="$workshop->title" backRoute="admin.workshop.index" backTitle="Workshops" :tabs="$workshopTabs">
        <x-slot>Run sheet</x-slot>
        <x-slot:description>@include('admin.workshop.partials.mast-context', ['workshop' => $workshop])</x-slot:description>
        <x-slot:actions>
            <div class="flex w-full flex-col gap-2 sm:w-56">
                <x-admin.workshop-public-page-action :workshop="$workshop" />
                @if($workshop->pick_list_template_id || $workshop->pick_list_is_customized)
                    <x-ui.button color="mast" class="w-full" href="{{ route('admin.workshop.run-sheet.pdf', $workshop) }}" target="_blank">View PDF</x-ui.button>
                @endif
            </div>
        </x-slot:actions>
    </x-mast>

    <x-container class="pt-5 sm:pt-8">
        @php
            $pickListParticipantsMax = (int) ($maxParticipants ?? 5000);
            $pickListParticipantsInput = $workshop->registration === 'tickets'
                ? (string) $participants
                : (string) min($pickListParticipantsMax, max(1, (int) old('pick_list_participants', $workshop->pick_list_participants ?? $participants)));
        @endphp

        <form
            method="POST"
            action="{{ route('admin.workshop.run-sheet.save', $workshop) }}"
            class="rounded-lg border border-gray-200 p-4 mb-6 bg-white"
            x-ref="runSheetForm"
            x-data="workshopPickListPage({
                saveUrl: {{ \Illuminate\Support\Js::encode(route('admin.workshop.run-sheet.save', $workshop)) }},
                csrfToken: {{ \Illuminate\Support\Js::encode(csrf_token()) }},
                templateItems: {{ \Illuminate\Support\Js::encode($templateItems ?? []) }},
                customItems: {{ \Illuminate\Support\Js::encode($customItems ?? []) }},
                shelfPickRows: {{ \Illuminate\Support\Js::encode($shelfPickRows ?? []) }},
                kitSummaries: {{ \Illuminate\Support\Js::encode($kitSummaries ?? []) }},
                materialBudget: {{ \Illuminate\Support\Js::encode($materialBudget ?? []) }},
                productCatalog: {{ \Illuminate\Support\Js::encode($productCatalog ?? []) }},
                isCustomized: {{ \Illuminate\Support\Js::encode((bool) $isCustomized) }},
                checkedItemIds: {{ \Illuminate\Support\Js::encode(collect($checkedItemIds ?? [])->map(fn ($id) => (string) $id)->values()->all()) }},
                completedTaskIds: {{ \Illuminate\Support\Js::encode(collect($completedTaskIds ?? [])->map(fn ($id) => (string) $id)->values()->all()) }},
                taskListIsCustomized: {{ \Illuminate\Support\Js::encode((bool) ($taskListIsCustomized ?? false)) }},
                participantsInput: {{ \Illuminate\Support\Js::encode($pickListParticipantsInput) }},
                notes: {{ \Illuminate\Support\Js::encode((string) old('pick_list_notes', $pickListNotes ?? '')) }},
                maxParticipants: {{ \Illuminate\Support\Js::encode($pickListParticipantsMax) }},
                pickListCanvasDataJson: {{ \Illuminate\Support\Js::encode((string) old('pick_list_canvas_data', $pickListCanvasDataJson ?? '')) }},
                pickListCanvasThumbnailUrl: {{ \Illuminate\Support\Js::encode((string) ($pickListCanvasThumbnailUrl ?? '')) }},
                lastSavedAtIso: {{ \Illuminate\Support\Js::encode($lastSavedAt?->toIso8601String()) }},
                lastSavedAbsolute: {{ \Illuminate\Support\Js::encode($lastSavedAt?->format('M j, Y g:i a')) }},
            })"
            x-init="init()"
            x-on:resize.window.debounce.100ms="$SM.updateViewportWidth($el)"
            x-on:submit.prevent="submitForm($event)"
            x-on:sm-editor-updated.window="$SM.get($event.detail, 'name') === 'workshop_run_sheet' &amp;&amp; scheduleAutosave()"
        >
            @csrf
            <template x-for="id in checkedIds" :key="('checked-' + (id) + '')">
                <input type="hidden" name="checked_item_ids[]" :value="id">
            </template>
            <template x-for="id in completedTaskIds" :key="('completed-task-' + (id) + '')">
                <input type="hidden" name="completed_task_ids[]" :value="id">
            </template>
            <input
                type="hidden"
                x-bind:name="customItemsEnabled() && !itemsEditMode ? 'pick_list_custom_items' : null"
                x-bind:value="customItemsEnabled() && !itemsEditMode ? $SM.jsonStringify(normalizeCustomItems()) : ''"
            >
            <input type="hidden" name="reset_pick_list_customization" :value="resetCustomization ? '1' : '0'">
            <input type="hidden" name="blueprint_task_action" x-bind:value="blueprintTaskAction">
            <input type="hidden" name="pick_list_canvas_data" :value="pickListCanvasDataJson || ''">
            <input type="hidden" name="pick_list_canvas_thumbnail_data" :value="pickListCanvasThumbnailData || ''">

            <details open class="group mb-8">
                <summary class="flex cursor-pointer list-none items-center gap-3 [&::-webkit-details-marker]:hidden">
                    <i class="fa-solid fa-chevron-right text-sm text-gray-500 transition-transform group-open:rotate-90"></i>
                    <h2 class="text-lg font-semibold text-gray-900">Workshop Notes</h2>
                </summary>
                <x-ui.textarea-control
                    id="pick_list_notes"
                    name="pick_list_notes"
                    rows="4"
                    x-ref="pickListNotes"
                    class="mt-2 disabled:bg-gray-100 bg-white block w-full resize-none overflow-hidden rounded-xl border border-gray-200 px-3 py-3 text-sm text-gray-900 appearance-none focus:outline-none focus:ring-0 focus:border-indigo-300 focus:ring-indigo-300 min-h-28"
                    x-model="notes"
                    x-on:input="$SM.callDataMethods($el, [['resizeNotesField', []], ['scheduleAutosave', []]])"
                ></x-ui.textarea-control>
            </details>

            @if($workshop->pickListTemplate || $workshop->runSheetTasks->isNotEmpty())
                <template x-teleport="#workshop-plan-tasks">
                <div x-data="{ taskNote: null, taskName: '', taskSubtasks: [] }">
                    @if($workshop->runSheetTasks->isEmpty())
                        <p class="mt-2 text-sm text-gray-600">No blueprint tasks.</p>
                    @else
                        @php($taskGroups = \App\Support\WorkshopTaskPresenter::grouped($workshop->runSheetTasks))
                        <x-ui.grid class="mt-3 gap-3 lg:grid-cols-2">
                            @foreach($taskGroups as $taskGroup)
                                <section class="pl-8">
                                    @if($taskGroup['heading'])
                                        <h3 class="font-semibold text-primary-color">{{ $taskGroup['heading'] }}</h3>
                                    @elseif(count($taskGroups) > 1)
                                        <h3 class="font-semibold text-primary-color">Other Tasks</h3>
                                    @endif
                                    <ul>
                                        @foreach($taskGroup['tasks'] as $presentedTask)
                                            @php($task = $presentedTask['task'])
                                            @php($taskReminder = collect($taskRemindersBySourceId ?? [])->get((string) $task->id))
                                            @php($renderedTaskNote = app(\App\Services\ReminderService::class)->renderWorkshopPlaceholders($task->notes, $workshop) ?? '')
                                            @php($renderedSubtasks = collect($task->subtasks ?? [])->map(fn ($subtask) => [
                                                'title' => $subtask['title'] ?? '',
                                                'content' => app(\App\Services\ReminderService::class)->renderWorkshopPlaceholders($subtask['content'] ?? '', $workshop) ?? '',
                                            ])->values()->all())
                                            <li id="task-{{ $task->id }}" class="scroll-mt-24 flex gap-2 rounded-md px-1 py-1.5 target:ring-2 target:ring-primary-color/20">
                                                <x-ui.checkbox
 :noWrapper="true"
 :inline="true"
 x-model="completedTaskIds"
 value="{{ (string) $task->id }}"
 x-on:change="scheduleAutosave()"
 />
                                                <div class="min-w-0 flex-1 content-center">
                                                    <div class="font-semibold" x-bind:class="completedTaskIds.includes({{ \Illuminate\Support\Js::encode((string) $task->id) }}) ? 'text-gray-400 line-through' : ''">{{ $presentedTask['label'] }}</div>
                                                    <div class="flex gap-3 items-center">
                                                        @if($task->notes || count($task->subtasks ?? []) > 0)
                                                            <x-ui.button variant="plain" type="button" class="block text-xs text-primary-color hover:underline" x-on:click="$SM.setDataValues($el, { taskName: {{ \Illuminate\Support\Js::encode($task->name) }}, taskNote: {{ \Illuminate\Support\Js::encode($renderedTaskNote) }}, taskSubtasks: {{ \Illuminate\Support\Js::encode($renderedSubtasks) }} })"><i class="fa-regular fa-note-sticky mr-1" aria-hidden="true"></i>View notes</x-ui.button>
                                                        @endif

                                                        @if(($task->notes || count($task->subtasks ?? []) > 0) && $taskReminder)
                                                            <div class="border-r border-gray-300 h-4"></div>
                                                        @endif

                                                        @if($taskReminder)
                                                            @php($reminderRecipient = trim((string) ($taskReminder->recipient?->getName() ?: $taskReminder->recipient_email)))
                                                            <div class="text-xs text-gray-500" title="Email reminder{{ $reminderRecipient !== '' ? ' for '.$reminderRecipient : '' }}">
                                                                <i class="fa-regular fa-bell mr-1" aria-hidden="true"></i>{{ $taskReminder->scheduled_at?->format('D j M, g:ia') ?? 'Date unavailable' }}
                                                                @if($reminderRecipient !== '')
                                                                    <span>· {{ $reminderRecipient }}</span>
                                                                @endif
                                                            </div>
                                                        @elseif($task->reminder_enabled)
                                                            @php($offsetDays = (int) ($task->reminder_offset_days ?? 0))
                                                            @php($offsetLabel = $offsetDays === 0 ? 'on the workshop date' : abs($offsetDays).' day'.(abs($offsetDays) === 1 ? '' : 's').' '.($offsetDays < 0 ? 'before' : 'after'))
                                                            @php($reminderTime = (string) ($task->reminder_time ?? ''))
                                                            @php($validReminderTime = in_array($reminderTime, ['06:00', '12:00', '16:00'], true))
                                                            @php($timeLabel = $validReminderTime ? \Illuminate\Support\Carbon::createFromFormat('H:i', $reminderTime)->format('g:ia') : 'time not set')
                                                            @php($reminderScheduledAt = $workshop->starts_at && $task->reminder_offset_days !== null && $validReminderTime
                                                                ? $workshop->starts_at->copy()->startOfDay()->addDays((int) $task->reminder_offset_days)->setTimeFromTimeString($reminderTime)
                                                                : null)
                                                            @php($reminderHasPassed = $reminderScheduledAt?->lt(now()->subMinutes(5)) ?? false)
                                                            <div class="text-xs text-gray-500" title="{{ $reminderHasPassed ? 'The reminder date has passed; it will not be sent.' : 'Configured on the blueprint, but not scheduled for this workshop.' }}">
                                                                <i class="fa-regular {{ $reminderHasPassed ? 'fa-bell-slash' : 'fa-bell' }} mr-1" aria-hidden="true"></i>
                                                                <span @class(['line-through text-gray-400' => $reminderHasPassed])>{{ $offsetLabel }} at {{ $timeLabel }}</span>
                                                                @if($reminderHasPassed)
                                                                    <span class="sr-only">Reminder date passed; it will not be sent.</span>
                                                                @else
                                                                    <span>· Not scheduled</span>
                                                                @endif
                                                            </div>
                                                        @endif
                                                    </div>
                                                </div>
                                            </li>
                                        @endforeach
                                    </ul>
                                </section>
                            @endforeach
                        </x-ui.grid>
                    @endif
                    <div x-show="taskNote !== null" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" x-on:keydown.escape.window="taskNote = null">
                        <div class="w-full max-w-lg rounded-xl border border-gray-200 bg-white p-5 shadow-xl" x-on:click.outside="taskNote = null">
                            <div class="flex items-center justify-between gap-2"><h3 class="text-lg font-semibold" x-text="taskName"></h3><x-ui.row-action label="Close editor" icon="fa-solid fa-xmark" tone="neutral" type="button" x-on:click="taskNote = null" /></div>
                            <div class="mt-4 text-sm text-gray-700 content" x-effect="$SM.setSafeHtmlContent($el, taskNote)"></div>
                            <template x-for="(subtask, index) in taskSubtasks" :key="('task-note-subtask-' + (index) + '')">
                                <section class="mt-5 border-t border-gray-200 pt-4">
                                    <h4 class="font-semibold" x-text="subtask.title"></h4>
                                    <div class="mt-2 text-sm text-gray-700 content" x-effect="$SM.setSafeHtmlContent($el, subtask.content)"></div>
                                </section>
                            </template>
                            <div class="mt-5 flex justify-end"><x-ui.button type="button" x-on:click="taskNote = null">Close</x-ui.button></div>
                        </div>
                    </div>
                </div>
                </template>
            @endif

            <details open class="group mb-8">
                <summary class="flex cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-2 border-b border-gray-300 pb-1 [&::-webkit-details-marker]:hidden">
                    <i class="fa-solid fa-chevron-right text-sm text-gray-500 transition-transform group-open:rotate-90"></i>
                    <h2 class="flex-1 text-lg font-semibold text-gray-900">Pick List</h2>
                    @if($workshop->pickListTemplate && count($templateItems ?? []) > 0)
                        <x-admin.workshop-blueprint-actions
                            revert-action="resetToTemplate()"
                            amend-action="addMissingBlueprintItems()"
                            revert-disabled="saving || submitting || pickListUpdating() || !isCustomized"
                            amend-disabled="saving || submitting || pickListUpdating() || itemsEditMode"
                        />
                    @endif
                </summary>

                <div class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-end">

                <div class="flex flex-col sm:flex-row gap-3 sm:items-center">
                    <div class="flex items-center justify-between" x-show="!itemsEditMode" x-cloak>
                        <x-ui.checkbox
 label="Select all"
 :noWrapper="true"
 :inline="true"
 x-bind:checked="allItemsChecked()"
 x-bind:aria-checked="allItemsCheckState() === 'mixed' ? 'mixed' : $SM.string(allItemsChecked())"
 x-effect="$el.indeterminate = allItemsCheckState() === 'mixed'"
 x-bind:disabled="pickListUpdating()"
 x-on:change="setAllItemsChecked($event.target.checked)"
 />
                    </div>
                    <div class="border-gray-300 border-r h-8" x-show="!itemsEditMode" x-cloak></div>

                    @if($workshop->registration !== 'tickets')
                        <div class="flex gap-3 items-center">
                            <span class="text-sm font-medium text-gray-700">Participant Count</span>
                            <x-ui.input
                                    noLabel="true"
                                    type="number"
                                    min="1"
                                    max="{{ $pickListParticipantsMax }}"
                                    step="1"
                                    name="pick_list_participants"
                                    class="mb-0 w-20"
                                    fieldClasses="mt-0 text-center"
                                    x-model="participantsInput"
                                    x-bind:disabled="itemsEditMode || submitting"
                                    x-on:input="participantInputChanged($event.target.value)"
                                    x-on:change="participantInputChanged($event.target.value)"
                            />
                        </div>
                        <div class="border-gray-300 border-r h-8"></div>
                    @else
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                            <span class="text-sm font-medium text-gray-700"><span class="font-semibold text-gray-900">{{ $activeTicketCount }}/{{ $participants }}</span> tickets</span>
                        </div>
                    @endif

                    <div class="flex flex-col sm:flex-row gap-2">
                        <x-ui.button type="button" color="outline" x-show="!itemsEditMode" x-bind:disabled="saving || pickListUpdating()" x-on:click="startItemEditing()">Edit Items</x-ui.button>
                    </div>
                </div>
                <p x-show="blueprintMergeMessage" x-cloak class="mt-2 text-right text-sm text-sky-800" role="status" x-text="blueprintMergeMessage"></p>
            </div>

            <div class="relative mt-4" x-show="!itemsEditMode" x-bind:aria-busy="$SM.string(pickListUpdating() && !saveError)">
                <div x-bind:inert="pickListUpdating()" x-bind:class="pickListUpdating() ? 'opacity-40' : ''">
                <template x-if="kitSummaries.length > 0 || shelfPickRows.length > 0">
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <template x-for="(column, columnIndex) in pickListEntryColumns()" :key="('pick-list-column-' + (columnIndex) + '')">
                            <div class="flex min-w-0 flex-col gap-3">
                                <template x-for="entry in column" :key="entry.key">
                                    <div x-bind:class="entry.kind === 'component'
                                        ? 'ml-4 rounded-lg border border-gray-200 border-l-2 border-l-sky-300 bg-white p-3'
                                        : 'rounded-lg border border-gray-200 bg-white p-3'">
                                        <template x-if="entry.kind === 'kit' || entry.kind === 'item'">
                                            <div class="flex items-center gap-3">
                                                <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-3">
                                                    <x-ui.checkbox
                                                        :noWrapper="true"
                                                        :inline="true"
                                                        x-model="checkedIds"
                                                        x-bind:value="$SM.string(entry.item.key)"
                                                        x-on:change="scheduleAutosave()"
                                                    />
                                                    <span class="min-w-0 flex-1">
                                                        <span class="block font-semibold text-gray-900" x-text="entry.kind === 'kit' ? kitChecklistLabel(entry.item) : shelfRowLabel(entry.item)"></span>
                                                        <template x-if="entry.item.type_note || entry.item.raw_note">
                                                            <span class="mt-0.5 flex flex-wrap items-baseline gap-x-2 gap-y-0.5 text-xs">
                                                                <template x-if="entry.item.type_note">
                                                                    <span class="text-slate-500" x-text="entry.item.type_note"></span>
                                                                </template>
                                                                <template x-if="entry.item.raw_note">
                                                                    <span class="font-medium text-sky-700" x-text="entry.item.raw_note"></span>
                                                                </template>
                                                            </span>
                                                        </template>
                                                        <template x-if="entry.kind === 'kit'">
                                                            <span class="mt-0.5 block text-xs font-medium text-slate-600" x-text="kitAssemblyStatus(entry.item)"></span>
                                                        </template>
                                                    </span>
                                                </label>
                                                <template x-if="entry.item.admin_url">
                                                    <a class="shrink-0 text-slate-400 hover:text-primary-color" x-bind:href="entry.item.admin_url" target="_blank" rel="noopener noreferrer" aria-label="Open item in Products" title="Open item in Products"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                                                </template>
                                            </div>
                                        </template>
                                        <template x-if="entry.kind === 'component'">
                                            <div class="flex items-start gap-2 text-sm text-gray-600">
                                                <div class="min-w-0 flex-1">
                                                    <span class="block" x-text="kitComponentLabel(entry.item)"></span>
                                                    <template x-if="kitComponentNote(entry.item) !== ''">
                                                        <span class="mt-0.5 block text-xs text-slate-500" x-text="kitComponentNote(entry.item)"></span>
                                                    </template>
                                                </div>
                                                <template x-if="entry.item.admin_url">
                                                    <a class="shrink-0 text-slate-400 hover:text-primary-color" x-bind:href="entry.item.admin_url" target="_blank" rel="noopener noreferrer" aria-label="Open item in Products" title="Open item in Products"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                </template>
                <template x-if="shelfPickRows.length === 0 && kitSummaries.length === 0">
                    <div class="rounded-lg border border-dashed border-gray-300 bg-white p-4 text-sm text-gray-600">
                        No items yet. Click <span class="font-semibold">Edit Items</span> to add materials directly to this workshop.
                    </div>
                </template>
                </div>
                <div x-show="pickListUpdating()" x-cloak class="absolute inset-0 z-10 flex items-center justify-center rounded-lg bg-white/35">
                    <div class="rounded-lg border border-gray-200 bg-white px-4 py-3 text-center text-sm font-medium text-gray-700 shadow-sm" role="status" aria-live="polite">
                        <span x-show="!saveError" class="inline-flex items-center gap-2">
                            <i class="fa-solid fa-circle-notch animate-spin" aria-hidden="true"></i>
                            Updating pick list...
                        </span>
                        <div x-show="saveError">
                            <p>Pick list update failed.</p>
                            <button type="button" class="mt-1 text-primary-color underline" x-on:click="autosave()">Retry</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mt-4" x-show="itemsEditMode" x-cloak>
                <div class="mt-4 overflow-x-auto overflow-y-visible rounded-xl border border-gray-200 bg-white">
                    <x-ui.table variant="plain" table-class="min-w-full border-collapse">
                        <thead class="hidden bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 md:table-header-group">
                            <tr>
                                <th class="px-3 py-2">Item</th>
                                <th class="px-3 py-2 text-center!">Type</th>
                                <th class="px-3 py-2">Quantity</th>
                                <th class="text-center! px-3 py-2">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="block md:table-row-group">
                            <template x-if="customItems.length === 0">
                                <tr class="block border border-dashed border-gray-200 bg-gray-50 md:table-row md:border-0 md:bg-transparent">
                                    <td colspan="4" class="px-3 py-4 text-sm text-gray-600">
                                        No custom items yet. Add one to start building the pick list.
                                    </td>
                                </tr>
                            </template>
                            <template x-for="(item, index) in customItems" :key="item.id">
                                <tr class="mb-3 block rounded-xl border border-gray-200 bg-white shadow-sm md:mb-0 md:table-row md:rounded-none md:border-0 md:bg-transparent md:shadow-none align-top">
                                    <td class="block border-t border-gray-100 px-3 py-3 first:border-t-0 md:table-cell md:border-t md:px-3 md:py-3">
                                        <div class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-500 md:hidden">Item</div>
                                        <div
                                            class="flex flex-wrap items-center gap-2"
                                            x-on:product-item-link-changed="selectCustomProductItem(index)"
                                            x-on:input="handleCustomItemChange(index)"
                                            x-on:change="handleCustomItemChange(index)"
                                        >
                                            <x-admin.product-item-field class="min-w-56 flex-1" catalog-expression="productCatalog" :item-name-suggestions="$blueprintItemNames ?? []" />
                                            <x-admin.product-preparation-fields :inline="true" />
                                        </div>
                                    </td>
                                    <td class="block border-t border-gray-100 px-3 py-3 first:border-t-0 md:table-cell md:border-t md:px-3 md:py-3 text-center!">
                                        <div class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-500 md:hidden">Type</div>
                                        <x-ui.select
                                            name="custom_item_type"
                                            label="Type"
                                            :noLabel="true"
                                            class="mb-0"
                                            x-model="item.quantity_type"
                                            x-on:change="$SM.setDataValueAndCall($el, 'item.quantity_type', $event.target.value, 'handleCustomItemChange', [index])">
                                            <option value="per_participant">Per Participant</option>
                                            <option value="fixed">Fixed amount</option>
                                        </x-ui.select>
                                    </td>
                                    <td class="block border-t border-gray-100 px-3 py-3 first:border-t-0 md:table-cell md:border-t md:px-3 md:py-3">
                                        <div class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-500 md:hidden">Quantity</div>
                                        <x-ui.input
                                            type="number"
                                            name="custom_item_quantity"
                                            label="Quantity"
                                            :noLabel="true"
                                            class="mb-0"
                                            fieldClasses="mt-0"
                                            min="1"
                                            step="1"
                                            x-model="item.quantity_value"
                                            x-on:input="$SM.setDataValueAndCall($el, 'item.quantity_value', $event.target.value, 'handleCustomItemChange', [index])"
                                            x-on:blur="$SM.callDataMethods($el, [['normalizeCustomItemQuantity', [index]], ['handleCustomItemChange', [index]]])"
                                        />
                                    </td>
                                    <td class="block border-t border-gray-100 px-3 py-3 first:border-t-0 md:table-cell md:border-t md:px-3 md:py-3">
                                        <div class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-500 md:hidden">Actions</div>
                                        <x-ui.row-actions :menu="false" class="md:">
                                            <x-ui.row-action label="Move up" icon="fa-solid fa-arrow-up" tone="neutral" type="button" x-on:click="moveCustomItemUp(index)" x-bind:disabled="index === 0" />
                                            <x-ui.row-action label="Move down" icon="fa-solid fa-arrow-down" tone="neutral" type="button" x-on:click="moveCustomItemDown(index)" x-bind:disabled="index === customItems.length - 1" />
                                            <x-ui.row-action label="Remove" icon="fa-solid fa-trash" tone="danger" type="button" x-on:click="removeCustomItem(index)" />
                                        </x-ui.row-actions>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </x-ui.table>
                </div>

                <div class="mt-4 flex flex-col gap-2 sm:flex-row sm:justify-end">
                    <x-ui.button type="button" color="outline" x-on:click="cancelItemEditing()" x-bind:disabled="saving">Cancel</x-ui.button>
                    <x-ui.button type="button" color="secondary" x-bind:disabled="saving" x-on:click="stopItemEditing()">Save &amp; Close Editor</x-ui.button>
                </div>
            </div>

                <div class="mt-4 rounded-xl border px-4 py-3 text-sm" x-bind:class="(materialBudget.over_budget ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-gray-200 bg-gray-50 text-gray-700') + (pickListUpdating() ? ' opacity-40' : '')" x-show="shelfPickRows.length || kitSummaries.length">
                    <strong>Linked material estimate:</strong> <span x-text="'$' + $SM.number(materialBudget.known_cost || 0).toFixed(2)"></span> ex GST
                    · <span x-text="'$' + $SM.number(materialBudget.per_participant || 0).toFixed(2)"></span> per participant
                    · <span x-text="'$' + $SM.number(materialBudget.budget || 0).toFixed(2) + ' ' + (materialBudget.budget_label || 'planning allowance')"></span>
                    <span x-show="materialBudget.over_budget" class="font-semibold"> · Above allowance</span>
                </div>
            </details>

            @if($workshop->pickListTemplate || $workshop->runSheetTasks->isNotEmpty())
                <details id="workshop-tasks" open class="group mb-8 scroll-mt-24">
                    <summary class="flex cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-2 border-b border-gray-300 pb-1 [&::-webkit-details-marker]:hidden">
                        <i class="fa-solid fa-chevron-right text-sm text-gray-500 transition-transform group-open:rotate-90"></i>
                        <h2 class="flex-1 text-lg font-semibold text-gray-900">Tasks</h2>
                        @if($workshop->pickListTemplate)
                            <x-admin.workshop-blueprint-actions
                                item-label="tasks"
                                revert-action="submitBlueprintTaskAction('revert')"
                                amend-action="submitBlueprintTaskAction('amend')"
                                revert-disabled="saving || submitting || itemsEditMode || blueprintTaskAction !== '' || !taskListIsCustomized"
                                amend-disabled="saving || submitting || itemsEditMode || blueprintTaskAction !== ''"
                            />
                        @endif
                    </summary>
                    <div id="workshop-plan-tasks" class="mt-3"></div>
                </details>
            @endif

            <details class="group mb-8">
                <summary class="flex cursor-pointer list-none items-center gap-3 [&::-webkit-details-marker]:hidden">
                    <i class="fa-solid fa-chevron-right text-sm text-gray-500 transition-transform group-open:rotate-90"></i>
                    <h2 class="text-lg font-semibold text-gray-900 border-b border-gray-300 flex-1">Run Sheet</h2>
                </summary>

            <div class="mt-3">
                <x-ui.editor
                    name="workshop_run_sheet"
                    label="Instructions"
                    :value="old('workshop_run_sheet', $workshop->workshop_run_sheet ?? $workshop->pickListTemplate?->run_sheet ?? '')"
                />
                <p class="mt-1 text-xs text-gray-500">Changes apply only to this workshop and do not alter its blueprint.</p>
            </div>
            </details>

            <details class="group mb-8" x-on:toggle="$el.open &amp;&amp; initCanvas()">
                <summary class="flex cursor-pointer list-none items-center gap-3 [&::-webkit-details-marker]:hidden">
                    <i class="fa-solid fa-chevron-right text-sm text-gray-500 transition-transform group-open:rotate-90"></i>
                    <h2 class="text-lg font-semibold text-gray-900 border-b border-gray-300 flex-1">Drawing</h2>
                </summary>

            <div class="mt-3">
                @include('admin.shared.drawing-canvas')
            </div>
            </details>

            @if($workshop->pickListTemplate && $workshop->pickListTemplate->attachments->isNotEmpty())
                <details open class="group mb-8">
                    <summary class="flex cursor-pointer list-none items-center gap-3 [&::-webkit-details-marker]:hidden">
                        <i class="fa-solid fa-chevron-right text-sm text-gray-500 transition-transform group-open:rotate-90"></i>
                        <h2 class="text-lg font-semibold text-gray-900">Attachments</h2>
                    </summary>
                    <x-ui.grid class="mt-3 gap-2 md:grid-cols-2">
                        @foreach($workshop->pickListTemplate->attachments as $attachment)
                            <div class="flex items-center gap-3 rounded-lg border border-gray-200 bg-white p-3">
                                <i class="fa-solid fa-paperclip text-gray-500"></i>
                                <div class="min-w-0 flex-1">
                                    <div class="truncate">{{ $attachment->title ?: $attachment->name }}</div>
                                    <div class="text-xs text-gray-500">{{ $attachment->file_type }} · {{ \App\Helpers::bytesToString((int) $attachment->size) }}</div>
                                </div>
                                <a href="{{ $attachment->url }}" target="_blank" class="shrink-0 text-gray-500 hover:text-primary-color" title="View attachment" rel="noopener"><i class="fa-solid fa-eye"></i></a>
                                <a href="{{ $attachment->url }}?download=1" class="shrink-0 text-gray-500 hover:text-primary-color" title="Download attachment"><i class="fa-solid fa-download"></i></a>
                            </div>
                        @endforeach
                    </x-ui.grid>
                </details>
            @endif

            <div class="mt-4 flex flex-col gap-2 md:flex-row md:items-center md:justify-end">
                <div class="text-xs text-gray-500 md:mr-2" x-show="lastSavedAbsolute">
                    Last saved <span x-text="lastSavedAbsolute"></span><span x-show="lastSavedRelative"> (<span x-text="lastSavedRelative"></span>)</span>
                </div>
                <div class="text-xs text-gray-500" x-show="saving">Autosaving...</div>
                <div class="text-xs text-red-600" x-show="saveError" x-text="saveError"></div>
                <x-ui.button type="submit" x-bind:disabled="submitting || saving || itemsEditMode">
                    <span x-show="!submitting">Save</span>
                    <span x-show="submitting" class="inline-flex items-center gap-2">
                        <i class="fa-solid fa-circle-notch animate-spin" aria-hidden="true"></i>
                        <span>Saving...</span>
                    </span>
                </x-ui.button>
            </div>
        </form>


    </x-container>
</x-layout>
