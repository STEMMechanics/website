<?php

namespace Tests\Feature;

use App\Models\SiteOption;
use App\Support\EndOfDays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MinecraftPeerTrackerTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/minecraft/tracker/announce?';

    private const HASH = 'f8450ab86b174664cd3c7ebcef6e035935af1ce8';

    private const HEADER = 'd8:completei1e10:incompletei0e8:intervali180e5:peers';

    public function test_all_published_archive_aliases_return_only_the_pinned_compact_peer_in_end_of_days_mode(): void
    {
        SiteOption::query()->create(['name' => EndOfDays::OPTION, 'value' => '1']);

        foreach ([
            self::HASH,
            '9c2be6e4b19feabe9aa2d2be9f043921dc1110a4',
            '59a1af2b487f0ed600e62f2c6ad3baae748b4116',
            'a5204ad169b365015c73f1519b3130dfbaa34fb7',
            '77728dfa1f8fd2444eddcbd9b39cfa0d0b08ba4e',
            'c31a0ef36de080a6e4b5c171209e96fb4deea000',
            '0a49cb3c3a6572bda5fa6add661330014ee26ef3',
        ] as $hash) {
            $url = self::URL.'info_hash='.rawurlencode(hex2bin($hash)).'&compact=1&peer_id=ignored&ip=192.0.2.9';
            $this->get($url)->assertOk()
                ->assertContent(self::HEADER.'6:'.pack('C4n', 203, 18, 30, 83, 54746).'e')
                ->assertHeader('Content-Type', 'application/octet-stream')
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeaderMissing('Set-Cookie');
        }
    }

    public function test_supports_noncompact_and_defaults_to_compact_without_id_consent(): void
    {
        $url = self::URL.'info_hash='.rawurlencode(hex2bin(self::HASH));
        $this->get($url.'&compact=0&no_peer_id=1')
            ->assertOk()->assertContent(self::HEADER.'ld2:ip12:203.18.30.834:porti54746eeee');
        $this->get($url.'&compact=0')
            ->assertOk()->assertContent(self::HEADER.'6:'.pack('C4n', 203, 18, 30, 83, 54746).'e');
        $this->get($url.'&event=stopped')->assertOk()->assertContent(self::HEADER.'0:e');
        $this->get($url.'&left=0&event=started')->assertOk()->assertContent(self::HEADER.'0:e');
        $this->get($url.'&left=9223372036854775807')->assertOk()
            ->assertContent(self::HEADER.'6:'.pack('C4n', 203, 18, 30, 83, 54746).'e');
        $this->get($url.'&event=stopped&compact=0&no_peer_id=1')->assertOk()->assertContent(self::HEADER.'lee');
    }

    public function test_scrape_reports_only_known_hashes_once_in_binary_order(): void
    {
        $stemcraft = hex2bin(self::HASH);
        $creative = hex2bin('0a49cb3c3a6572bda5fa6add661330014ee26ef3');
        $statistics = 'd8:completei1e10:downloadedi0e10:incompletei0ee';

        $this->get('/minecraft/tracker/scrape?info_hash='.rawurlencode($stemcraft)
            .'&info_hash='.str_repeat('x', 20)
            .'&info_hash='.rawurlencode($creative)
            .'&info_hash='.rawurlencode($stemcraft))
            ->assertOk()
            ->assertContent('d5:filesd20:'.$creative.$statistics.'20:'.$stemcraft.$statistics.'ee')
            ->assertHeaderMissing('Set-Cookie');
        $this->get('/minecraft/tracker/scrape')->assertOk()->assertContent('d5:filesdee');
    }

    public function test_unapproved_invalid_and_ambiguous_hash_queries_return_no_peers(): void
    {
        $hash = rawurlencode(hex2bin(self::HASH));

        foreach (['', 'info_hash='.self::HASH, 'info_hash='.str_repeat('x', 20), 'info_hash='.$hash.'&info_hash='.$hash] as $query) {
            $this->get(self::URL.$query)->assertOk()->assertContent('d14:failure reason16:Unknown archive.e');
        }
    }
}
