<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class WebsiteReleaseService
{
    public const API = 'https://api.github.com/repos/STEMMechanics/website';

    public const RELEASE_URL = 'https://github.com/STEMMechanics/website/releases/tag/';

    public const OPTION = 'deployment.auto-update';

    public const NOTIFICATION_RECIPIENTS_OPTION = 'deployment.release-notification-recipients';

    /**
     * A blank override means use all administrator accounts. Reject malformed
     * nonblank overrides instead of accidentally falling back to administrators.
     *
     * @return list<string>
     */
    public static function notificationAddresses(?string $value): array
    {
        $value = trim((string) $value);
        if ($value === '') {
            return [];
        }

        $addresses = preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($addresses === [] || array_filter($addresses, fn (string $address): bool => ! filter_var($address, FILTER_VALIDATE_EMAIL)) !== []) {
            throw new InvalidArgumentException('Enter valid email addresses separated by commas, spaces or new lines.');
        }

        return array_values(array_unique(array_map('strtolower', $addresses)));
    }

    public static function stableVersion(string $value): bool
    {
        return preg_match('/\A(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\z/', $value) === 1;
    }

    public static function commitHash(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{40}\z/', $value) === 1;
    }

    /** @return array{version: string, commit: string}|null */
    public function latest(): ?array
    {
        $response = $this->request('/releases/latest');
        if ($response->notFound()) {
            return null;
        }
        $release = $this->validatedRelease($response);
        $version = $release['tag_name'];
        $publishedCommit = $release['target_commitish'];
        $ref = $this->request('/git/ref/tags/'.$version)->throw()->json();
        if (($ref['ref'] ?? null) !== 'refs/tags/'.$version) {
            throw new RuntimeException('GitHub did not return the expected tag reference.');
        }
        $object = $ref['object'] ?? [];
        if (($object['type'] ?? null) === 'tag' && is_string($object['sha'] ?? null)
            && self::commitHash($object['sha'])) {
            $tag = $this->request('/git/tags/'.$object['sha'])->throw()->json();
            if (($tag['tag'] ?? null) !== $version) {
                throw new RuntimeException('GitHub returned a different annotated tag.');
            }
            $object = $tag['object'] ?? [];
        }
        if (($object['type'] ?? null) !== 'commit' || ! is_string($object['sha'] ?? null)
            || ! self::commitHash($object['sha']) || $object['sha'] !== $publishedCommit) {
            throw new RuntimeException('The published tag does not match the release’s pinned commit.');
        }

        return ['version' => $version, 'commit' => $object['sha']];
    }

    /** Fetch notes for the installed release, never whichever release is latest. */
    public function notesFor(string $version, string $commit): ?string
    {
        if (! self::stableVersion($version) || ! self::commitHash($commit)) {
            throw new RuntimeException('Invalid installed release reference.');
        }

        $release = $this->validatedRelease($this->request('/releases/tags/'.$version));
        if ($release['tag_name'] !== $version || $release['target_commitish'] !== $commit) {
            throw new RuntimeException('Release notes do not match the installed version and commit.');
        }

        return is_string($release['body'] ?? null) && trim($release['body']) !== '' ? $release['body'] : null;
    }

    /** @return array{tag_name: string, target_commitish: string, body?: mixed} */
    private function validatedRelease(Response $response): array
    {
        $release = $response->throw()->json();
        if (! is_array($release)
            || ($release['draft'] ?? null) !== false
            || ($release['prerelease'] ?? null) !== false
            || ! is_string($release['published_at'] ?? null)
            || $release['published_at'] === '') {
            throw new RuntimeException('GitHub did not return a published stable release.');
        }
        $version = $release['tag_name'] ?? null;
        $publishedCommit = $release['target_commitish'] ?? null;
        if (($release['author']['login'] ?? null) !== 'github-actions[bot]'
            || ! is_string($publishedCommit) || ! self::commitHash($publishedCommit)) {
            throw new RuntimeException('Automatic updates require a workflow-published release pinned to an exact commit.');
        }
        if (! is_string($version) || ! self::stableVersion($version)
            || ($release['html_url'] ?? null) !== self::RELEASE_URL.$version) {
            throw new RuntimeException('GitHub returned an invalid website release tag.');
        }

        return [
            'tag_name' => $version,
            'target_commitish' => $publishedCommit,
            'body' => $release['body'] ?? null,
        ];
    }

    private function request(string $path): Response
    {
        // Never follow a redirect away from the fixed public repository API.
        return Http::acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'STEMMechanics-Website-Updater'])
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(5)
            ->timeout(15)
            ->get(self::API.$path);
    }
}
