<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ServerBackupRun extends Model
{
    use HasUuids;

    public const TYPE_DATABASE = 'database';

    public const TYPE_FILES = 'files';

    public const TYPE_INSPECTION = 'inspection';

    public const TYPE_BACKUP_ARCHIVE = 'backup_archive';

    public const TYPE_FILE_IMPORT = 'file_import';

    public const TYPE_MEDIA_ARCHIVE = 'media_archive';

    public const TYPE_FINANCE_ARCHIVE = 'finance_archive';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'type', 'status', 'progress', 'message', 'error_message', 'result',
        'requested_by', 'started_at', 'finished_at', 'return_url', 'notification_dismissed_at',
    ];

    protected $casts = [
        'progress' => 'integer',
        'result' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'notification_dismissed_at' => 'datetime',
    ];

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED], true);
    }

    public function staleAfterMinutes(): int
    {
        return match ($this->type) {
            self::TYPE_DATABASE => 15,
            self::TYPE_INSPECTION => 30,
            self::TYPE_FILE_IMPORT => 360,
            default => 120,
        };
    }

    public function recoverIfStale(): bool
    {
        if ($this->isFinished()) {
            return false;
        }

        $lastActivity = $this->updated_at ?? $this->started_at ?? $this->created_at;
        if ($lastActivity === null || ! $lastActivity->lt(now()->subMinutes($this->staleAfterMinutes()))) {
            return false;
        }

        $this->forceFill([
            'status' => self::STATUS_FAILED,
            'progress' => 100,
            'message' => 'Backup did not complete.',
            'error_message' => 'The queue worker stopped or did not finish this run. Start a queue worker and try again.',
            'finished_at' => now(),
        ])->saveQuietly();

        return true;
    }

    public function shouldShowBackgroundNotice(): bool
    {
        if ($this->status !== self::STATUS_COMPLETED || ! in_array($this->type, [
            self::TYPE_BACKUP_ARCHIVE,
            self::TYPE_MEDIA_ARCHIVE,
            self::TYPE_FINANCE_ARCHIVE,
        ], true)) {
            return true;
        }

        // Restoring a database can bring job history across without its files.
        $archivePath = (string) ($this->result['archive_path'] ?? '');

        return $archivePath !== '' && is_file($archivePath);
    }

    public function payload(): array
    {
        $result = is_array($this->result) ? $this->result : [];
        if ($this->type === self::TYPE_FILES
            && $this->status === self::STATUS_COMPLETED
            && filled($result['run_path'] ?? null)
            && ! filled($result['archive_path'] ?? null)) {
            $snapshotName = basename((string) $result['run_path']);
            $archiveRun = static::query()
                ->where('type', self::TYPE_BACKUP_ARCHIVE)
                ->where('status', self::STATUS_COMPLETED)
                ->where('result->source_mode', 'full')
                ->where('result->source_filename', $snapshotName)
                ->latest('finished_at')
                ->get()
                ->first(function (self $archive): bool {
                    $archivePath = (string) (($archive->result['archive_path'] ?? '') ?: '');
                    return $archivePath !== '' && is_file($archivePath);
                });

            if ($archiveRun instanceof self) {
                $archiveResult = is_array($archiveRun->result) ? $archiveRun->result : [];
                $result['archive_path'] = $archiveResult['archive_path'] ?? null;
                $result['archive_name'] = $archiveResult['archive_name'] ?? 'backup.zip';
            }
        }
        $downloadUrl = $this->status === self::STATUS_COMPLETED && filled($result['archive_path'] ?? null)
            ? route('admin.server.backups.download', $this)
            : null;
        $downloadName = $downloadUrl !== null
            ? basename((string) ($result['archive_name'] ?? 'backup.zip'))
            : null;
        $archivePrepareUrl = $this->type === self::TYPE_FILES
            && $this->status === self::STATUS_COMPLETED
            && filled($result['run_path'] ?? null)
            ? route('admin.server.files.archive', [
                'mode' => 'full',
                'filename' => basename((string) $result['run_path']),
            ])
            : null;

        return [
            'id' => (string) $this->id,
            'type' => (string) $this->type,
            'status' => (string) $this->status,
            'progress' => (int) $this->progress,
            'message' => (string) ($this->message ?? ''),
            'error_message' => (string) ($this->error_message ?? ''),
            'finished' => $this->isFinished(),
            'download_url' => $downloadUrl,
            'download_name' => $downloadName,
            'archive_prepare_url' => $archivePrepareUrl,
            'context' => $this->notificationContext(),
            'return_url' => (string) ($this->return_url ?? ''),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    private function notificationContext(): string
    {
        $result = is_array($this->result) ? $this->result : [];
        $filename = basename((string) ($result['source_filename'] ?? $result['filename'] ?? ''));
        $mode = ucfirst((string) ($result['source_mode'] ?? $result['mode'] ?? ''));
        if ($this->type === self::TYPE_BACKUP_ARCHIVE && $filename === '') {
            $archiveName = basename((string) ($result['archive_name'] ?? ''));
            if (str_starts_with($archiveName, 'file-backup-') && str_ends_with($archiveName, '.zip')) {
                $filename = substr($archiveName, strlen('file-backup-'), -strlen('.zip'));
            }
        }

        return match ($this->type) {
            self::TYPE_DATABASE => filled($result['filename'] ?? null)
                ? 'Backup file: '.basename((string) $result['filename'])
                : 'Database snapshot',
            self::TYPE_FILES => 'Full snapshot of site files',
            self::TYPE_INSPECTION => trim(($mode !== '' ? $mode.' backup' : 'Backup').' contents'.($filename !== '' ? ': '.$filename : '')),
            self::TYPE_BACKUP_ARCHIVE => trim(($mode !== '' ? $mode.' backup ZIP' : 'Backup ZIP').($filename !== '' ? ': '.$filename : '')),
            self::TYPE_FILE_IMPORT => 'Uploaded archive: '.$filename,
            self::TYPE_MEDIA_ARCHIVE => 'All media files',
            self::TYPE_FINANCE_ARCHIVE => 'All finance files',
            default => 'Background operation',
        };
    }
}
