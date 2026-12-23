<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Media;
use App\Models\PickListTemplate;
use App\Models\PickListTemplateItem;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Workshop;
use App\Models\WorkshopTemplateTask;
use App\Services\ReminderService;
use App\Services\WorkshopBlueprintService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkshopPickListAutosaveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    public function test_run_sheet_task_checkboxes_are_saved_for_the_workshop(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();
        $template = PickListTemplate::query()->create(['name' => 'Task template']);
        $task = WorkshopTemplateTask::query()->create([
            'pick_list_template_id' => $template->id,
            'name' => 'Pack equipment',
            'sort_order' => 1,
        ]);
        $otherTask = WorkshopTemplateTask::query()->create([
            'pick_list_template_id' => $template->id,
            'name' => 'Confirm venue',
            'sort_order' => 2,
        ]);
        $workshop->update(['pick_list_template_id' => $template->id]);
        app(WorkshopBlueprintService::class)->ensureWorkshopTasks($workshop);
        $workshopTasks = $workshop->runSheetTasks()->orderBy('sort_order')->get();
        $task = $workshopTasks[0];
        $otherTask = $workshopTasks[1];

        $response = $this->actingAs($admin)
            ->postJson(route('admin.workshop.run-sheet.save', $workshop), [
                'completed_task_ids' => [$task->id, 999999],
            ]);

        $response->assertOk()
            ->assertJsonPath('completed_task_ids', [$task->id]);
        $this->assertSame([$task->id], $workshop->fresh()->run_sheet_completed_task_ids);

        $this->actingAs($admin)
            ->get(route('admin.workshop.run-sheet', $workshop))
            ->assertOk()
            ->assertViewHas('completedTaskIds', [$task->id])
            ->assertSee('x-model="completedTaskIds"', false)
            ->assertSeeText($otherTask->name)
            ->assertDontSee('Workshop preparation suggestions')
            ->assertDontSee('data-admin-ai', false)
            ->assertDontSee('data-ai-widget', false);
    }

    public function test_run_sheet_displays_rich_task_notes_and_subtasks(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();
        $template = PickListTemplate::query()->create(['name' => 'Social media template']);
        $template->tasks()->create([
            'name' => 'Publish campaign',
            'notes' => '<p><strong>Main campaign notes at {time-range}</strong></p>',
            'subtasks' => [
                ['title' => 'Facebook', 'content' => '<p>Facebook copy for {date-long}</p>'],
                ['title' => 'Instagram', 'content' => '<p>Instagram copy</p>'],
            ],
            'sort_order' => 10,
        ]);
        $workshop->update(['pick_list_template_id' => $template->id]);

        $this->actingAs($admin)
            ->get(route('admin.workshop.pick-list', $workshop))
            ->assertOk()
            ->assertSee('x-effect="$SM.setSafeHtmlContent($el, taskNote)"', false)
            ->assertDontSee('x-html="taskNote"', false)
            ->assertSee('Main campaign notes', false)
            ->assertSee(app(ReminderService::class)->renderWorkshopPlaceholders('{time-range}', $workshop), false)
            ->assertSee('Facebook copy', false)
            ->assertSee(app(ReminderService::class)->renderWorkshopPlaceholders('{date-long}', $workshop), false)
            ->assertSee('Instagram copy', false);
    }

    public function test_blueprint_task_changes_do_not_rewrite_an_existing_workshops_snapshot(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();
        $template = PickListTemplate::query()->create(['name' => 'Independent blueprint']);
        $blueprintTask = $template->tasks()->create([
            'name' => 'Draft social post',
            'notes' => 'Original blueprint instructions',
            'sort_order' => 10,
        ]);
        $workshop->update(['pick_list_template_id' => $template->id]);

        app(WorkshopBlueprintService::class)->ensureWorkshopTasks($workshop);
        $workshopTask = $workshop->runSheetTasks()->sole();
        $template->tasks()->whereKey($blueprintTask->id)->update([
            'name' => 'Rewritten blueprint task',
            'notes' => 'Changed blueprint instructions',
        ]);

        app(WorkshopBlueprintService::class)->ensureWorkshopTasks($workshop->fresh());

        $this->assertSame('Draft social post', $workshopTask->fresh()->name);
        $this->assertSame('Original blueprint instructions', $workshopTask->fresh()->notes);
    }

    public function test_workshop_plan_pdf_uses_the_workshops_task_snapshot(): void
    {
        $workshop = $this->createWorkshop();
        $template = PickListTemplate::query()->create(['name' => 'PDF blueprint']);
        $blueprintTask = $template->tasks()->create(['name' => 'Original workshop task', 'sort_order' => 10]);
        $workshop->update(['pick_list_template_id' => $template->id]);
        app(WorkshopBlueprintService::class)->ensureWorkshopTasks($workshop);
        $template->tasks()->whereKey($blueprintTask->id)->update(['name' => 'Changed blueprint task']);

        $html = view('pdf.workshop-pick-list', [
            'workshop' => $workshop->fresh()->load(['pickListTemplate', 'runSheetTasks', 'location']),
            'participants' => 0,
            'calculatedItems' => collect(),
            'pickListNotes' => '',
            'workshopDrawingPath' => null,
            'generatedAt' => now(),
        ])->render();

        $this->assertStringContainsString('Original workshop task', $html);
        $this->assertStringNotContainsString('Changed blueprint task', $html);
    }

    public function test_workshop_run_sheet_override_does_not_change_the_template(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();
        $template = PickListTemplate::query()->create([
            'name' => 'Editable run sheet',
            'run_sheet' => '<p>Template instructions</p>',
        ]);
        $workshop->update(['pick_list_template_id' => $template->id]);

        $this->actingAs($admin)
            ->postJson(route('admin.workshop.run-sheet.save', $workshop), [
                'workshop_run_sheet' => '<p>Adjusted workshop instructions</p>',
            ])
            ->assertOk()
            ->assertJsonPath('workshop_run_sheet', '<p>Adjusted workshop instructions</p>');

        $this->assertSame('<p>Adjusted workshop instructions</p>', $workshop->fresh()->workshop_run_sheet);
        $this->assertSame('<p>Template instructions</p>', $template->fresh()->run_sheet);

        $this->actingAs($admin)
            ->get(route('admin.workshop.run-sheet', $workshop))
            ->assertOk()
            ->assertSee('Adjusted workshop instructions', false)
            ->assertSeeText('Changes apply only to this workshop');
    }

    public function test_run_sheet_does_not_render_the_template_drawing(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();
        $template = PickListTemplate::query()->create([
            'name' => 'Template with drawing',
            'run_sheet_drawing_data' => $this->samplePngDataUrl(),
        ]);
        $workshop->update(['pick_list_template_id' => $template->id]);

        $this->actingAs($admin)
            ->get(route('admin.workshop.run-sheet', $workshop))
            ->assertOk()
            ->assertDontSee('Template run sheet drawing', false)
            ->assertDontSee($template->run_sheet_drawing_data, false);
    }

    public function test_pick_list_autosave_returns_json_and_persists_participants_and_checked_items(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();

        $template = PickListTemplate::query()->create([
            'name' => 'Robotics Kit',
            'description' => 'Template notes',
        ]);

        $allowedItem = PickListTemplateItem::query()->create([
            'pick_list_template_id' => $template->id,
            'item_name' => 'Battery pack',
            'quantity_type' => PickListTemplateItem::TYPE_PER_PARTICIPANT,
            'quantity_value' => 1,
            'sort_order' => 1,
        ]);

        PickListTemplateItem::query()->create([
            'pick_list_template_id' => $template->id,
            'item_name' => 'Screwdriver',
            'quantity_type' => PickListTemplateItem::TYPE_FIXED,
            'quantity_value' => 2,
            'sort_order' => 2,
        ]);

        $workshop->forceFill([
            'pick_list_template_id' => $template->id,
        ])->save();

        $response = $this->actingAs($admin)
            ->postJson(route('admin.workshop.pick-list.save', $workshop), [
                'pick_list_participants' => 8,
                'pick_list_notes' => 'Bring extension cords',
                'checked_item_ids' => [$allowedItem->id, 999999],
            ]);

        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('pick_list_participants', 8);
        $response->assertJsonPath('checked_item_ids.0', 'item:'.$allowedItem->id);

        $freshWorkshop = $workshop->fresh();

        $this->assertSame(8, (int) $freshWorkshop->pick_list_participants);
        $this->assertSame('Bring extension cords', (string) $freshWorkshop->pick_list_notes);
        $this->assertSame(['item:'.$allowedItem->id], $freshWorkshop->pick_list_checked_item_ids ?? []);
    }

    public function test_pick_list_notes_only_save_keeps_the_template_link_and_shows_template_notes_when_blank(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();

        $template = PickListTemplate::query()->create([
            'name' => 'Robotics Kit',
            'description' => 'Template notes',
        ]);

        $workshop->forceFill([
            'pick_list_template_id' => $template->id,
            'pick_list_notes' => null,
        ])->save();

        $viewResponse = $this->actingAs($admin)
            ->get(route('admin.workshop.pick-list', $workshop));

        $viewResponse->assertOk();
        $this->assertSame('Template notes', (string) $viewResponse->viewData('pickListNotes'));

        $saveResponse = $this->actingAs($admin)
            ->postJson(route('admin.workshop.pick-list.save', $workshop), [
                'pick_list_notes' => 'Workshop-specific notes',
            ]);

        $saveResponse->assertOk();
        $saveResponse->assertJsonPath('pick_list_is_customized', false);

        $freshWorkshop = $workshop->fresh();
        $this->assertSame($template->id, (int) $freshWorkshop->pick_list_template_id);
        $this->assertSame('Workshop-specific notes', (string) $freshWorkshop->pick_list_notes);
        $this->assertFalse((bool) $freshWorkshop->pick_list_is_customized);
    }

    public function test_pick_list_autosave_for_template_items_does_not_turn_the_workshop_custom(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();

        $template = PickListTemplate::query()->create([
            'name' => 'Minecraft (Laptops Only)',
            'description' => 'Template notes',
        ]);

        $item = PickListTemplateItem::query()->create([
            'pick_list_template_id' => $template->id,
            'item_name' => 'Laptop charger',
            'quantity_type' => PickListTemplateItem::TYPE_FIXED,
            'quantity_value' => 1,
            'sort_order' => 10,
        ]);

        $workshop->forceFill([
            'pick_list_template_id' => $template->id,
            'pick_list_is_customized' => false,
            'pick_list_custom_items' => null,
        ])->save();

        $response = $this->actingAs($admin)
            ->postJson(route('admin.workshop.pick-list.save', $workshop), [
                'checked_item_ids' => [$item->id],
            ]);

        $response->assertOk();
        $response->assertJsonPath('pick_list_is_customized', false);
        $response->assertJsonMissingPath('pick_list_custom_items.0');

        $freshWorkshop = $workshop->fresh();
        $this->assertFalse((bool) $freshWorkshop->pick_list_is_customized);
        $this->assertNull($freshWorkshop->pick_list_custom_items);
        $this->assertSame(['item:'.$item->id], $freshWorkshop->pick_list_checked_item_ids ?? []);
    }

    public function test_legacy_checked_item_keys_are_preserved_and_normalized_when_saved(): void
    {
        $admin = $this->createAdminUser();
        $template = PickListTemplate::query()->create(['name' => 'Existing blueprint']);
        $item = $template->items()->create([
            'item_name' => 'Masking tape',
            'quantity_type' => PickListTemplateItem::TYPE_FIXED,
            'quantity_value' => 1,
            'sort_order' => 1,
        ]);
        $workshop = $this->createWorkshop();
        $workshop->update([
            'pick_list_template_id' => $template->id,
            'pick_list_checked_item_ids' => ['manual:'.$item->id, 'manual:999999'],
        ]);

        $this->actingAs($admin)
            ->get(route('admin.workshop.run-sheet', $workshop))
            ->assertOk()
            ->assertViewHas('checkedItemIds', ['item:'.$item->id]);

        $this->postJson(route('admin.workshop.run-sheet.save', $workshop), [
            'checked_item_ids' => ['manual:'.$item->id, 'item:'.$item->id, 'manual:999999'],
        ])->assertOk()->assertJsonPath('checked_item_ids', ['item:'.$item->id]);

        $this->assertSame(['item:'.$item->id], $workshop->fresh()->pick_list_checked_item_ids);
    }

    public function test_pick_list_reset_can_restore_the_selected_template_and_clear_custom_items(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();

        $template = PickListTemplate::query()->create([
            'name' => 'Minecraft (Laptops Only)',
            'description' => 'Template notes',
        ]);

        $workshop->forceFill([
            'pick_list_template_id' => $template->id,
            'pick_list_is_customized' => true,
            'pick_list_custom_items' => [
                [
                    'id' => 1,
                    'item_name' => 'Laptop charger',
                    'quantity_type' => PickListTemplateItem::TYPE_FIXED,
                    'quantity_value' => 1,
                    'sort_order' => 10,
                ],
            ],
            'pick_list_notes' => 'Workshop notes',
        ])->save();

        $response = $this->actingAs($admin)
            ->postJson(route('admin.workshop.pick-list.save', $workshop), [
                'reset_pick_list_customization' => 1,
                'pick_list_notes' => '',
            ]);

        $response->assertOk();
        $response->assertJsonPath('pick_list_is_customized', false);
        $response->assertJsonPath('pick_list_custom_items', []);

        $freshWorkshop = $workshop->fresh();
        $this->assertFalse((bool) $freshWorkshop->pick_list_is_customized);
        $this->assertNull($freshWorkshop->pick_list_custom_items);
        $this->assertSame($template->id, (int) $freshWorkshop->pick_list_template_id);
        $this->assertSame('Template notes', (string) $freshWorkshop->pick_list_notes);
    }

    public function test_pick_list_button_is_available_without_a_template_selected(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();

        $this->actingAs($admin)
            ->get(route('admin.workshop.index'))
            ->assertOk()
            ->assertSee(route('admin.workshop.run-sheet', $workshop), false);

        $this->actingAs($admin)
            ->get(route('workshop.show', $workshop))
            ->assertOk()
            ->assertSee(route('admin.workshop.run-sheet', $workshop), false)
            ->assertSeeText('Manage');
    }

    public function test_non_ticketed_pick_list_shows_participant_count_and_persists_manual_items_without_a_template(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop(registration: 'none');

        $viewResponse = $this->actingAs($admin)
            ->get(route('admin.workshop.pick-list', $workshop));

        $viewResponse->assertOk();
        $viewResponse->assertSeeText('Participant Count');

        $saveResponse = $this->actingAs($admin)
            ->postJson(route('admin.workshop.pick-list.save', $workshop), [
                'pick_list_participants' => 6,
                'pick_list_notes' => 'Manual materials list',
                'pick_list_custom_items' => [
                    [
                        'id' => 1,
                        'item_name' => 'Workshop pack',
                        'quantity_type' => PickListTemplateItem::TYPE_PER_PARTICIPANT,
                        'quantity_value' => 2,
                    ],
                    [
                        'id' => 2,
                        'item_name' => 'Extension lead',
                        'quantity_type' => PickListTemplateItem::TYPE_FIXED,
                        'quantity_value' => 3,
                    ],
                ],
                'checked_item_ids' => [1],
            ]);

        $saveResponse->assertOk();
        $saveResponse->assertJsonPath('pick_list_participants', 6);
        $saveResponse->assertJsonPath('pick_list_is_customized', true);
        $saveResponse->assertJsonPath('pick_list_custom_items.0.item_name', 'Workshop pack');
        $saveResponse->assertJsonPath('pick_list_custom_items.0.quantity_type', PickListTemplateItem::TYPE_PER_PARTICIPANT);

        $freshWorkshop = $workshop->fresh();
        $this->assertNull($freshWorkshop->pick_list_template_id);
        $this->assertSame(6, (int) $freshWorkshop->pick_list_participants);
        $this->assertTrue((bool) $freshWorkshop->pick_list_is_customized);
        $this->assertSame('Workshop pack', (string) ($freshWorkshop->pick_list_custom_items[0]['item_name'] ?? ''));

        $pickListResponse = $this->actingAs($admin)
            ->get(route('admin.workshop.pick-list', $workshop));

        $pickListResponse->assertOk();
        $this->assertSame(6, (int) $pickListResponse->viewData('participants'));

        $calculatedItems = collect($pickListResponse->viewData('calculatedItems') ?? []);
        $this->assertSame(12, (int) ($calculatedItems->first()['quantity'] ?? 0));
        $this->assertSame('(2 per participant)', (string) ($calculatedItems->first()['type_note'] ?? ''));
    }

    public function test_planning_count_can_exceed_non_ticketed_workshop_capacity_without_changing_capacity(): void
    {
        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop(registration: 'none');
        $template = PickListTemplate::query()->create(['name' => 'Paper Marble Coaster']);
        $template->items()->create([
            'item_name' => 'Paper sheet',
            'quantity_type' => PickListTemplateItem::TYPE_PER_PARTICIPANT,
            'quantity_value' => 2,
            'sort_order' => 1,
        ]);
        $template->items()->create([
            'item_name' => 'Scissors',
            'quantity_type' => PickListTemplateItem::TYPE_FIXED,
            'quantity_value' => 3,
            'sort_order' => 2,
        ]);
        $workshop->update(['max_attendance' => 10, 'pick_list_template_id' => $template->id]);

        $this->actingAs($admin)
            ->get(route('admin.workshop.run-sheet', $workshop))
            ->assertOk()
            ->assertViewHas('participants', 10)
            ->assertViewHas('maxParticipants', 5000)
            ->assertSee('Updating pick list...')
            ->assertSee('x-bind:inert="pickListUpdating()"', false);

        foreach ([12, 8, 15] as $count) {
            $this->postJson(route('admin.workshop.run-sheet.save', $workshop), [
                'pick_list_participants' => $count,
            ])->assertOk()
                ->assertJsonPath('pick_list_participants', $count)
                ->assertJsonPath('shelf_pick_rows.0.quantity', $count * 2)
                ->assertJsonPath('shelf_pick_rows.1.quantity', 3);

            $fresh = $workshop->fresh();
            $this->assertSame(10, (int) $fresh->max_attendance);
            $this->assertSame($count, (int) $fresh->pick_list_participants);

            $response = $this->get(route('admin.workshop.run-sheet', $workshop));
            $response->assertOk()->assertViewHas('participants', $count);
            $this->assertSame($count * 2, (int) $response->viewData('calculatedItems')->first()['quantity']);
        }

        $this->postJson(route('admin.workshop.run-sheet.save', $workshop), [
            'pick_list_participants' => 5001,
        ])->assertUnprocessable()->assertJsonValidationErrors('pick_list_participants');
    }

    public function test_pick_list_autosave_persists_editable_canvas_json_and_thumbnail_and_clears_them(): void
    {
        Storage::fake('public');

        $admin = $this->createAdminUser();
        $workshop = $this->createWorkshop();
        $thumbnailPath = 'workshop-pick-list-thumbnails/workshop-'.$workshop->id.'.png';
        $canvasPayload = [
            'schema_version' => 1,
            'viewport' => [
                'transform' => [1.4, 0, 0, 1.4, 120, -40],
            ],
            'brush' => [
                'color' => '#16a34a',
                'size' => 6,
            ],
            'canvas' => [
                'version' => '7.2.0',
                'objects' => [
                    [
                        'type' => 'path',
                        'version' => '7.2.0',
                        'originX' => 'left',
                        'originY' => 'top',
                        'left' => 100,
                        'top' => 80,
                        'width' => 50,
                        'height' => 20,
                        'fill' => null,
                        'stroke' => '#16a34a',
                        'strokeWidth' => 6,
                        'strokeLineCap' => 'round',
                        'strokeLineJoin' => 'round',
                        'strokeMiterLimit' => 10,
                        'scaleX' => 1,
                        'scaleY' => 1,
                        'angle' => 0,
                        'flipX' => false,
                        'flipY' => false,
                        'opacity' => 1,
                        'shadow' => null,
                        'visible' => true,
                        'backgroundColor' => '',
                        'fillRule' => 'nonzero',
                        'paintFirst' => 'fill',
                        'globalCompositeOperation' => 'source-over',
                        'skewX' => 0,
                        'skewY' => 0,
                        'path' => [
                            ['M', 0, 0],
                            ['Q', 10, 10, 20, 5],
                        ],
                        'smIsEraser' => false,
                        'selectable' => false,
                        'evented' => false,
                        'hasControls' => false,
                        'hasBorders' => false,
                    ],
                ],
                'background' => '#ffffff',
            ],
        ];

        $saveResponse = $this->actingAs($admin)
            ->postJson(route('admin.workshop.pick-list.save', $workshop), [
                'pick_list_participants' => 3,
                'pick_list_notes' => 'Marked up on iPad',
                'pick_list_canvas_data' => json_encode($canvasPayload, JSON_UNESCAPED_SLASHES),
                'pick_list_canvas_thumbnail_data' => $this->samplePngDataUrl(),
            ]);

        $saveResponse->assertOk();
        $saveResponse->assertJsonPath('ok', true);
        $saveResponse->assertJsonPath('pick_list_canvas_has_content', true);
        $this->assertStringContainsString($thumbnailPath, (string) $saveResponse->json('pick_list_canvas_thumbnail_url'));

        $savedWorkshop = $workshop->fresh();

        $this->assertSame($canvasPayload, json_decode((string) $savedWorkshop->pick_list_canvas_data, true));
        $this->assertSame($thumbnailPath, $savedWorkshop->pick_list_canvas_thumbnail_path);
        Storage::disk('public')->assertExists($thumbnailPath);

        $clearResponse = $this->actingAs($admin)
            ->postJson(route('admin.workshop.pick-list.save', $workshop), [
                'pick_list_canvas_data' => '',
                'pick_list_canvas_thumbnail_data' => '',
            ]);

        $clearResponse->assertOk();
        $clearResponse->assertJsonPath('ok', true);
        $clearResponse->assertJsonPath('pick_list_canvas_has_content', false);
        $clearResponse->assertJsonPath('pick_list_canvas_thumbnail_url', null);

        $clearedWorkshop = $workshop->fresh();

        $this->assertNull($clearedWorkshop->pick_list_canvas_data);
        $this->assertNull($clearedWorkshop->pick_list_canvas_thumbnail_path);
        Storage::disk('public')->assertMissing($thumbnailPath);
    }

    private function createAdminUser(): User
    {
        $admin = User::factory()->create();
        UserGroup::query()->create([
            'user_id' => $admin->id,
            'slug' => 'admin',
        ]);

        return $admin;
    }

    private function createWorkshop(string $registration = 'tickets'): Workshop
    {
        $owner = User::factory()->create();
        $location = Location::factory()->create();
        $heroName = 'hero-'.Str::lower(Str::random(8)).'.png';

        Media::query()->create([
            'name' => $heroName,
            'title' => 'Hero',
            'hash' => str_repeat('b', 64),
            'mime_type' => 'image/png',
            'size' => 1024,
            'user_id' => $owner->id,
        ]);

        return Workshop::query()->create([
            'title' => 'Workshop Pick List',
            'content' => '<p>Workshop content</p>',
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(3)->addHours(2),
            'publish_at' => now()->subDay(),
            'closes_at' => now()->addDays(2),
            'status' => 'open',
            'registration' => $registration,
            'location_id' => $location->id,
            'user_id' => $owner->id,
            'hero_media_name' => $heroName,
        ]);
    }

    private function samplePngDataUrl(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4////fwAJ+wP9KobjigAAAABJRU5ErkJggg==';
    }
}
