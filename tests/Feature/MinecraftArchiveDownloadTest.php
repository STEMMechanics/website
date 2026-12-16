<?php

namespace Tests\Feature;

use App\Models\MinecraftArchiveDownload;
use App\Models\SiteOption;
use App\Models\User;
use App\Support\EndOfDays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class MinecraftArchiveDownloadTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/stemcraft-archives-'.Str::uuid();
        File::makeDirectory($this->directory);
        config(['filesystems.disks.stemcraft-archives.root' => $this->directory]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_reviewed_zip_only_becomes_public_after_admin_publish_and_can_be_unpublished(): void
    {
        SiteOption::query()->create(['name' => EndOfDays::OPTION, 'value' => '1']);
        $path = $this->zip('Creative World.zip');
        $this->zip('Not reviewed.zip');
        $this->get('/minecraft')->assertOk()->assertSeeText('The world files aren’t available yet')
            ->assertDontSee('Creative World.zip')->assertDontSee('Not reviewed.zip');
        $this->get('/minecraft/downloads/'.Str::uuid())->assertNotFound();

        $publish = route('admin.site_option.end-of-days.downloads.publish');
        $data = ['filename' => 'Creative World.zip', 'title' => 'STEMCraft Creative', 'edition' => 'Java', 'version' => '26.3', 'reviewed' => '1'];
        $this->post($publish, $data)->assertRedirect(route('login'));
        $this->assertDatabaseCount('minecraft_archive_downloads', 0);

        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        $this->actingAs($admin)->get(route('admin.site_option.end-of-days'))
            ->assertOk()->assertSeeText('Publish download')->assertSeeText('Creative World.zip');
        $this->postJson($publish, array_diff_key($data, ['reviewed' => true]))->assertUnprocessable()
            ->assertJsonValidationErrors('reviewed');
        $this->post($publish, $data)->assertRedirect(route('admin.site_option.end-of-days').'#stemcraft-downloads');

        $archive = MinecraftArchiveDownload::query()->sole();
        $url = route('minecraft.archive.download', $archive);
        $this->assertSame(filesize($path), $archive->bytes);
        auth()->logout();
        $this->get('/minecraft')->assertOk()->assertSee($url, false)->assertSeeText('Minecraft Java 26.3')
            ->assertDontSee('Not reviewed.zip')->assertDontSeeText('The world files aren’t available yet');
        $this->get($url)->assertOk()->assertDownload('Creative World.zip')->assertHeader('Content-Type', 'application/zip');
        $this->withHeader('Range', 'bytes=0-3')->get($url)
            ->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-3/'.$archive->bytes);

        $this->actingAs($admin)->delete(route('admin.site_option.end-of-days.downloads.unpublish', $archive))
            ->assertRedirect(route('admin.site_option.end-of-days').'#stemcraft-downloads');
        auth()->logout();
        $this->get($url)->assertNotFound();
        $this->get('/minecraft')->assertOk()->assertDontSeeText('STEMCraft Creative');
        $this->assertFileExists($path);
    }

    public function test_replacing_a_published_zip_does_not_publish_its_replacement(): void
    {
        $path = $this->zip('World.zip');
        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        $this->actingAs($admin)->post(route('admin.site_option.end-of-days.downloads.publish'), [
            'filename' => 'World.zip', 'title' => 'Reviewed World', 'edition' => 'Bedrock', 'version' => '26.70', 'reviewed' => '1',
        ])->assertRedirect(route('admin.site_option.end-of-days').'#stemcraft-downloads');

        $archive = MinecraftArchiveDownload::query()->sole();
        file_put_contents($path, 'replacement contents');
        $this->get(route('minecraft.archive.download', $archive))->assertNotFound();
        $this->get('/minecraft')->assertOk()->assertDontSeeText('Reviewed World');
        $this->get(route('admin.site_option.end-of-days'))->assertOk()->assertSeeText('the ZIP is missing or has changed');
    }

    public function test_publish_rejects_non_zip_and_does_not_follow_symlinks(): void
    {
        $realPath = $this->zip('Real.zip');
        symlink($realPath, $this->directory.'/Alias.zip');
        file_put_contents($this->directory.'/Broken.zip', 'not a zip');

        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        $this->actingAs($admin)->get(route('admin.site_option.end-of-days'))->assertOk()->assertDontSee('Alias.zip');
        foreach (['Alias.zip', 'Broken.zip', '../Real.zip'] as $filename) {
            $this->postJson(route('admin.site_option.end-of-days.downloads.publish'), [
                'filename' => $filename, 'title' => 'Bad archive', 'edition' => 'Java', 'version' => '26.3', 'reviewed' => '1',
            ])->assertUnprocessable()->assertJsonValidationErrors('filename');
        }
        $this->assertDatabaseCount('minecraft_archive_downloads', 0);
    }

    private function zip(string $name): string
    {
        $path = $this->directory.'/'.$name;
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('readme.txt', 'Reviewed Minecraft world fixture');
        $zip->close();

        return $path;
    }
}
