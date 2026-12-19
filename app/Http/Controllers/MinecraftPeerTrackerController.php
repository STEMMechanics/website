<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class MinecraftPeerTrackerController extends Controller
{
    private const INFO_HASHES = [
        'f8450ab86b174664cd3c7ebcef6e035935af1ce8', // STEMCraft (v1 only)
        '9c2be6e4b19feabe9aa2d2be9f043921dc1110a4', // Cairns Survival (v1)
        '59a1af2b487f0ed600e62f2c6ad3baae748b4116', // Cairns Survival (v2)
        'a5204ad169b365015c73f1519b3130dfbaa34fb7', // Cairns Complete Creative (v1)
        '77728dfa1f8fd2444eddcbd9b39cfa0d0b08ba4e', // Cairns Complete Creative (v2)
        'c31a0ef36de080a6e4b5c171209e96fb4deea000', // Cairns Creative Worlds (v1)
        '0a49cb3c3a6572bda5fa6add661330014ee26ef3', // Cairns Creative Worlds (v2)
    ];

    private const PEER_ADDRESS = '203.18.30.83';

    private const PEER_PORT = 54746;

    public function announce(Request $request): Response
    {
        // The info hash is binary and may start with bytes trimmed by web middleware.
        // Read only the required fields from the raw query. Never retain peer data.
        $params = self::parameters((string) $request->server->get('QUERY_STRING', ''));
        $hash = $params['info_hash'] ?? '';
        if (! self::isArchiveHash($hash)) {
            return self::reply('d14:failure reason'.self::encodeString('Unknown archive.').'e');
        }

        $omitPeer = ($params['event'] ?? '') === 'stopped' || ($params['left'] ?? null) === '0';

        // No stable peer ID can be promised; the seeder can change it on restart.
        // Honor noncompact requests that explicitly permit omitted peer IDs.
        // BEP 23 allows compact replies in other cases, regardless of preference.
        if (($params['compact'] ?? '') === '0' && ($params['no_peer_id'] ?? '') === '1') {
            $peers = $omitPeer ? 'le' : 'ld2:ip'.self::encodeString(self::PEER_ADDRESS).'4:porti'.self::PEER_PORT.'eee';
        } else {
            $peers = self::encodeString($omitPeer ? '' : inet_pton(self::PEER_ADDRESS).pack('n', self::PEER_PORT));
        }

        return self::reply('d8:completei1e10:incompletei0e8:intervali180e5:peers'.$peers.'e');
    }

    public function scrape(Request $request): Response
    {
        $known = [];
        foreach (self::fields((string) $request->server->get('QUERY_STRING', '')) as [$name, $value]) {
            if ($name === 'info_hash') {
                $hash = rawurldecode($value);
                if (self::isArchiveHash($hash)) {
                    $known[$hash] = true;
                }
            }
        }
        ksort($known, SORT_STRING);

        $files = '';
        foreach (array_keys($known) as $hash) {
            $files .= self::encodeString($hash).'d8:completei1e10:downloadedi0e10:incompletei0ee';
        }

        return self::reply('d5:filesd'.$files.'ee');
    }

    private static function isArchiveHash(string $hash): bool
    {
        return strlen($hash) === 20 && in_array(bin2hex($hash), self::INFO_HASHES, true);
    }

    /** @return array<string, string> */
    private static function parameters(string $query): array
    {
        $parameters = [];
        foreach (self::fields($query) as [$name, $value]) {
            if (! in_array($name, ['info_hash', 'compact', 'no_peer_id', 'event', 'left'], true)) {
                continue;
            }
            if (array_key_exists($name, $parameters)) {
                return [];
            }
            $parameters[$name] = rawurldecode($value);
        }

        return $parameters;
    }

    /** @return list<array{string, string}> */
    private static function fields(string $query): array
    {
        if (strlen($query) > 4096) {
            return [];
        }

        $fields = [];
        foreach (explode('&', $query) as $field) {
            $fields[] = array_pad(explode('=', $field, 2), 2, '');
        }

        return $fields;
    }

    private static function encodeString(string $value): string
    {
        return strlen($value).':'.$value;
    }

    private static function reply(string $body): Response
    {
        return response($body, 200, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
