<?php

namespace App\Http\Controllers;

use App\Models\MinecraftArchiveDownload;
use App\Support\MinecraftArchiveFiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

final class MinecraftArchiveController extends Controller
{
    public function index(MinecraftArchiveFiles $files): View
    {
        return view('end-of-days.minecraft', ['downloads' => $files->published()]);
    }

    public function download(MinecraftArchiveDownload $archive, MinecraftArchiveFiles $files): BinaryFileResponse
    {
        $path = $files->publishedPath($archive);
        abort_if($path === null, 404);

        return response()->download($path, $archive->filename, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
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

    private function notice(string $message): RedirectResponse
    {
        return redirect()->to(route('admin.site_option.end-of-days').'#stemcraft-downloads')->with([
            'message' => $message,
            'message-title' => 'Changes saved',
            'message-type' => 'success',
        ]);
    }
}
