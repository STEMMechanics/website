<?php

namespace App\Http\Controllers;

use App\Helpers;
use App\Jobs\RunServerBackup;
use App\Models\AuditLog;
use App\Models\InboundSms;
use App\Models\Expense;
use App\Models\Media;
use App\Models\Payment;
use App\Models\SentEmail;
use App\Models\SentSms;
use App\Models\ServerBackupRun;
use App\Models\User;
use App\Models\SquareIgnoredPayment;
use App\Models\SquareWebhookEvent;
use App\Services\FileBackupService;
use App\Services\FileBackupUploadService;
use App\Services\DatabaseBackupService;
use App\Services\SmsFlowMessageService;
use App\Services\SmsFlowService;
use App\Services\SquareWebhookSyncService;
use App\Services\ServerDependencyService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;

class ServerController extends Controller
{
    private const ORPHAN_SCAN_REPORT_FILE = 'server/orphaned-files-report.json';

    public function __construct(
        private readonly DatabaseBackupService $databaseBackupService,
        private readonly FileBackupService $fileBackupService
    ) {}

    public function admin_index(ServerDependencyService $serverDependencyService): View
    {
        $logFiles = $this->getLaravelLogFiles();
        $requestedLogFile = request()->query('file');
        $selectedLogFile = $this->getSelectedLaravelLogFile(is_string($requestedLogFile) ? $requestedLogFile : null, $logFiles);
        $logPath = $this->getLaravelLogPath($selectedLogFile);
        $logData = $this->getFileData($logPath, 300);
        $deployLogPath = $this->getDeployOutputPath();
        $deployLogData = $this->getFileData($deployLogPath, 150);

        return view('admin.server.index', [
            'serverInfo' => $this->getServerInfo(),
            'serverDependencies' => $serverDependencyService->statuses(),
            'deploymentChecks' => app(\App\Services\DeploymentConfigurationService::class)->checks(),
            'logFiles' => $logFiles,
            'selectedLogFile' => $selectedLogFile,
            'todayLogFile' => $this->todayLaravelLogFilename(),
            'logPath' => $logPath,
            'logExists' => $logData['exists'],
            'logSize' => $logData['size'],
            'logModifiedAt' => $logData['modified_at'],
            'logContent' => $logData['content'],
            'deployOutputPath' => $deployLogPath,
            'deployOutputExists' => $deployLogData['exists'],
            'deployOutputModifiedAt' => $deployLogData['modified_at'],
            'deployOutputContent' => $deployLogData['content'],
        ]);
    }

    public function admin_backups(): View
    {
        $this->recoverStaleBackupRuns();
        app(FileBackupUploadService::class)->cleanupAbandonedUploads();

        return view('admin.server.backups', $this->backupViewData(request()));
    }

    public function admin_file_backup_now(Request $request): RedirectResponse|JsonResponse
    {
        return $this->queueBackup($request, ServerBackupRun::TYPE_FILES);
    }

    public function admin_file_backup_upload_start(Request $request, FileBackupUploadService $uploads): JsonResponse
    {
        $validated = $request->validate([
            'filename' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1'],
            'fingerprint' => ['required', 'string', 'max:160'],
        ]);

        try {
            return response()->json([
                'upload' => $uploads->begin(
                    (string) $validated['filename'],
                    (string) $validated['size'],
                    (string) $validated['fingerprint'],
                    (string) $request->user()->id
                ),
            ], 201);
        } catch (\Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function admin_file_backup_upload_status(Request $request, string $uploadId, FileBackupUploadService $uploads): JsonResponse
    {
        try {
            return response()->json([
                'upload' => $uploads->status($uploadId, (string) $request->user()->id),
            ]);
        } catch (\Throwable) {
            abort(404);
        }
    }

    public function admin_file_backup_upload_cancel(Request $request, string $uploadId, FileBackupUploadService $uploads): JsonResponse
    {
        try {
            $uploads->cancelUpload($uploadId, (string) $request->user()->id);

            return response()->json(['cancelled' => true]);
        } catch (\Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function admin_file_backup_upload_chunk(Request $request, string $uploadId, FileBackupUploadService $uploads): JsonResponse
    {
        $range = (string) $request->header('Content-Range', '');
        if (! preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/D', $range, $matches)) {
            return response()->json(['message' => 'The upload chunk range is invalid.'], 422);
        }

        try {
            $stream = $request->getContent(true);
            $status = $uploads->appendChunk(
                $uploadId,
                (string) $request->user()->id,
                (int) $matches[1],
                (int) $matches[2],
                (int) $matches[3],
                $stream
            );

            return response()->json(['upload' => $status]);
        } catch (\Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function admin_file_backup_upload_finish(Request $request, string $uploadId, FileBackupUploadService $uploads): JsonResponse
    {
        try {
            $queued = $uploads->queueCompletedUpload(
                $uploadId,
                (string) $request->user()->id,
                function (array $upload) use ($request): string {
                    $alreadyRunning = ServerBackupRun::query()
                        ->whereIn('type', [ServerBackupRun::TYPE_FILES, ServerBackupRun::TYPE_FILE_IMPORT])
                        ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
                        ->exists();
                    if ($alreadyRunning) {
                        throw new \RuntimeException('A file backup operation is already in progress. Wait for it to finish before starting another.');
                    }

                    $run = ServerBackupRun::query()->create([
                        'type' => ServerBackupRun::TYPE_FILE_IMPORT,
                        'status' => ServerBackupRun::STATUS_QUEUED,
                        'progress' => 0,
                        'message' => 'File backup validation queued…',
                        'result' => [
                            'upload_id' => (string) $upload['upload_id'],
                            'filename' => (string) $upload['filename'],
                        ],
                        'requested_by' => $request->user()?->id,
                        'return_url' => $this->requestedReturnUrl($request),
                    ]);

                    return (string) $run->id;
                }
            );

            $run = ServerBackupRun::query()->findOrFail($queued['run_id']);
            if ($queued['created']) {
                RunServerBackup::dispatch((string) $run->id);
            }

            return response()->json(['run' => $run->fresh()->payload()], 202);
        } catch (\Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function admin_file_backup_show(Request $request, string $mode, string $filename): View|RedirectResponse
    {
        $pathPrefix = trim((string) $request->query('path', ''), '/');

        if (! $this->fileBackupService->hasFreshInspectionManifest()) {
            $run = $this->findOrCreateBackupRun($request, ServerBackupRun::TYPE_INSPECTION, [
                'mode' => $mode,
                'filename' => basename($filename),
            ]);
            if ((string) $run->requested_by === (string) $request->user()?->id) {
                $run->forceFill(['return_url' => $request->fullUrl()])->save();
            }

            return redirect()->route('admin.server.backups');
        }

        return view('admin.server.file-backup', $this->fileBackupViewData($mode, $filename, $pathPrefix));
    }

    public function admin_file_backup_archive(Request $request, string $mode, string $filename): RedirectResponse|JsonResponse
    {
        return $this->queueTrackedOperation($request, ServerBackupRun::TYPE_BACKUP_ARCHIVE, [
            'mode' => $mode,
            'filename' => basename($filename),
        ]);
    }

    public function admin_file_backup_restore(Request $request, string $mode, string $filename): RedirectResponse
    {
        $validated = $request->validate([
            'selected_items' => ['required', 'array', 'min:1'],
            'selected_items.*' => ['required', 'string'],
            'path' => ['nullable', 'string'],
        ]);

        try {
            $summary = $this->fileBackupService->restoreBackupItems(
                $mode,
                $filename,
                (array) $validated['selected_items']
            );
        } catch (\Throwable $e) {
            session()->flash('message', 'File restore failed: '.$e->getMessage());
            session()->flash('message-title', 'Restore failed');
            session()->flash('message-type', 'danger');

            return redirect()->route('admin.server.files.show', [
                'mode' => $mode,
                'filename' => $filename,
            ] + ($request->filled('path') ? ['path' => $request->input('path')] : []));
        }

        session()->flash('message', 'Restored '.number_format((int) $summary['restored_files']).' file(s).');
        session()->flash('message-title', 'Restore complete');
        session()->flash('message-type', 'warning');

        return redirect()->route('admin.server.files.show', [
            'mode' => $mode,
            'filename' => $filename,
        ] + ($request->filled('path') ? ['path' => $request->input('path')] : []));
    }

    public function admin_file_backup_download_selected(Request $request, string $mode, string $filename): SymfonyResponse
    {
        $validated = $request->validate([
            'selected_items' => ['required', 'array', 'min:1'],
            'selected_items.*' => ['required', 'string'],
            'path' => ['nullable', 'string'],
        ]);

        try {
            $summary = $this->fileBackupService->downloadBackupItems(
                $mode,
                $filename,
                (array) $validated['selected_items']
            );
        } catch (\Throwable $e) {
            session()->flash('message', 'File download failed: '.$e->getMessage());
            session()->flash('message-title', 'Download failed');
            session()->flash('message-type', 'danger');

            return redirect()->route('admin.server.files.show', [
                'mode' => $mode,
                'filename' => $filename,
            ] + ($request->filled('path') ? ['path' => $request->input('path')] : []));
        }

        return response()->download($summary['zip_path'], $summary['zip_name'])
            ->deleteFileAfterSend(true);
    }

    public function admin_file_backup_download(Request $request, string $mode, string $filename): SymfonyResponse
    {
        $pathPrefix = trim((string) $request->query('path', ''), '/');
        if ($pathPrefix === '') {
            abort(404);
        }

        $safeFilename = basename($filename);
        $filePath = trim($this->fileBackupService->backupPath($mode, $safeFilename), '/').'/files/'.$pathPrefix;
        $absolutePath = Storage::disk('local')->path($filePath);
        if (! is_file($absolutePath)) {
            abort(404);
        }

        return response()->download($absolutePath, basename($pathPrefix));
    }

    public function admin_database_export(Request $request)
    {
        try {
            $path = $this->databaseBackupService->createBackup();
            $keep = $this->databaseBackupService->resolvedKeepCount();
            $this->databaseBackupService->pruneOldBackups($keep);
        } catch (\Throwable $e) {
            session()->flash('message', 'Database export failed: '.$e->getMessage());
            session()->flash('message-title', 'Export failed');
            session()->flash('message-type', 'danger');

            return redirect()->route('admin.server.backups');
        }

        $filename = basename($path);

        return response()->download($path, $filename, [
            'Content-Type' => 'application/gzip',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function admin_database_backup_now(Request $request): RedirectResponse|JsonResponse
    {
        try {
            $this->databaseBackupService->assertBackupEnvironment();
        } catch (\Throwable $e) {
            $message = 'Database backup unavailable: '.$e->getMessage();

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            session()->flash('message', $message);
            session()->flash('message-title', 'Backup unavailable');
            session()->flash('message-type', 'danger');

            return redirect()->route('admin.server.backups');
        }

        return $this->queueBackup($request, ServerBackupRun::TYPE_DATABASE);
    }

    public function admin_backup_status(ServerBackupRun $backupRun): JsonResponse
    {
        abort_unless((string) $backupRun->requested_by === (string) request()->user()?->id, 404);
        $backupRun->recoverIfStale();

        return response()->json(['run' => $backupRun->fresh()->payload()]);
    }

    public function admin_background_runs(Request $request): JsonResponse
    {
        $userId = (string) $request->user()->id;
        $this->recoverStaleBackupRuns();

        $runs = ServerBackupRun::query()
            ->where('requested_by', $userId)
            ->where(function ($query): void {
                $query->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
                    ->orWhere(function ($finished): void {
                        $finished->whereIn('status', [ServerBackupRun::STATUS_COMPLETED, ServerBackupRun::STATUS_FAILED])
                            ->whereNull('notification_dismissed_at')
                            ->where('finished_at', '>=', now()->subDays(3));
                    });
            })
            ->orderByRaw("CASE WHEN status IN (?, ?) THEN 0 ELSE 1 END", [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->map(fn (ServerBackupRun $run): array => $run->payload())
            ->values();

        $fileBackupBusy = ServerBackupRun::query()
            ->whereIn('type', [ServerBackupRun::TYPE_FILES, ServerBackupRun::TYPE_FILE_IMPORT])
            ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
            ->exists();

        return response()->json([
            'runs' => $runs,
            'file_backup_busy' => $fileBackupBusy,
        ]);
    }

    public function admin_background_run_dismiss(Request $request, ServerBackupRun $backupRun): JsonResponse
    {
        abort_unless((string) $backupRun->requested_by === (string) $request->user()->id, 404);

        $backupRun->forceFill(['notification_dismissed_at' => now()])->save();

        return response()->json(['dismissed' => true]);
    }

    public function admin_backup_download(ServerBackupRun $backupRun): SymfonyResponse
    {
        abort_unless((string) $backupRun->requested_by === (string) request()->user()?->id, 404);
        abort_unless($backupRun->status === ServerBackupRun::STATUS_COMPLETED, 404);
        $path = (string) ($backupRun->result['archive_path'] ?? '');
        $name = basename((string) ($backupRun->result['archive_name'] ?? 'backup.zip'));
        $generatedRoot = realpath(storage_path('app/backups/generated'));
        $realPath = $path !== '' ? realpath($path) : false;

        abort_unless(is_string($generatedRoot) && is_string($realPath) && str_starts_with($realPath, $generatedRoot.DIRECTORY_SEPARATOR) && is_file($realPath), 404);

        return response()->download($realPath, $name, [
            'Content-Type' => 'application/zip',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function admin_database_download(string $filename)
    {
        $safeFilename = basename($filename);
        if (! Str::endsWith($safeFilename, '.sql.gz')) {
            abort(404);
        }

        $path = $this->databaseBackupService->backupPath($safeFilename);
        if (! is_file($path)) {
            abort(404);
        }

        return response()->download($path, $safeFilename, [
            'Content-Type' => 'application/gzip',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function admin_database_restore(string $filename): RedirectResponse
    {
        $safeFilename = basename($filename);
        if (! Str::endsWith($safeFilename, '.sql.gz')) {
            abort(404);
        }

        $path = $this->databaseBackupService->backupPath($safeFilename);
        if (! is_file($path)) {
            abort(404);
        }

        try {
            $this->databaseBackupService->restoreBackup($path);
            session()->flash('message', 'Database restored from backup: '.$safeFilename);
            session()->flash('message-title', 'Rollback complete');
            session()->flash('message-type', 'warning');
        } catch (\Throwable $e) {
            session()->flash('message', 'Database restore failed: '.$e->getMessage());
            session()->flash('message-title', 'Rollback failed');
            session()->flash('message-type', 'danger');
        }

        return redirect()->route('admin.server.backups');
    }

    public function admin_database_delete(string $filename): RedirectResponse
    {
        $safeFilename = basename($filename);
        if (! Str::endsWith($safeFilename, '.sql.gz')) {
            abort(404);
        }

        $path = $this->databaseBackupService->backupPath($safeFilename);
        if (! is_file($path)) {
            abort(404);
        }

        if (! @unlink($path)) {
            session()->flash('message', 'Could not delete backup file: '.$safeFilename);
            session()->flash('message-title', 'Delete failed');
            session()->flash('message-type', 'danger');

            return redirect()->route('admin.server.backups');
        }

        session()->flash('message', 'Backup file deleted: '.$safeFilename);
        session()->flash('message-title', 'Backup deleted');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.server.backups');
    }

    public function admin_database_import(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'database_backup' => ['required', 'file', 'max:512000'], // 500 MB
        ]);

        $file = $validated['database_backup'];
        $originalName = strtolower((string) $file->getClientOriginalName());
        if (! (Str::endsWith($originalName, '.sql') || Str::endsWith($originalName, '.sql.gz'))) {
            return back()->withErrors([
                'database_backup' => 'Please upload a .sql or .sql.gz database backup file.',
            ]);
        }

        $tempPath = null;

        try {
            $storedRelativePath = $file->storeAs(
                'server/database-imports',
                now()->format('Ymd_His').'_'.Str::random(8).'_'.preg_replace('/[^a-zA-Z0-9._-]/', '-', (string) $file->getClientOriginalName())
            );

            if (! is_string($storedRelativePath) || $storedRelativePath === '') {
                throw new \RuntimeException('Upload failed.');
            }

            $tempPath = Storage::disk('local')->path($storedRelativePath);
            $this->databaseBackupService->restoreBackup($tempPath);
            Storage::disk('local')->delete($storedRelativePath);

            session()->flash('message', 'Database import completed successfully.');
            session()->flash('message-title', 'Import complete');
            session()->flash('message-type', 'success');
        } catch (\Throwable $e) {
            if (is_string($tempPath) && is_file($tempPath)) {
                @unlink($tempPath);
            }

            session()->flash('message', 'Database import failed: '.$e->getMessage());
            session()->flash('message-title', 'Import failed');
            session()->flash('message-type', 'danger');
        }

        return redirect()->route('admin.server.backups');
    }

    public function admin_media_download_all(Request $request): RedirectResponse|JsonResponse
    {
        return $this->queueTrackedOperation($request, ServerBackupRun::TYPE_MEDIA_ARCHIVE);
    }

    public function admin_finance_download_all(Request $request): RedirectResponse|JsonResponse
    {
        return $this->queueTrackedOperation($request, ServerBackupRun::TYPE_FINANCE_ARCHIVE);
    }

    public function admin_clear_log(Request $request): RedirectResponse
    {
        $requestedFile = $request->input('file');
        $selectedLogFile = is_string($requestedFile) && $this->isLaravelLogFilename($requestedFile)
            ? $requestedFile
            : $this->getSelectedLaravelLogFile();
        $selectedLogFile ??= $this->todayLaravelLogFilename();
        $logPath = $this->getLaravelLogPath($selectedLogFile);

        file_put_contents($logPath, '');

        session()->flash('message', $selectedLogFile.' has been cleared');
        session()->flash('message-title', 'Log cleared');
        session()->flash('message-type', 'warning');

        return redirect()->route('admin.server.index', ['file' => $selectedLogFile]);
    }

    public function admin_clear_deploy_log(): RedirectResponse
    {
        $logPath = $this->getDeployOutputPath();

        if (!file_exists($logPath)) {
            file_put_contents($logPath, '');
        } else {
            file_put_contents($logPath, '');
        }

        session()->flash('message', 'deploy.log has been cleared');
        session()->flash('message-title', 'Deploy log cleared');
        session()->flash('message-type', 'warning');

        return redirect()->route('admin.server.index');
    }

    public function admin_deploy(Request $request): RedirectResponse|JsonResponse
    {
        app(\App\Services\OnlineVisitors::class)->ensureDisruptionConfirmed($request->boolean('online_visitors_confirmed'));
        $args = [];
        $label = [];
        if ($request->boolean('current')) {
            $args[] = '--current';
            $label[] = 'dev';
        } else {
            $label[] = 'release';
        }
        if ($request->boolean('force')) {
            $args[] = '--force';
            $label[] = 'force';
        }

        $response = $this->startDeployProcess($args, 'Deploy started (' . implode(', ', $label) . ')');
        if ($request->expectsJson()) {
            $success = session()->pull('message-type') === 'success';
            session()->forget('message-title');
            return response()->json(['success' => $success, 'message' => session()->pull('message')], $success ? 202 : 422);
        }

        return $response;
    }

    public function admin_deploy_log(): JsonResponse
    {
        $deployLogPath = $this->getDeployOutputPath();
        $deployLogData = $this->getFileData($deployLogPath, 150);

        return response()->json([
            'exists' => $deployLogData['exists'],
            'modified_at' => $deployLogData['modified_at'],
            'content' => $deployLogData['content'],
        ]);
    }

    public function admin_laravel_log(Request $request): JsonResponse
    {
        $logFiles = $this->getLaravelLogFiles();
        $requestedLogFile = $request->query('file');
        $selectedLogFile = $this->getSelectedLaravelLogFile(is_string($requestedLogFile) ? $requestedLogFile : null, $logFiles);
        $laravelLogPath = $this->getLaravelLogPath($selectedLogFile);
        $laravelLogData = $this->getFileData($laravelLogPath, 300);

        return response()->json([
            'file' => $selectedLogFile,
            'files' => $logFiles,
            'today_file' => $this->todayLaravelLogFilename(),
            'path' => $laravelLogPath,
            'exists' => $laravelLogData['exists'],
            'size' => $laravelLogData['size'],
            'modified_at' => $laravelLogData['modified_at'],
            'content' => $laravelLogData['content'],
        ]);
    }

    public function admin_orphans(): View
    {
        return view('admin.server.orphans', [
            'report' => $this->getOrphanScanReport(),
        ]);
    }

    public function admin_orphans_scan(): RedirectResponse
    {
        $report = $this->buildOrphanScanReport();
        Storage::disk('local')->put(self::ORPHAN_SCAN_REPORT_FILE, json_encode($report, JSON_PRETTY_PRINT));

        session()->flash('message', 'Orphan file scan completed');
        session()->flash('message-title', 'Scan complete');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.server.orphans');
    }

    public function admin_orphans_file(Request $request): SymfonyResponse
    {
        $diskName = (string) $request->query('disk', '');
        $path = ltrim((string) $request->query('path', ''), '/');
        $download = $request->boolean('download');

        if (! in_array($diskName, ['local', 'media'], true) || $path === '') {
            abort(404, 'File not found');
        }

        if (! Storage::disk($diskName)->exists($path)) {
            abort(404, 'File not found');
        }

        $absolutePath = Storage::disk($diskName)->path($path);
        $realPath = realpath($absolutePath);
        $rootPath = realpath(Storage::disk($diskName)->path('/'));
        if ($realPath === false || $rootPath === false || ! str_starts_with($realPath, rtrim($rootPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
            abort(403);
        }

        $filename = basename($path);

        if ($download) {
            return response()->download($realPath, $filename);
        }

        return response()->file($realPath, [
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    public function admin_orphans_download_all(Request $request)
    {
        $report = $this->getOrphanScanReport();
        if (! is_array($report)) {
            session()->flash('message', 'Run an orphan scan first.');
            session()->flash('message-title', 'No scan results');
            session()->flash('message-type', 'warning');

            return redirect()->route('admin.server.orphans');
        }

        $scope = (string) $request->query('scope', 'orphan_all');
        $files = $this->resolveOrphanDownloadFiles($report, $scope);
        if ($files === []) {
            session()->flash('message', 'No files available for this download scope.');
            session()->flash('message-title', 'Nothing to download');
            session()->flash('message-type', 'warning');

            return redirect()->route('admin.server.orphans');
        }

        if (! $this->isCommandAvailable('zip')) {
            session()->flash('message', 'The `zip` command is not available on this server.');
            session()->flash('message-title', 'Download unavailable');
            session()->flash('message-type', 'danger');

            return redirect()->route('admin.server.orphans');
        }

        $filename = 'orphaned-files-'.$scope.'-'.now()->format('Ymd-His').'.zip';

        return $this->streamArbitraryFilesAsZip($files, $filename);
    }

    public function admin_orphans_delete_file(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'disk' => ['required', 'in:local,media'],
            'path' => ['required', 'string', 'max:2000'],
        ]);

        $report = $this->getOrphanScanReport();
        if (! is_array($report)) {
            session()->flash('message', 'Run an orphan scan first.');
            session()->flash('message-title', 'No scan results');
            session()->flash('message-type', 'warning');

            return redirect()->route('admin.server.orphans');
        }

        $disk = (string) $validated['disk'];
        $path = ltrim(trim((string) $validated['path']), '/');
        if ($path === '' || str_contains($path, '..')) {
            abort(403);
        }

        $orphanFiles = collect($this->resolveOrphanDownloadFiles($report, 'orphan_all'));
        $isOrphanPath = $orphanFiles->contains(fn (array $entry) => (string) ($entry['disk'] ?? '') === $disk && (string) ($entry['path'] ?? '') === $path);
        if (! $isOrphanPath) {
            session()->flash('message', 'The selected file is not in the current orphan list.');
            session()->flash('message-title', 'Delete blocked');
            session()->flash('message-type', 'warning');

            return redirect()->route('admin.server.orphans');
        }

        if (! Storage::disk($disk)->exists($path)) {
            session()->flash('message', 'File does not exist anymore.');
            session()->flash('message-title', 'Already removed');
            session()->flash('message-type', 'warning');
            $this->refreshOrphanScanReport();

            return redirect()->route('admin.server.orphans');
        }

        $deleted = Storage::disk($disk)->delete($path);
        $this->refreshOrphanScanReport();

        if (! $deleted) {
            session()->flash('message', 'Unable to delete orphan file.');
            session()->flash('message-title', 'Delete failed');
            session()->flash('message-type', 'danger');

            return redirect()->route('admin.server.orphans');
        }

        session()->flash('message', 'Orphan file deleted: '.$path);
        session()->flash('message-title', 'File deleted');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.server.orphans');
    }

    public function admin_orphans_delete_all(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'scope' => ['required', 'in:orphan_all,orphan_expense,orphan_media'],
        ]);

        $report = $this->getOrphanScanReport();
        if (! is_array($report)) {
            session()->flash('message', 'Run an orphan scan first.');
            session()->flash('message-title', 'No scan results');
            session()->flash('message-type', 'warning');

            return redirect()->route('admin.server.orphans');
        }

        $scope = (string) $validated['scope'];
        $files = $this->resolveOrphanDownloadFiles($report, $scope);
        if ($files === []) {
            session()->flash('message', 'No orphan files found for this scope.');
            session()->flash('message-title', 'Nothing to delete');
            session()->flash('message-type', 'warning');

            return redirect()->route('admin.server.orphans');
        }

        $deleted = 0;
        foreach ($files as $entry) {
            $disk = (string) ($entry['disk'] ?? '');
            $path = ltrim((string) ($entry['path'] ?? ''), '/');
            if (! in_array($disk, ['local', 'media'], true) || $path === '' || str_contains($path, '..')) {
                continue;
            }

            if (Storage::disk($disk)->exists($path) && Storage::disk($disk)->delete($path)) {
                $deleted++;
            }
        }

        $this->refreshOrphanScanReport();

        session()->flash('message', 'Deleted '.number_format($deleted).' orphan file(s).');
        session()->flash('message-title', 'Bulk delete complete');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.server.orphans');
    }

    public function admin_square_webhooks(Request $request): View
    {
        $query = SquareWebhookEvent::query();

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->where('event_id', 'like', '%'.$search.'%')
                    ->orWhere('event_type', 'like', '%'.$search.'%')
                    ->orWhere('payment_id', 'like', '%'.$search.'%');
            });
        }

        if ($request->filled('event_type')) {
            $eventType = trim((string) $request->query('event_type', ''));
            if ($eventType !== '') {
                $query->where('event_type', $eventType);
            }
        }

        app(\App\Services\SiteListControls::class)->apply($query);
        $query->reorder();
        $page = max(1, (int) $request->query('page', 1));
        $groupKeySql = $this->squareWebhookGroupKeySql();
        $groupPage = DB::query()
            ->fromSub(
                (clone $query)->selectRaw('id, event_type, created_at, processed_at, '.$groupKeySql.' as group_key'),
                'square_webhook_event_groups'
            )
            ->selectRaw('group_key, MAX(processed_at) as latest_processed_at, MAX(id) as latest_id, MAX(created_at) as latest_created_at, MAX(event_type) as latest_event_type')
            ->groupBy('group_key')
            ->orderByDesc('latest_processed_at')
            ->orderByDesc('latest_id')
            ->when($request->filled('list_sort'), function ($groups) use ($request) {
                $column = ['event_type' => 'latest_event_type', 'created_at' => 'latest_created_at', 'processed_at' => 'latest_processed_at'][$request->query('list_sort')];
                $groups->reorder($column, $request->query('list_direction') ?: 'asc')->orderBy('group_key');
            })->paginate(\App\Support\ListPageSize::resolve(25, 'page'), ['*'], 'page', $page)
            ->onEachSide(1);

        $groupKeys = collect($groupPage->items())
            ->pluck('group_key')
            ->filter(fn ($groupKey): bool => is_string($groupKey) && $groupKey !== '')
            ->values();

        $standaloneEventIds = [];
        $squarePaymentIds = [];
        foreach ($groupKeys as $groupKey) {
            if (str_starts_with($groupKey, 'pid:')) {
                $squarePaymentIds[] = substr($groupKey, 4);
                continue;
            }

            if (str_starts_with($groupKey, 'event:')) {
                $eventId = (int) substr($groupKey, 6);
                if ($eventId > 0) {
                    $standaloneEventIds[] = $eventId;
                }
            }
        }

        $events = collect();
        if ($squarePaymentIds !== []) {
            $paymentEvents = SquareWebhookEvent::query()
                ->with('customerPayment')
                ->where(function ($builder) use ($squarePaymentIds): void {
                    $builder->whereIn('payload->data->object->payment->id', $squarePaymentIds)
                        ->orWhereIn('payload->data->object->refund->payment_id', $squarePaymentIds);
                })
                ->orderByDesc('processed_at')
                ->orderByDesc('id')
                ->get();
            $events = $events->concat($paymentEvents);
        }

        if ($standaloneEventIds !== []) {
            $standaloneEvents = SquareWebhookEvent::query()
                ->with('customerPayment')
                ->whereIn('id', $standaloneEventIds)
                ->orderByDesc('processed_at')
                ->orderByDesc('id')
                ->get();
            $events = $events->concat($standaloneEvents);
        }

        $events = $events
            ->unique('id')
            ->values();

        $squarePaymentIds = $events
            ->map(fn (SquareWebhookEvent $event): string => $this->extractSquarePaymentIdFromPayload(is_array($event->payload) ? $event->payload : null))
            ->filter(fn (string $id): bool => $id !== '')
            ->unique()
            ->values();
        $ignoredIds = SquareIgnoredPayment::query()
            ->whereIn('square_payment_id', $squarePaymentIds->all())
            ->pluck('square_payment_id')
            ->all();
        $ignoredLookup = array_fill_keys($ignoredIds, true);

        $events = $events->map(function (SquareWebhookEvent $event) use ($ignoredLookup) {
            $squarePaymentId = $this->extractSquarePaymentIdFromPayload(is_array($event->payload) ? $event->payload : null);
            $event->setAttribute('square_payment_id', $squarePaymentId);
            $event->setAttribute('is_ignored', $squarePaymentId !== '' && isset($ignoredLookup[$squarePaymentId]));
            $event->setAttribute('amount_cents', $this->extractSquareAmountCentsFromPayload(is_array($event->payload) ? $event->payload : null));
            $event->setAttribute('amount_currency', $this->extractSquareAmountCurrencyFromPayload(is_array($event->payload) ? $event->payload : null));

            return $event;
        });

        $groupedEvents = $events
            ->groupBy(function (SquareWebhookEvent $event): string {
                $squarePaymentId = trim((string) ($event->square_payment_id ?? ''));

                return $squarePaymentId !== '' ? 'pid:'.$squarePaymentId : 'event:'.$event->id;
            });

        $orderedGroupedEvents = $groupKeys
            ->map(fn (string $groupKey) => $groupedEvents->get($groupKey))
            ->filter()
            ->values();

        $eventTypes = SquareWebhookEvent::query()
            ->select('event_type')
            ->whereNotNull('event_type')
            ->groupBy('event_type')
            ->orderBy('event_type')
            ->pluck('event_type')
            ->all();

        return view('admin.server.square-events', [
            'groupedEvents' => $orderedGroupedEvents,
            'groupPage' => $groupPage,
            'eventTypes' => $eventTypes,
            'ignoreReasonOptions' => $this->squareIgnoreReasonOptions(),
        ]);
    }

    public function admin_square_webhooks_sync(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'only_unlinked' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        $onlyUnlinked = (bool) ($validated['only_unlinked'] ?? true);
        $limit = max(0, (int) ($validated['limit'] ?? 0));

        $params = [];
        if ($onlyUnlinked) {
            $params['--only-unlinked'] = true;
        }
        if ($limit > 0) {
            $params['--limit'] = $limit;
        }

        $exitCode = Artisan::call('square:events:sync', $params);
        $output = trim((string) Artisan::output());
        $summary = $output !== '' ? $output : 'Square event sync finished.';

        session()->flash('message', $summary);
        session()->flash('message-title', $exitCode === 0 ? 'Square event sync complete' : 'Square event sync finished with errors');
        session()->flash('message-type', $exitCode === 0 ? 'success' : 'warning');

        return redirect()->route('admin.server.square-events', $request->only(['search', 'event_type']));
    }

    public function admin_sent_emails(Request $request): View
    {
        $query = SentEmail::query();

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->where('id', 'like', '%'.$search.'%')
                    ->orWhere('recipient', 'like', '%'.$search.'%')
                    ->orWhere('mailable_class', 'like', '%'.$search.'%')
                    ->orWhere('error_message', 'like', '%'.$search.'%');
            });
        }

        $status = trim((string) $request->query('status', ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        $emails = $query
            ->orderByDesc('created_at')
            ->tap(fn ($listingQuery) => app(\App\Services\SiteListControls::class)->apply($listingQuery))->paginate(\App\Support\ListPageSize::resolve(25))
            ->onEachSide(1);

        return view('admin.server.sent-emails', [
            'emails' => $emails,
            'statuses' => [
            SentEmail::STATUS_SCHEDULED,
            SentEmail::STATUS_QUEUED,
            SentEmail::STATUS_SENT,
            SentEmail::STATUS_SKIPPED,
            SentEmail::STATUS_FAILED,
        ],
    ]);
    }

    public function admin_sent_sms(Request $request, SmsFlowService $smsFlowService, SmsFlowMessageService $smsFlowMessageService): View
    {
        $query = SentSms::query()->with('initiatedBy');

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->where('id', 'like', '%'.$search.'%')
                    ->orWhere('recipient', 'like', '%'.$search.'%')
                    ->orWhere('recipient_name', 'like', '%'.$search.'%')
                    ->orWhere('message', 'like', '%'.$search.'%')
                    ->orWhere('reference', 'like', '%'.$search.'%')
                    ->orWhere('provider_message_id', 'like', '%'.$search.'%')
                    ->orWhere('origin', 'like', '%'.$search.'%')
                    ->orWhere('error_message', 'like', '%'.$search.'%')
                    ->orWhere('initiated_by_name', 'like', '%'.$search.'%');
            });
        }

        $status = trim((string) $request->query('status', ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        $balance = null;
        $balanceError = null;
        if ($smsFlowService->isConfigured()) {
            try {
                $balance = $smsFlowMessageService->accountBalance();
            } catch (\Throwable $exception) {
                report($exception);
                $balanceError = $exception->getMessage();
            }
        } else {
            $balanceError = 'SMSFlow API key is not configured.';
        }

        $messages = $query
            ->orderByDesc('created_at')
            ->tap(fn ($listingQuery) => app(\App\Services\SiteListControls::class)->apply($listingQuery))->paginate(\App\Support\ListPageSize::resolve(25))
            ->onEachSide(1);

        $recipientLookup = $this->buildSmsRecipientLookup($smsFlowService);
        $messages->getCollection()->transform(function (SentSms $sms) use ($recipientLookup, $smsFlowService): SentSms {
            $recipient = trim((string) $sms->recipient);
            $normalizedRecipient = null;

            try {
                $normalizedRecipient = $smsFlowService->normalizePhoneNumber($recipient);
            } catch (\Throwable) {
                $normalizedRecipient = null;
            }

            $recipientPhoneDisplay = trim((string) (formatPhoneNumber($recipient) ?: $recipient));
            $recipientLookupEntry = $normalizedRecipient !== null ? ($recipientLookup[$normalizedRecipient] ?? null) : null;
            $recipientDisplayName = trim((string) ($sms->recipient_name ?: ($recipientLookupEntry['name'] ?? '')));
            $responseStatusLabel = $this->humanReadableSmsResponseStatus(
                $sms->response_status,
                (string) $sms->status
            );

            $sms->setAttribute('recipient_phone_display', $recipientPhoneDisplay !== '' ? $recipientPhoneDisplay : $recipient);
            $sms->setAttribute('recipient_display_name', $recipientDisplayName !== '' ? $recipientDisplayName : null);
            $sms->setAttribute('recipient_user_id', $recipientLookupEntry['id'] ?? null);
            $sms->setAttribute('response_status_label', $responseStatusLabel);

            return $sms;
        });

        $unacknowledgedReplyCount = InboundSms::query()
            ->where('provider', 'smsflow')
            ->where('topic', 'sms.incoming')
            ->unacknowledged()
            ->count();

        $replies = InboundSms::query()
            ->with(['sentSms.initiatedBy', 'acknowledgedBy'])
            ->where('provider', 'smsflow')
            ->where('topic', 'sms.incoming')
            ->orderByDesc('received_at')
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        $replies = $replies->map(function (InboundSms $reply) use ($recipientLookup, $smsFlowService): InboundSms {
            $matchedSms = $reply->sentSms;

            if ($matchedSms instanceof SentSms) {
                $recipient = trim((string) $matchedSms->recipient);
                $normalizedRecipient = null;

                try {
                    $normalizedRecipient = $smsFlowService->normalizePhoneNumber($recipient);
                } catch (\Throwable) {
                    $normalizedRecipient = null;
                }

                $recipientPhoneDisplay = trim((string) (formatPhoneNumber($recipient) ?: $recipient));
                $recipientLookupEntry = $normalizedRecipient !== null ? ($recipientLookup[$normalizedRecipient] ?? null) : null;
                $recipientDisplayName = trim((string) ($matchedSms->recipient_name ?: ($recipientLookupEntry['name'] ?? '')));

                $matchedSms->setAttribute('recipient_phone_display', $recipientPhoneDisplay !== '' ? $recipientPhoneDisplay : $recipient);
                $matchedSms->setAttribute('recipient_display_name', $recipientDisplayName !== '' ? $recipientDisplayName : null);
                $matchedSms->setAttribute('recipient_user_id', $recipientLookupEntry['id'] ?? null);
                $matchedSms->setAttribute('sent_at_label', $matchedSms->sent_at?->format('M j, Y g:i a') ?? ($matchedSms->created_at?->format('M j, Y g:i a') ?? '-'));
            }

            $reply->setAttribute('reply_from_display', formatPhoneNumber((string) $reply->originator) ?: (string) $reply->originator);
            $reply->setAttribute('is_acknowledged', $reply->acknowledged_at !== null);

            return $reply;
        });

        $repliesBySentSmsId = $replies
            ->filter(fn (InboundSms $reply): bool => $reply->sent_sms_id !== null)
            ->groupBy(fn (InboundSms $reply): string => (string) $reply->sent_sms_id)
            ->sortByDesc(function ($threadReplies): int {
                $latestReply = collect($threadReplies)
                    ->sortByDesc(fn (InboundSms $reply): int => (int) ($reply->received_at->timestamp ?? $reply->created_at->timestamp ?? 0))
                    ->first();

                return (int) ($latestReply->received_at->timestamp ?? $latestReply->created_at->timestamp ?? 0);
            });

        $unmatchedReplies = $replies
            ->filter(fn (InboundSms $reply): bool => $reply->sent_sms_id === null)
            ->sortByDesc(fn (InboundSms $reply): int => (int) ($reply->received_at->timestamp ?? $reply->created_at->timestamp ?? 0))
            ->values();

        return view('admin.server.sent-sms', [
            'messages' => $messages,
            'replies' => $replies,
            'repliesBySentSmsId' => $repliesBySentSmsId,
            'unmatchedReplies' => $unmatchedReplies,
            'unacknowledgedReplyCount' => $unacknowledgedReplyCount,
            'statuses' => [
                SentSms::STATUS_QUEUED,
                SentSms::STATUS_SENT,
                SentSms::STATUS_FAILED,
            ],
            'balance' => $balance,
            'balanceError' => $balanceError,
            'smsFlowConfigured' => $smsFlowService->isConfigured(),
        ]);
    }

    public function admin_sent_sms_store(
        Request $request,
        SmsFlowService $smsFlowService,
        SmsFlowMessageService $smsFlowMessageService
    ): RedirectResponse {
        $validated = $request->validate([
            'recipient' => ['required', 'string', 'max:500'],
            'message' => ['required', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);

        if (! $smsFlowService->isConfigured()) {
            session()->flash('message', 'SMSFlow API key is not configured.');
            session()->flash('message-title', 'SMS not sent');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        [$recipientList, $invalidRecipients] = $this->parseSmsRecipients(
            (string) $validated['recipient'],
            $smsFlowService
        );

        if ($invalidRecipients !== []) {
            $message = 'Invalid recipient number'.(count($invalidRecipients) === 1 ? '' : 's').': '.implode(', ', $invalidRecipients).'.';
            session()->flash('message', $message);
            session()->flash('message-title', 'SMS not sent');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        if ($recipientList === []) {
            session()->flash('message', 'Enter at least one recipient number.');
            session()->flash('message-title', 'SMS not sent');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        $successfulSends = 0;
        $failedSends = [];

        foreach ($recipientList as $recipient) {
            try {
                $smsFlowMessageService->send(
                    $recipient,
                    (string) $validated['message'],
                    [
                        'origin' => 'admin.server.sent-sms',
                        'reference' => trim((string) ($validated['reference'] ?? '')) ?: null,
                        'initiated_by_user_id' => (string) (Auth::id() ?? ''),
                        'initiated_by_name' => trim((string) ((Auth::user()->firstname ?? '').' '.(Auth::user()->surname ?? ''))) ?: null,
                        'context' => [
                            'source' => 'admin.server.sent-sms',
                        ],
                    ]
                );
                $successfulSends++;
            } catch (\Throwable $exception) {
                report($exception);
                $failedSends[] = [
                    'recipient' => $recipient,
                    'error' => $exception->getMessage(),
                ];
            }
        }

        if ($successfulSends === 0) {
            $errorMessage = 'SMS send failed.';
            if ($failedSends !== []) {
                $errorMessage .= ' '.implode(' ', array_map(
                    fn (array $failure): string => $failure['recipient'].': '.$failure['error'],
                    array_slice($failedSends, 0, 2)
                ));
            }

            session()->flash('message', $errorMessage);
            session()->flash('message-title', 'SMS failed');
            session()->flash('message-type', 'danger');

            return redirect()->back();
        }

        $message = 'SMS sent to '.$successfulSends.' recipient'.($successfulSends === 1 ? '' : 's').'.';
        if ($failedSends !== []) {
            $message .= ' '.count($failedSends).' recipient'.(count($failedSends) === 1 ? ' was' : 's were').' skipped because delivery failed.';
        }

        session()->flash('message', $message);
        session()->flash('message-title', $failedSends === [] ? 'SMS queued' : 'SMS queued with warnings');
        session()->flash('message-type', $failedSends === [] ? 'success' : 'warning');

        return redirect()->back();
    }

    public function admin_sent_sms_reply_acknowledge(Request $request, InboundSms $inboundSms): RedirectResponse|JsonResponse
    {
        if ($inboundSms->acknowledged_at === null) {
            $inboundSms->acknowledged_at = now();
            $inboundSms->acknowledged_by_user_id = Auth::id();
            $inboundSms->save();
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'ok' => true,
                'inbound_sms' => [
                    'id' => $inboundSms->id,
                    'acknowledged_at' => $inboundSms->acknowledged_at?->toIso8601String(),
                ],
            ]);
        }

        session()->flash('message', 'Reply acknowledged.');
        session()->flash('message-title', 'Reply updated');
        session()->flash('message-type', 'success');

        return redirect()->back();
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private function parseSmsRecipients(string $recipientInput, SmsFlowService $smsFlowService): array
    {
        $parts = preg_split('/\s*;\s*/', trim($recipientInput)) ?: [];
        $recipients = [];
        $invalidRecipients = [];

        foreach ($parts as $part) {
            $recipient = trim((string) $part);
            if ($recipient === '') {
                continue;
            }

            try {
                $smsFlowService->normalizePhoneNumber($recipient);
                $recipients[] = $recipient;
            } catch (\Throwable) {
                $invalidRecipients[] = $recipient;
            }
        }

        $recipients = collect($recipients)
            ->map(fn (string $recipient): string => trim($recipient))
            ->filter(fn (string $recipient): bool => $recipient !== '')
            ->values()
            ->all();

        return [$recipients, array_values(array_unique($invalidRecipients))];
    }

    /**
     * @return array<string, array{id: string, name: string}>
     */
    private function buildSmsRecipientLookup(SmsFlowService $smsFlowService): array
    {
        $lookup = [];

        User::query()
            ->select(['id', 'firstname', 'surname', 'email', 'phone', 'anonymized_at'])
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->get()
            ->each(function (User $user) use (&$lookup, $smsFlowService): void {
                $phone = trim((string) ($user->phone ?? ''));
                if ($phone === '') {
                    return;
                }

                try {
                    $normalized = $smsFlowService->normalizePhoneNumber($phone);
                } catch (\Throwable) {
                    return;
                }

                $name = trim((string) $user->getName());
                if ($name === '') {
                    return;
                }

                if (! array_key_exists($normalized, $lookup) || ($lookup[$normalized]['name'] === 'deleted' && $name !== 'deleted')) {
                    $lookup[$normalized] = [
                        'id' => (string) $user->id,
                        'name' => $name,
                    ];
                }
            });

        return $lookup;
    }

    private function humanReadableSmsResponseStatus(?int $responseStatus, string $status): string
    {
        if ($responseStatus === null) {
            return $status === SentSms::STATUS_FAILED ? 'Failed' : '-';
        }

        $statusText = SymfonyResponse::$statusTexts[$responseStatus] ?? 'HTTP '.$responseStatus;

        return $responseStatus.' - '.$statusText;
    }

    public function admin_audit(Request $request): View
    {
        $this->authorize('viewAny', AuditLog::class);

        $query = AuditLog::query()->with('actor');

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->where('auditable_type', 'like', '%'.$search.'%')
                    ->orWhere('auditable_id', 'like', '%'.$search.'%')
                    ->orWhere('event', 'like', '%'.$search.'%')
                    ->orWhere('ip_address', 'like', '%'.$search.'%')
                    ->orWhere('url', 'like', '%'.$search.'%')
                    ->orWhereHas('actor', function ($actorQuery) use ($search): void {
                        $actorQuery->where('email', 'like', '%'.$search.'%')
                            ->orWhere('firstname', 'like', '%'.$search.'%')
                            ->orWhere('surname', 'like', '%'.$search.'%');
                    });
            });
        }

        if ($request->filled('event')) {
            $event = trim((string) $request->query('event', ''));
            if ($event !== '') {
                $query->where('event', $event);
            }
        }

        $logs = $query->orderByDesc('created_at')->tap(fn ($listingQuery) => app(\App\Services\SiteListControls::class)->apply($listingQuery))->paginate(\App\Support\ListPageSize::resolve(25))->onEachSide(1);
        $totalRecords = AuditLog::query()->count();
        $oldestRecordAt = AuditLog::query()->min('created_at');
        $tableSizeBytes = $this->auditLogTableSizeBytes();
        $tableSizeHuman = $tableSizeBytes !== null ? Helpers::bytesToString($tableSizeBytes) : null;
        $events = AuditLog::query()
            ->select('event')
            ->whereNotNull('event')
            ->groupBy('event')
            ->orderBy('event')
            ->pluck('event')
            ->all();

        return view('admin.server.audit', [
            'logs' => $logs,
            'events' => $events,
            'auditMeta' => [
                'table_size_bytes' => $tableSizeBytes,
                'table_size_human' => $tableSizeHuman,
                'oldest_record_at' => $oldestRecordAt,
                'total_records' => $totalRecords,
            ],
        ]);
    }

    public function admin_audit_prune(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', AuditLog::class);

        $validated = $request->validate([
            'prune_days' => ['required', 'integer', 'min:7', 'max:3650'],
            'event' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $pruneDays = (int) $validated['prune_days'];
        $cutoff = now()->subDays($pruneDays)->startOfDay();
        $deleted = AuditLog::query()
            ->where('created_at', '<', $cutoff)
            ->delete();

        session()->flash('message', 'Pruned '.number_format((int) $deleted).' audit records older than '.$pruneDays.' days.');
        session()->flash('message-title', 'Audit logs pruned');
        session()->flash('message-type', 'success');

        $redirectParams = [];
        if (trim((string) ($validated['event'] ?? '')) !== '') {
            $redirectParams['event'] = trim((string) $validated['event']);
        }
        if (trim((string) ($validated['search'] ?? '')) !== '') {
            $redirectParams['search'] = trim((string) $validated['search']);
        }

        return redirect()->route('admin.server.audit', $redirectParams);
    }

    public function admin_square_webhook_show(SquareWebhookEvent $event): View
    {
        $event->loadMissing('customerPayment');
        $payload = is_array($event->payload) ? $event->payload : null;
        $squarePaymentId = $this->extractSquarePaymentIdFromPayload($payload);
        $ignoredRecord = $squarePaymentId !== ''
            ? SquareIgnoredPayment::query()->where('square_payment_id', $squarePaymentId)->first()
            : null;

        return view('admin.server.square-event-show', [
            'event' => $event,
            'payloadPretty' => json_encode($event->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'squarePaymentId' => $squarePaymentId,
            'amountCents' => $this->extractSquareAmountCentsFromPayload($payload),
            'amountCurrency' => $this->extractSquareAmountCurrencyFromPayload($payload),
            'ignoredRecord' => $ignoredRecord,
            'ignoreReasonOptions' => $this->squareIgnoreReasonOptions(),
        ]);
    }

    public function admin_square_webhook_ignore(Request $request, SquareWebhookEvent $event): RedirectResponse
    {
        $validated = $request->validate([
            'reason_code' => ['required', 'string', Rule::in(array_keys($this->squareIgnoreReasonOptions()))],
            'reason_other' => ['nullable', 'string', 'max:1000'],
        ]);

        $payload = is_array($event->payload) ? $event->payload : [];
        $squarePaymentId = $this->extractSquarePaymentIdFromPayload($payload);
        if ($squarePaymentId === '') {
            session()->flash('message', 'This webhook does not contain a Square payment ID to ignore.');
            session()->flash('message-title', 'Ignore failed');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        $reason = $this->resolveSquareIgnoreReason($validated);
        if ($reason === null) {
            session()->flash('message', 'A reason is required to ignore this payment.');
            session()->flash('message-title', 'Ignore failed');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        $linkedPayment = Payment::query()
            ->where('square_integration_meta->square_payment_id', $squarePaymentId)
            ->first();

        $deletedLinkedPaymentId = null;
        if ($linkedPayment instanceof Payment) {
            if (! $this->canDeleteIgnoredAutoImportedPayment($linkedPayment)) {
                session()->flash('message', 'Cannot ignore Square payment '.$squarePaymentId.' because linked payment #'.$linkedPayment->id.' has financial links (or is not an auto-imported unallocated POS payment).');
                session()->flash('message-title', 'Ignore blocked');
                session()->flash('message-type', 'danger');

                return redirect()->back();
            }

            $deletedLinkedPaymentId = (int) $linkedPayment->id;
            $linkedPayment->delete();
        }

        SquareIgnoredPayment::query()->updateOrCreate(
            ['square_payment_id' => $squarePaymentId],
            [
                'reason' => $reason,
                'created_by' => Auth::id(),
            ]
        );

        $relatedEvents = $this->relatedSquareWebhookEvents($squarePaymentId);
        foreach ($relatedEvents as $relatedEvent) {
            if ($relatedEvent->payment_id !== null) {
                $relatedEvent->payment_id = null;
                $relatedEvent->save();
            }
        }

        $message = 'Square payment '.$squarePaymentId.' is now ignored for future sync runs.';
        if ($deletedLinkedPaymentId !== null) {
            $message .= ' Auto-imported payment #'.$deletedLinkedPaymentId.' was removed.';
        }
        session()->flash('message', $message);
        session()->flash('message-title', 'Ignore rule saved');
        session()->flash('message-type', 'success');

        return redirect()->back();
    }

    public function admin_square_webhook_unignore(SquareWebhookEvent $event, SquareWebhookSyncService $syncService): RedirectResponse
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $squarePaymentId = $this->extractSquarePaymentIdFromPayload($payload);
        if ($squarePaymentId === '') {
            session()->flash('message', 'This webhook does not contain a Square payment ID.');
            session()->flash('message-title', 'Unignore failed');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        SquareIgnoredPayment::query()->where('square_payment_id', $squarePaymentId)->delete();

        $relatedEvents = $this->relatedSquareWebhookEvents($squarePaymentId);
        $processed = 0;
        $errors = 0;
        foreach ($relatedEvents as $relatedEvent) {
            try {
                $syncService->syncPayload(is_array($relatedEvent->payload) ? $relatedEvent->payload : [], $relatedEvent);
                $processed++;
            } catch (\Throwable) {
                $errors++;
            }
        }

        $message = 'Ignore rule removed for Square payment '.$squarePaymentId.'.';
        if ($processed > 0) {
            $message .= ' Reprocessed '.$processed.' related webhook event(s).';
        }
        if ($errors > 0) {
            $message .= ' '.$errors.' event(s) failed while reprocessing.';
        }

        session()->flash('message', $message);
        session()->flash('message-title', $errors === 0 ? 'Ignore rule removed' : 'Ignore removed with warnings');
        session()->flash('message-type', $errors === 0 ? 'success' : 'warning');

        return redirect()->back();
    }

    private function startDeployProcess(array $args, string $successTitle): RedirectResponse
    {
        $scriptPath = $this->getDeployScriptPath();
        $outputPath = $this->getDeployOutputPath();

        if (!function_exists('exec')) {
            session()->flash('message', 'Cannot run deploy script: PHP exec() is disabled');
            session()->flash('message-title', 'Deploy not started');
            session()->flash('message-type', 'danger');
            return redirect()->route('admin.server.index');
        }

        if (!is_file($scriptPath)) {
            session()->flash('message', "Deploy script not found at $scriptPath");
            session()->flash('message-title', 'Deploy not started');
            session()->flash('message-type', 'danger');
            return redirect()->route('admin.server.index');
        }

        if (!is_executable($scriptPath)) {
            session()->flash('message', "Deploy script is not executable: $scriptPath");
            session()->flash('message-title', 'Deploy not started');
            session()->flash('message-type', 'danger');
            return redirect()->route('admin.server.index');
        }

        $outputDir = dirname($outputPath);
        if (!is_dir($outputDir)) {
            @mkdir($outputDir, 0775, true);
        }

        $argString = '';
        foreach ($args as $arg) {
            $argString .= ' ' . escapeshellarg($arg);
        }

        $deployCommand = escapeshellarg($scriptPath) . $argString;
        $timestampedCommand = 'set -o pipefail; '.$deployCommand . " 2>&1 | awk '{ print strftime(\"[%Y-%m-%d %H:%M:%S]\"), \$0; fflush(); }'; deploy_exit=\$?; echo \"Deployment process exited with code \$deploy_exit\"; exit \$deploy_exit";

        @file_put_contents(
            $outputPath,
            '[' . date('Y-m-d H:i:s') . '] Starting deploy command: ' . $deployCommand . PHP_EOL .
            '[' . date('Y-m-d H:i:s') . '] Updates may be delayed while the deploy script runs. Please wait and refresh the page after a few moments.' . PHP_EOL
        );

        $command = sprintf(
            'nohup bash -lc %s >> %s 2>&1 & echo $!',
            escapeshellarg($timestampedCommand),
            escapeshellarg($outputPath)
        );

        $output = [];
        $status = 0;
        @exec($command, $output, $status);

        if ($status !== 0) {
            session()->flash('message', "Failed to start deploy script (exit $status). Check permissions for the web user.");
            session()->flash('message-title', 'Deploy not started');
            session()->flash('message-type', 'danger');
            return redirect()->route('admin.server.index');
        }

        $pid = trim((string) ($output[0] ?? ''));
        session()->flash('message', 'Deploy script started in background' . ($pid !== '' ? " (PID: $pid)" : '') . '.');
        session()->flash('message-title', $successTitle);
        session()->flash('message-type', 'success');

        return redirect()->route('admin.server.index');
    }

    private function auditLogTableSizeBytes(): ?int
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $size = DB::table('information_schema.tables')
                ->where('table_schema', DB::getDatabaseName())
                ->where('table_name', 'audit_logs')
                ->selectRaw('COALESCE(data_length, 0) + COALESCE(index_length, 0) AS total_bytes')
                ->value('total_bytes');

            return is_numeric($size) ? (int) $size : null;
        }

        if ($driver === 'pgsql') {
            $row = DB::selectOne("SELECT pg_total_relation_size('audit_logs') AS total_bytes");

            return is_object($row) && isset($row->total_bytes) && is_numeric($row->total_bytes)
                ? (int) $row->total_bytes
                : null;
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function extractSquarePaymentIdFromPayload(?array $payload): string
    {
        if (! is_array($payload)) {
            return '';
        }

        return trim((string) (
            data_get($payload, 'data.object.payment.id')
            ?? data_get($payload, 'data.object.refund.payment_id')
            ?? ''
        ));
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function extractSquareAmountCentsFromPayload(?array $payload): ?int
    {
        if (! is_array($payload)) {
            return null;
        }

        $refundAmount = data_get($payload, 'data.object.refund.amount_money.amount');
        if ($refundAmount !== null && is_numeric($refundAmount)) {
            return 0 - (int) $refundAmount;
        }

        $paymentAmount = data_get($payload, 'data.object.payment.amount_money.amount');
        if ($paymentAmount !== null && is_numeric($paymentAmount)) {
            return (int) $paymentAmount;
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function extractSquareAmountCurrencyFromPayload(?array $payload): string
    {
        if (! is_array($payload)) {
            return '';
        }

        $currency = data_get($payload, 'data.object.refund.amount_money.currency')
            ?? data_get($payload, 'data.object.payment.amount_money.currency')
            ?? '';

        return trim((string) $currency);
    }

    private function canDeleteIgnoredAutoImportedPayment(\App\Models\Payment $payment): bool
    {
        if (! $payment->isAutoImportedSquarePos()) {
            return false;
        }

        if ($payment->allocations()->exists()) {
            return false;
        }

        if ($payment->refunds()->exists()) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function squareIgnoreReasonOptions(): array
    {
        return [
            'wrong_business' => 'Transaction belongs to another business',
            'test_transaction' => 'Square test/training transaction',
            'duplicate_terminal_charge' => 'Duplicate terminal charge',
            'reconciled_elsewhere' => 'Reconciled outside STEMMechanics',
            'other' => 'Other',
        ];
    }

    /**
     * @param array<string, mixed> $validated
     */
    private function resolveSquareIgnoreReason(array $validated): ?string
    {
        $reasonCode = trim((string) ($validated['reason_code'] ?? ''));
        if ($reasonCode === '') {
            return null;
        }

        $options = $this->squareIgnoreReasonOptions();
        if (! array_key_exists($reasonCode, $options)) {
            return null;
        }

        if ($reasonCode === 'other') {
            $other = trim((string) ($validated['reason_other'] ?? ''));

            return $other === '' ? null : 'Other: '.$other;
        }

        return $options[$reasonCode];
    }

    /**
     * @return \Illuminate\Support\Collection<int, SquareWebhookEvent>
     */
    private function relatedSquareWebhookEvents(string $squarePaymentId)
    {
        return SquareWebhookEvent::query()
            ->with('customerPayment')
            ->where(function ($builder) use ($squarePaymentId): void {
                $builder->where('payload->data->object->payment->id', $squarePaymentId)
                    ->orWhere('payload->data->object->refund->payment_id', $squarePaymentId);
            })
            ->orderByDesc('processed_at')
            ->orderByDesc('id')
            ->get();
    }

    private function squareWebhookGroupKeySql(): string
    {
        return "COALESCE("
            ."NULLIF(CONCAT('pid:', JSON_UNQUOTE(JSON_EXTRACT(payload, '$.data.object.payment.id'))), 'pid:'), "
            ."NULLIF(CONCAT('pid:', JSON_UNQUOTE(JSON_EXTRACT(payload, '$.data.object.refund.payment_id'))), 'pid:'), "
            ."CONCAT('event:', id)"
            .")";
    }

    private function getServerInfo(): array
    {
        $rootPath = '/';
        $storagePublicPath = storage_path('app');
        $openAiConfigured = trim((string) config('services.openai.api_key')) !== '';
        $openAiModel = trim((string) config('services.openai.model'));
        $diskFree = @disk_free_space($rootPath);
        $forwarded = trim((string) request()->header('Forwarded', ''));
        $forwardedFor = trim((string) request()->header('X-Forwarded-For', ''));
        $forwardedProto = trim((string) request()->header('X-Forwarded-Proto', ''));
        $forwardedHost = trim((string) request()->header('X-Forwarded-Host', ''));
        $via = trim((string) request()->header('Via', ''));
        $proxyDetected = $forwarded !== '' || $forwardedFor !== '' || $forwardedProto !== '' || $forwardedHost !== '' || $via !== '';

        return [
            'App Environment' => app()->environment(),
            'App Version' => config('app.version'),
            'App Commit' => (config('app.commit') ?: 'N/A'),
            'Laravel Version' => app()->version(),
            'PHP Version' => PHP_VERSION,
            'Node Version' => $this->commandVersion(['node', '--version']),
            'npm Version' => $this->commandVersion(['npm', '--version']),
            'Composer Version' => $this->commandVersion(['composer', '--version', '--no-ansi']),
            'OpenAI Service' => $openAiConfigured ? 'Configured; API access not tested' : 'Not configured (optional)',
            'OpenAI Model' => $openAiModel !== '' ? $openAiModel : 'Not set',
            'OpenAI Reasoning (default / copy / complex)' => implode(' / ', [
                (string) config('services.openai.reasoning_effort', 'max'),
                (string) config('services.openai.copy_reasoning_effort', 'low'),
                (string) config('services.openai.complex_copy_reasoning_effort', 'medium'),
            ]),
            'OpenAI Request Timeout' => (int) config('services.openai.timeout', 180).' seconds',
            'PHP SAPI' => PHP_SAPI,
            'Web Server' => $_SERVER['SERVER_SOFTWARE'] ?? 'Unknown',
            'Reverse Proxy Detected' => $proxyDetected ? 'Likely (forwarding headers received)' : 'No forwarding headers received',
            'Request Remote Address' => request()->server('REMOTE_ADDR', 'Unknown'),
            'Forwarded' => $forwarded ?: 'Not reported',
            'X-Forwarded-For' => $forwardedFor ?: 'Not reported',
            'X-Forwarded-Proto' => $forwardedProto ?: 'Not reported',
            'X-Forwarded-Host' => $forwardedHost ?: 'Not reported',
            'Via' => $via ?: 'Not reported',
            'Operating System' => php_uname(),
            'Server Time' => date('Y-m-d H:i:s'),
            'IP Address' => $_SERVER['SERVER_ADDR'] ?? 'Unknown',
            'Timezone' => config('app.timezone'),
            'Memory Limit' => ini_get('memory_limit'),
            'Max Execution Time' => ini_get('max_execution_time') . 's',
            'Upload Max Filesize' => ini_get('upload_max_filesize'),
            'Post Max Size' => ini_get('post_max_size'),
            'Max File Uploads Per Request' => ini_get('max_file_uploads'),
            'Media Download Offload' => Helpers::mediaDownloadOffloadStatus(),
            'PHP INI File' => php_ini_loaded_file() ?: 'Unknown',
            'OPcache Enabled' => extension_loaded('Zend OPcache') ? 'Yes' : 'No',
            'Disk Free Space' => is_numeric($diskFree) ? $this->formatBytes((int) $diskFree) : 'N/A',
            'Storage Usage (storage/app)' => is_dir($storagePublicPath)
                ? $this->formatBytes($this->getDirectorySize($storagePublicPath))
                : 'N/A',
            'Loaded Extensions' => implode(', ', get_loaded_extensions()),
        ];
    }

    /**
     * @return array{count: int, size: int}
     */
    private function directoryStats(string $disk, string $prefix): array
    {
        $count = 0;
        $size = 0;
        $normalizedPrefix = trim($prefix, '/');
        $searchPrefix = $normalizedPrefix === '' ? '/' : $normalizedPrefix;

        $files = Storage::disk($disk)->allFiles($searchPrefix);
        foreach ($files as $path) {
            $path = ltrim((string) $path, '/');
            if ($path === '') {
                continue;
            }

            $count++;
            try {
                $size += (int) Storage::disk($disk)->size($path);
            } catch (\Throwable $e) {
                // Ignore per-file stat errors so we still report count and partial size.
            }
        }

        return [
            'count' => $count,
            'size' => $size,
        ];
    }

    /** @return array<int, string> */
    private function getLaravelLogFiles(): array
    {
        $paths = glob(storage_path('logs/laravel-*.log')) ?: [];
        $files = [];
        foreach ($paths as $path) {
            $filename = basename($path);
            if (is_file($path) && $this->isLaravelLogFilename($filename)) {
                $files[] = $filename;
            }
        }
        rsort($files, SORT_STRING);

        return $files;
    }

    /** @param array<int, string>|null $files */
    private function getSelectedLaravelLogFile(?string $requestedFile = null, ?array $files = null): ?string
    {
        $files ??= $this->getLaravelLogFiles();

        if ($requestedFile !== null && in_array($requestedFile, $files, true)) {
            return $requestedFile;
        }

        $today = $this->todayLaravelLogFilename();

        return in_array($today, $files, true) ? $today : ($files[0] ?? null);
    }

    private function isLaravelLogFilename(string $filename): bool
    {
        if (preg_match('/\Alaravel-(\d{4})-(\d{2})-(\d{2})\.log\z/', $filename, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private function todayLaravelLogFilename(): string
    {
        return 'laravel-'.now()->format('Y-m-d').'.log';
    }

    private function getLaravelLogPath(?string $filename = null): string
    {
        return storage_path('logs/'.($filename ?? $this->todayLaravelLogFilename()));
    }

    /**
     * @param array<int, string> $command
     */
    private function commandVersion(array $command): string
    {
        try {
            $process = new Process($command);
            $process->setTimeout(5);
            $process->run();

            if (! $process->isSuccessful()) {
                return 'Unavailable';
            }

            $output = trim($process->getOutput());
            if ($output === '') {
                $output = trim($process->getErrorOutput());
            }

            if ($output === '') {
                return 'Unavailable';
            }

            return trim(strtok(str_replace("\r", '', $output), "\n")) ?: 'Unavailable';
        } catch (\Throwable) {
            return 'Unavailable';
        }
    }

    private function getDeployScriptPath(): string
    {
        return (string) config('services.deploy.script_path', '/app/scripts/deploy.sh');
    }

    private function getDeployOutputPath(): string
    {
        return (string) config('services.deploy.output_log', '/var/tmp/stemmechanics_deploy.log');
    }

    private function getFileData(string $path, int $tailLines): array
    {
        $exists = file_exists($path);

        return [
            'exists' => $exists,
            'size' => $exists ? filesize($path) : 0,
            'modified_at' => $exists ? date('Y-m-d H:i:s', filemtime($path)) : null,
            'content' => $exists ? $this->tailFile($path, $tailLines) : '',
        ];
    }

    private function isCommandAvailable(string $command): bool
    {
        $process = Process::fromShellCommandline('command -v '.escapeshellarg($command));
        $process->setTimeout(10);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * @param array<int, array{disk: string, path: string}> $files
     */
    private function streamArbitraryFilesAsZip(array $files, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($files): void {
            @set_time_limit(0);
            @ini_set('output_buffering', 'off');
            @ini_set('zlib.output_compression', '0');

            $stageBase = tempnam(sys_get_temp_dir(), 'orphans-stage-');
            if (! is_string($stageBase)) {
                throw new \RuntimeException('Unable to allocate temporary staging directory.');
            }

            @unlink($stageBase);
            if (! @mkdir($stageBase, 0775, true) && ! is_dir($stageBase)) {
                throw new \RuntimeException('Unable to create temporary staging directory.');
            }

            try {
                foreach ($files as $entry) {
                    $disk = (string) $entry['disk'];
                    $path = ltrim((string) $entry['path'], '/');
                    if (! in_array($disk, ['local', 'media'], true) || $path === '') {
                        continue;
                    }

                    if (! Storage::disk($disk)->exists($path)) {
                        continue;
                    }

                    $sourcePath = Storage::disk($disk)->path($path);
                    if (! is_file($sourcePath)) {
                        continue;
                    }

                    $targetPath = $stageBase.'/'.$disk.'/'.$path;
                    $targetDir = dirname($targetPath);
                    if (! is_dir($targetDir)) {
                        @mkdir($targetDir, 0775, true);
                    }

                    if (! @symlink($sourcePath, $targetPath)) {
                        @copy($sourcePath, $targetPath);
                    }
                }

                $process = new Process(['zip', '-qr', '-', '.'], $stageBase, null, null, null);
                $process->run(function (string $type, string $buffer): void {
                    if ($type === Process::OUT) {
                        echo $buffer;
                        if (function_exists('ob_flush')) {
                            @ob_flush();
                        }
                        flush();
                    }
                });

                if (! $process->isSuccessful()) {
                    throw new \RuntimeException('Failed to stream ZIP archive.');
                }
            } finally {
                $this->deleteDirectoryRecursive($stageBase);
            }
        }, $filename, [
            'Content-Type' => 'application/zip',
            'X-Accel-Buffering' => 'no',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ]);
    }

    private function deleteDirectoryRecursive(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($iterator as $item) {
                if ($item->isDir() && ! $item->isLink()) {
                    @rmdir($item->getPathname());
                    continue;
                }

                @unlink($item->getPathname());
            }
        } catch (\Throwable $e) {
            // Best-effort cleanup only.
        }

        @rmdir($directory);
    }

    private function tailFile(string $path, int $lineCount = 300): string
    {
        $lines = [];
        $file = new \SplFileObject($path, 'r');
        $file->seek(PHP_INT_MAX);
        $lastLine = $file->key();
        $start = max(0, $lastLine - $lineCount);

        $file->seek($start);
        while (!$file->eof()) {
            $lines[] = rtrim((string) $file->current(), "\r\n");
            $file->next();
        }

        return trim(implode(PHP_EOL, $lines));
    }

    private function getDirectorySize(string $directory): int
    {
        $size = 0;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $size += $file->getSize();
                }
            }
        } catch (\Throwable $e) {
            return 0;
        }

        return $size;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        $units = ['KB', 'MB', 'GB', 'TB', 'PB'];
        $value = $bytes / 1024;
        $index = 0;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }

        return number_format($value, 2) . ' ' . $units[$index];
    }

    private function getOrphanScanReport(): ?array
    {
        $disk = Storage::disk('local');
        if (! $disk->exists(self::ORPHAN_SCAN_REPORT_FILE)) {
            return null;
        }

        $decoded = json_decode((string) $disk->get(self::ORPHAN_SCAN_REPORT_FILE), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function buildOrphanScanReport(): array
    {
        $scannedAt = now()->toDateTimeString();

        $expenseRecords = Expense::query()
            ->whereNotNull('receipt_document_path')
            ->get(['id', 'receipt_document_path']);

        $expensePathMap = [];
        foreach ($expenseRecords as $expense) {
            $path = trim((string) ($expense->receipt_document_path ?? ''));
            if ($path === '') {
                continue;
            }
            $expensePathMap[$path] ??= [];
            $expensePathMap[$path][] = (int) $expense->id;
        }

        $expensePaths = collect(array_keys($expensePathMap))
            ->filter()
            ->values()
            ->all();

        $allExpenseFiles = collect(Storage::disk('local')->allFiles('finance/expenses'))
            ->map(fn ($path) => trim((string) $path))
            ->reject(fn ($path) => $this->shouldIgnoreOrphanScanPath($path))
            ->filter()
            ->values();

        $orphanExpenseFiles = $allExpenseFiles
            ->filter(fn ($path) => ! in_array($path, $expensePaths, true))
            ->values()
            ->all();

        $missingExpenseFiles = [];
        foreach ($expensePaths as $path) {
            if (Storage::disk('local')->exists($path)) {
                continue;
            }

            $missingExpenseFiles[] = [
                'path' => $path,
                'expense_ids' => array_values(array_unique($expensePathMap[$path] ?? [])),
            ];
        }

        $mediaRecords = Media::query()->get(['name', 'hash', 'variants']);
        $referencedMediaFiles = [];
        foreach ($mediaRecords as $media) {
            $recordKey = (string) $media->getKey();
            $name = trim((string) $media->name);
            $hash = trim((string) ($media->hash ?? ''));

            if ($hash !== '') {
                $referencedMediaFiles[$hash] ??= [];
                $referencedMediaFiles[$hash][] = ['media_name' => $recordKey, 'source' => 'hash'];
            } elseif ($name !== '') {
                // Legacy fallback: old rows may reference a physical filename directly.
                $referencedMediaFiles[$name] ??= [];
                $referencedMediaFiles[$name][] = ['media_name' => $recordKey, 'source' => 'name'];
            }

            $variants = is_array($media->variants) ? $media->variants : [];
            foreach ($variants as $variantName => $variantData) {
                if ($hash !== '' && trim((string) $variantName) !== '') {
                    $variantPath = $hash.'-'.$variantName;
                    $referencedMediaFiles[$variantPath] ??= [];
                    $referencedMediaFiles[$variantPath][] = ['media_name' => $recordKey, 'source' => 'variant:'.$variantName];
                }
            }
        }

        $allMediaFiles = collect(Storage::disk('media')->allFiles('/'))
            ->map(fn ($path) => ltrim(trim((string) $path), '/'))
            ->reject(fn ($path) => $this->shouldIgnoreOrphanScanPath($path))
            ->filter()
            ->values();

        $orphanMediaFiles = $allMediaFiles
            ->filter(fn ($path) => empty($referencedMediaFiles[$path]))
            ->values()
            ->all();

        $missingMediaFiles = [];
        foreach ($referencedMediaFiles as $path => $references) {
            if (Storage::disk('media')->exists($path)) {
                continue;
            }

            $missingMediaFiles[] = [
                'path' => (string) $path,
                'references' => $references,
            ];
        }

        return [
            'scanned_at' => $scannedAt,
            'summary' => [
                'expense_files_scanned' => $allExpenseFiles->count(),
                'expense_files_referenced' => count($expensePaths),
                'orphan_expense_files' => count($orphanExpenseFiles),
                'missing_expense_files' => count($missingExpenseFiles),
                'media_files_scanned' => $allMediaFiles->count(),
                'media_files_referenced' => count($referencedMediaFiles),
                'orphan_media_files' => count($orphanMediaFiles),
                'missing_media_files' => count($missingMediaFiles),
            ],
            'orphans' => [
                'expense_files' => $orphanExpenseFiles,
                'media_files' => $orphanMediaFiles,
            ],
            'missing_references' => [
                'expense_files' => $missingExpenseFiles,
                'media_files' => $missingMediaFiles,
            ],
        ];
    }

    private function resolveOrphanDownloadFiles(array $report, string $scope): array
    {
        $orphans = $report['orphans'] ?? [];
        $expenseOrphans = collect($orphans['expense_files'] ?? [])->map(function ($entry): ?array {
            if (! is_string($entry) || trim($entry) === '') {
                return null;
            }

            return ['disk' => 'local', 'path' => ltrim(trim($entry), '/')];
        })->filter()->values()->all();

        $mediaOrphans = collect($orphans['media_files'] ?? [])->map(function ($entry): ?array {
            if (! is_string($entry) || trim($entry) === '') {
                return null;
            }

            return ['disk' => 'media', 'path' => ltrim(trim($entry), '/')];
        })->filter()->values()->all();

        return match ($scope) {
            'orphan_expense' => $expenseOrphans,
            'orphan_media' => $mediaOrphans,
            default => array_merge($expenseOrphans, $mediaOrphans),
        };
    }

    private function refreshOrphanScanReport(): void
    {
        $report = $this->buildOrphanScanReport();
        Storage::disk('local')->put(self::ORPHAN_SCAN_REPORT_FILE, json_encode($report, JSON_PRETTY_PRINT));
    }

    private function backupViewData(Request $request): array
    {
        return [
            'databaseBackupKeepCount' => $this->databaseBackupService->resolvedKeepCount(),
            'fileBackupFullKeepCount' => $this->fileBackupService->resolvedKeepCount(FileBackupService::MODE_FULL),
            'fileBackupIncrementalKeepCount' => $this->fileBackupService->resolvedKeepCount(FileBackupService::MODE_INCREMENTAL),
            'databaseBackups' => $this->paginateBackups($request),
            'fileBackups' => collect($this->fileBackupService->listBackups()),
            'mediaStats' => $this->directoryStats('media', '/'),
            'financeStats' => $this->directoryStats('local', 'finance'),
            'activeBackupRuns' => ServerBackupRun::query()
                ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
                ->latest()
                ->get()
                ->map(fn (ServerBackupRun $run): array => $run->payload())
                ->values(),
            'activeFileBackupRuns' => ServerBackupRun::query()
                ->whereIn('type', [ServerBackupRun::TYPE_FILES, ServerBackupRun::TYPE_FILE_IMPORT, ServerBackupRun::TYPE_INSPECTION, ServerBackupRun::TYPE_BACKUP_ARCHIVE])
                ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
                ->latest()
                ->get(),
            'activeFileBackupBusy' => ServerBackupRun::query()
                ->whereIn('type', [ServerBackupRun::TYPE_FILES, ServerBackupRun::TYPE_FILE_IMPORT])
                ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
                ->exists(),
            'activeDatabaseBackupRuns' => ServerBackupRun::query()
                ->where('type', ServerBackupRun::TYPE_DATABASE)
                ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
                ->latest()
                ->get(),
        ];
    }

    private function queueBackup(Request $request, string $type): RedirectResponse|JsonResponse
    {
        return $this->queueTrackedOperation($request, $type);
    }

    private function recoverStaleBackupRuns(): void
    {
        ServerBackupRun::query()
            ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
            ->get()
            ->each(function (ServerBackupRun $run): void {
                $run->recoverIfStale();
            });
    }

    /** @param array<string, mixed> $parameters */
    private function queueTrackedOperation(Request $request, string $type, array $parameters = []): RedirectResponse|JsonResponse
    {
        $exclusiveTypes = in_array($type, [ServerBackupRun::TYPE_FILES, ServerBackupRun::TYPE_FILE_IMPORT], true)
            ? [ServerBackupRun::TYPE_FILES, ServerBackupRun::TYPE_FILE_IMPORT]
            : [$type];
        $activeRun = ServerBackupRun::query()
            ->whereIn('type', $exclusiveTypes)
            ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
            ->latest()
            ->first();

        if ($activeRun instanceof ServerBackupRun) {
            $sameRequest = $activeRun->type === $type
                && (string) $activeRun->requested_by === (string) $request->user()?->id
                && $this->backupRunMatches($activeRun, $parameters);

            if (! $sameRequest) {
                $message = in_array($type, [ServerBackupRun::TYPE_FILES, ServerBackupRun::TYPE_FILE_IMPORT], true)
                    ? 'A file backup operation is already in progress. Wait for it to finish before starting another.'
                    : 'This operation is already in progress. Wait for it to finish before starting another.';
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message], 409);
                }

                session()->flash('message', $message);
                session()->flash('message-title', 'Backup already in progress');
                session()->flash('message-type', 'warning');

                return redirect()->back();
            }

            $run = $activeRun;
        } else {
            $run = $this->findOrCreateBackupRun($request, $type, $parameters);
        }

        if ($request->expectsJson()) {
            return response()->json(['run' => $run->fresh()->payload()], 202);
        }

        return redirect()->back();
    }

    /** @param array<string, mixed> $parameters */
    private function findOrCreateBackupRun(Request $request, string $type, array $parameters = []): ServerBackupRun
    {
        $this->recoverStaleBackupRuns();

        $run = ServerBackupRun::query()
            ->where('type', $type)
            ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
            ->when($type === ServerBackupRun::TYPE_BACKUP_ARCHIVE, function ($query) use ($parameters): void {
                foreach ($parameters as $key => $value) {
                    $query->where('result->'.$key, $value);
                }
            })
            ->latest()
            ->first();

        if (! $run instanceof ServerBackupRun) {
            $run = ServerBackupRun::query()->create([
                'type' => $type,
                'status' => ServerBackupRun::STATUS_QUEUED,
                'progress' => 0,
                'message' => match ($type) {
                    ServerBackupRun::TYPE_DATABASE => 'Database backup queued…',
                    ServerBackupRun::TYPE_FILES => 'Full file backup queued…',
                    ServerBackupRun::TYPE_INSPECTION => 'File inspection queued…',
                    default => 'ZIP download queued…',
                },
                'result' => $parameters,
                'requested_by' => $request->user()?->id,
                'return_url' => $this->requestedReturnUrl($request),
            ]);

            RunServerBackup::dispatch((string) $run->id);
        }

        return $run;
    }

    /** @param array<string, mixed> $parameters */
    private function backupRunMatches(ServerBackupRun $run, array $parameters): bool
    {
        $result = is_array($run->result) ? $run->result : [];
        foreach ($parameters as $key => $value) {
            if (($result[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    private function requestedReturnUrl(Request $request): string
    {
        $candidate = trim((string) ($request->input('return_url') ?: $request->headers->get('referer', '')));
        $fallback = route('admin.server.backups');
        if ($candidate === '') {
            return $fallback;
        }

        $candidateHost = parse_url($candidate, PHP_URL_HOST);
        $requestHost = $request->getHost();
        $scheme = parse_url($candidate, PHP_URL_SCHEME);
        if (($candidateHost !== null && ! hash_equals(strtolower($requestHost), strtolower((string) $candidateHost)))
            || ($scheme !== null && ! in_array(strtolower((string) $scheme), ['http', 'https'], true))) {
            return $fallback;
        }

        return $candidate;
    }

    private function fileBackupViewData(string $mode, string $filename, string $pathPrefix = ''): array
    {
        $inspection = $this->fileBackupService->inspectBackupRun($mode, $filename, $pathPrefix);
        $archiveRun = ServerBackupRun::query()
            ->where('type', ServerBackupRun::TYPE_BACKUP_ARCHIVE)
            ->whereIn('status', [ServerBackupRun::STATUS_QUEUED, ServerBackupRun::STATUS_RUNNING])
            ->latest()
            ->get()
            ->first(fn (ServerBackupRun $run): bool => (string) ($run->result['mode'] ?? '') === $mode
                && (string) ($run->result['filename'] ?? '') === basename($filename));

        return [
            'backup' => $inspection['backup'],
            'runPath' => $inspection['run_path'],
            'pathPrefix' => $inspection['path_prefix'],
            'entries' => $inspection['entries'],
            'deletedEntries' => $inspection['deleted_entries'],
            'breadcrumbs' => $inspection['breadcrumbs'],
            'archiveRun' => $archiveRun?->payload(),
        ];
    }

    private function paginateBackups(Request $request): LengthAwarePaginator
    {
        $allBackups = app(\App\Services\SiteListControls::class)->applyCollection(collect($this->databaseBackupService->listBackups()));
        $perPage = \App\Support\ListPageSize::resolve(25, 'backup_page');
        $page = max(1, (int) $request->query('backup_page', 1));
        $items = $allBackups->slice(($page - 1) * $perPage, $perPage)->values();

        return new LengthAwarePaginator(
            $items,
            $allBackups->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'pageName' => 'backup_page',
                'query' => $request->query(),
            ]
        );
    }

    private function shouldIgnoreOrphanScanPath(string $path): bool
    {
        $basename = basename($path);

        return in_array($basename, [
            '.DS_Store',
            'Thumbs.db',
            'desktop.ini',
        ], true);
    }
}
