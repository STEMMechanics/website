<?php

namespace Tests\Feature;

use App\Models\ServerBackupRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackupArchiveStreamingTest extends TestCase
{
    use RefreshDatabase;

    public function test_backup_zip_keeps_attachment_and_range_support_without_origin_buffering(): void
    {
        config(['security.sensitive_action_mfa' => false]);
        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);

        $root = storage_path('app/backups/generated');
        if (! is_dir($root)) {
            mkdir($root, 0775, true);
        }
        $path = tempnam($root, 'range-');
        file_put_contents($path, '0123456789');

        try {
            $run = ServerBackupRun::query()->create([
                'type' => ServerBackupRun::TYPE_MEDIA_ARCHIVE,
                'status' => ServerBackupRun::STATUS_COMPLETED,
                'progress' => 100,
                'result' => ['archive_path' => $path, 'archive_name' => 'backup.zip'],
                'requested_by' => $admin->id,
                'finished_at' => now(),
            ]);
            $url = route('admin.server.backups.download', $run);

            $this->actingAs($admin)->get($url)
                ->assertOk()->assertDownload('backup.zip')
                ->assertHeader('X-Accel-Buffering', 'no')
                ->assertHeader('Accept-Ranges', 'bytes');

            $this->get($url, ['Range' => 'bytes=4-7'])
                ->assertStatus(206)
                ->assertHeader('Content-Range', 'bytes 4-7/10')
                ->assertHeader('Content-Length', '4')
                ->assertHeader('X-Accel-Buffering', 'no');
        } finally {
            @unlink($path);
        }
    }

    public function test_native_delivery_only_hands_the_requested_run_to_nginx(): void
    {
        config(['security.sensitive_action_mfa' => false, 'filesystems.backup_archive_accel_redirect' => true]);
        $admin = User::factory()->create();
        $admin->groups()->create(['slug' => 'admin']);
        $otherAdmin = User::factory()->create();
        $otherAdmin->groups()->create(['slug' => 'admin']);

        $root = storage_path('app/backups/generated');
        if (! is_dir($root)) {
            mkdir($root, 0775, true);
        }
        $run = ServerBackupRun::query()->create([
            'type' => ServerBackupRun::TYPE_MEDIA_ARCHIVE,
            'status' => ServerBackupRun::STATUS_COMPLETED,
            'progress' => 100,
            'requested_by' => $admin->id,
            'finished_at' => now(),
        ]);
        $filename = $run->getKey().'.zip';
        $path = $root.'/'.$filename;
        file_put_contents($path, '0123456789');
        $run->update(['result' => ['archive_path' => $path, 'archive_name' => 'backup.zip']]);

        try {
            $url = route('admin.server.backups.download', $run);
            $this->actingAs($otherAdmin)->get($url)->assertNotFound();
            $this->actingAs($admin)->get($url)
                ->assertOk()->assertDownload('backup.zip')
                ->assertHeader('X-Accel-Redirect', '/_private_backup_zips/'.$filename);
            $this->get('/_private_backup_zips/'.$filename)->assertNotFound();
        } finally {
            @unlink($path);
        }
    }
}
