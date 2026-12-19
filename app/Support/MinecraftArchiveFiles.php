<?php

namespace App\Support;

use App\Models\MinecraftArchiveDownload;
use Illuminate\Support\Collection;

final class MinecraftArchiveFiles
{
    public const FILENAME_SEGMENT = '[A-Za-z0-9][A-Za-z0-9 ._()\-]{0,179}\.[zZ][iI][pP]';

    private const FILENAME_PATTERN = '/\A'.self::FILENAME_SEGMENT.'\z/';

    /** @return array{path: string, bytes: int, modified: int, inode: int}|null */
    public function file(string $filename): ?array
    {
        if (preg_match(self::FILENAME_PATTERN, $filename) !== 1 || ($directory = $this->directory()) === null) {
            return null;
        }

        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $details = @stat($path);
        if ($details === false || $details['size'] < 1) {
            return null;
        }

        return ['path' => $path, 'bytes' => $details['size'], 'modified' => $details['mtime'], 'inode' => $details['ino']];
    }

    /** @return list<string> */
    public function unpublished(): array
    {
        $directory = $this->directory();
        if ($directory === null) {
            return [];
        }

        $existing = MinecraftArchiveDownload::query()->pluck('filename')->all();
        $names = array_filter(scandir($directory) ?: [], fn (string $name): bool => ! in_array($name, $existing, true) && $this->file($name) !== null);

        return array_values($names);
    }

    /** @return Collection<int, MinecraftArchiveDownload> */
    public function published(): Collection
    {
        return MinecraftArchiveDownload::query()->oldest()->get()
            ->filter(fn (MinecraftArchiveDownload $entry): bool => $this->publishedPath($entry) !== null)
            ->values();
    }

    public function publishedPath(MinecraftArchiveDownload $entry): ?string
    {
        $file = $this->file($entry->filename);

        return $file !== null && $file['bytes'] === $entry->bytes
            && $file['modified'] === $entry->modified && $file['inode'] === $entry->inode ? $file['path'] : null;
    }

    public function ready(): bool
    {
        return $this->directory() !== null;
    }

    private function directory(): ?string
    {
        $configured = (string) config('filesystems.disks.stemcraft-archives.root');
        if ($configured === '' || ($directory = realpath($configured)) === false || ! is_dir($directory) || ! is_readable($directory)) {
            return null;
        }

        $public = realpath(public_path());

        return $public !== false && ($directory === $public || str_starts_with($directory, $public.DIRECTORY_SEPARATOR))
            ? null : $directory;
    }
}
