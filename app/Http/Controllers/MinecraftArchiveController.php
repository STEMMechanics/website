<?php

namespace App\Http\Controllers;

use App\Models\MinecraftArchiveDownload;
use App\Support\MinecraftArchiveFiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use ZipArchive;

final class MinecraftArchiveController extends Controller
{
    public function index(MinecraftArchiveFiles $files): View
    {
        return view('end-of-days.minecraft', ['downloads' => $files->published()]);
    }

    public function download(string $filename, MinecraftArchiveFiles $files): BinaryFileResponse|Response
    {
        $archive = MinecraftArchiveDownload::query()->where('filename', $filename)->firstOrFail();
        abort_unless($archive->filename === $filename, 404);

        $path = $files->publishedPath($archive);
        abort_if($path === null, 404);

        $headers = [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
        ];

        if (config('filesystems.disks.stemcraft-archives.accel_redirect')) {
            return response('', 200, $headers + [
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $archive->filename),
                'X-Accel-Redirect' => '/_private_stemcraft_archives/'.rawurlencode($archive->filename),
            ]);
        }

        return response()->download($path, $archive->filename, $headers + [
            'X-Accel-Buffering' => 'no',
        ])->setPrivate();
    }

    public function publish(Request $request, MinecraftArchiveFiles $files): RedirectResponse
    {
        $data = $request->validate([
            'filename' => ['required', 'string', 'max:184', Rule::unique('minecraft_archive_downloads', 'filename')],
            'title' => ['required', 'string', 'max:120'],
            'edition' => ['required', Rule::in(['Java', 'Bedrock'])],
            'version' => ['required', 'string', 'max:40'],
            'magnet_uri' => ['bail', 'nullable', 'string', 'max:2048', function (string $attribute, string $value, \Closure $fail): void {
                if (! self::validMagnetUri($value)) {
                    $fail('Enter a BitTorrent magnet link with an info hash.');
                }
            }],
            'reviewed' => ['accepted'],
        ]);

        $file = $files->file($data['filename']);
        $zip = new ZipArchive;
        if ($file === null || @$zip->open($file['path'], ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['filename' => 'Choose a readable ZIP from the private archive folder.']);
        }
        $zip->close();

        $after = $files->file($data['filename']);
        if ($after !== $file) {
            throw ValidationException::withMessages(['filename' => 'The file changed while being checked. Finish copying it, then try again.']);
        }

        MinecraftArchiveDownload::query()->create([
            'filename' => $data['filename'],
            'title' => $data['title'],
            'edition' => $data['edition'],
            'version' => $data['version'],
            'magnet_uri' => $data['magnet_uri'] ?? null,
            'bytes' => $file['bytes'],
            'modified' => $file['modified'],
            'inode' => $file['inode'],
        ]);

        return $this->notice('The download is now public.');
    }

    public function unpublish(MinecraftArchiveDownload $archive): RedirectResponse
    {
        $archive->delete();

        return $this->notice('Download unpublished. The original ZIP is unchanged.');
    }

    private static function validMagnetUri(string $value): bool
    {
        if (! str_starts_with($value, 'magnet:?') || preg_match('/[\x00-\x20\x7f<>"\'#]/', $value) === 1) {
            return false;
        }

        foreach (explode('&', substr($value, 8)) as $parameter) {
            if (preg_match('/\Axt=urn:(?:btih:(?:[a-f0-9]{40}|[a-z2-7]{32})|btmh:1220[a-f0-9]{64})\z/i', rawurldecode($parameter)) === 1) {
                return true;
            }
        }

        return false;
    }

    private function notice(string $message): RedirectResponse
    {
        return redirect()->to(route('admin.site_option.end-of-days').'#stemcraft-downloads')->with([
            'message' => $message,
            'message-title' => 'Changes saved',
            'message-type' => 'success',
        ]);
    }
}
