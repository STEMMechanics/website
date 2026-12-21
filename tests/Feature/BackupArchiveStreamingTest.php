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
}
