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
        $this->get('/minecraft/downloads/Creative%20World.zip')->assertNotFound();
        $this->get('/minecraft/downloads/Not%20reviewed.zip')->assertNotFound();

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
        foreach (['javascript:alert(1)', 'magnet:?dn=MissingHash.zip', 'magnet:?xt=urn:btih:too-short'] as $invalid) {
            $this->postJson($publish, $data + ['magnet_uri' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('magnet_uri');
        }
        $magnet = 'magnet:?xt=urn:btih:'.str_repeat('a', 40).'&dn=Creative%20World.zip';
        $this->post($publish, $data + ['magnet_uri' => $magnet])
            ->assertRedirect(route('admin.site_option.end-of-days').'#stemcraft-downloads');

        $archive = MinecraftArchiveDownload::query()->sole();
        $url = route('minecraft.archive.download', ['filename' => $archive->filename]);
        $this->assertStringEndsWith('/minecraft/downloads/Creative%20World.zip', $url);
        $this->assertSame(filesize($path), $archive->bytes);
        $this->assertSame($magnet, $archive->magnet_uri);
        auth()->logout();
        $this->get('/minecraft')->assertOk()->assertSee($url, false)->assertSeeText('Minecraft Java 26.3')
            ->assertSee('href="'.e($magnet).'"', false)
            ->assertDontSee('Not reviewed.zip')->assertDontSeeText('The world files aren’t available yet');
        $this->withHeader('X-Accel-Redirect', '/_private_stemcraft_archives/Not%20reviewed.zip')
            ->get($url)->assertOk()->assertDownload('Creative World.zip')
            ->assertHeader('Content-Type', 'application/zip')->assertHeaderMissing('X-Accel-Redirect');
        $this->withHeader('Range', 'bytes=0-3')->get($url)
            ->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-3/'.$archive->bytes);

        config(['filesystems.disks.stemcraft-archives.accel_redirect' => true]);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/zip')
            ->assertHeader('Content-Disposition', 'attachment; filename="Creative World.zip"')
            ->assertHeader('X-Accel-Redirect', '/_private_stemcraft_archives/Creative%20World.zip')
            ->assertContent('');
        $this->get('/minecraft/downloads/'.$archive->getKey())->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');
        $this->get('/minecraft/downloads/creative%20world.zip')->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');
        $this->get('/minecraft/downloads/Not%20reviewed.zip')->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');

        $this->actingAs($admin)->delete(route('admin.site_option.end-of-days.downloads.unpublish', $archive))
            ->assertRedirect(route('admin.site_option.end-of-days').'#stemcraft-downloads');
        auth()->logout();
        $this->get($url)->assertNotFound()->assertHeaderMissing('X-Accel-Redirect');
        $this->get('/minecraft')->assertOk()->assertDontSeeText('STEMCraft Creative')->assertDontSee(e($magnet), false);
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
        $this->assertNull($archive->magnet_uri);
        $this->get('/minecraft')->assertOk()->assertDontSee('Torrent magnet link for Reviewed World');
        file_put_contents($path, 'replacement contents');
        config(['filesystems.disks.stemcraft-archives.accel_redirect' => true]);
        $this->get(route('minecraft.archive.download', ['filename' => $archive->filename]))->assertNotFound()
            ->assertHeaderMissing('X-Accel-Redirect');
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
