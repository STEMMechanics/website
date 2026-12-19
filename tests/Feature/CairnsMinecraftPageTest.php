<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CairnsMinecraftPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_cairns_minecraft_page_renders_archive_content(): void
    {
        config()->set('services.cairns_minecraft.creative_complete_url', 'https://cdn.example.com/cairns-minecraft/2205-cm-creative-complete.zip');
        config()->set('services.cairns_minecraft.creative_url', 'https://cdn.example.com/cairns-minecraft/2205-cm-creative.zip');
        config()->set('services.cairns_minecraft.creative_complete_magnet_url', 'magnet:?xt=urn:btih:creative-complete');
        config()->set('services.cairns_minecraft.creative_magnet_url', 'magnet:?xt=urn:btih:creative');
        config()->set('services.cairns_minecraft.survival_magnet_url', 'magnet:?xt=urn:btih:survival');

        $response = $this->get(route('cairns.minecraft'));

        $response->assertOk();
        $response->assertSeeText('Cairns Minecraft');
        $response->assertSeeText('Cairns Minecraft closed in May 2022.');
        $response->assertSeeText('Cairns Minecraft was developed to stimulate ideas and discussion with young people about urban design; architecture; public art and space.');
        $response->assertSeeText('STEMCraft started in July 2023, and many players moved across to the new server.');
        $response->assertSeeText('Workshops, builds, and community activity continued there, giving the same group a place to keep learning, creating, and connecting after Cairns Minecraft closed.');
        $response->assertSeeText('2205-cm-creative-complete.zip');
        $response->assertSeeText('2205-cm-creative.zip');
        $response->assertSeeText('Magnet');
        $response->assertSee('meta name="robots" content="index, follow"', false);
    }

    public function test_both_archive_pages_prioritise_the_first_party_tracker_for_each_cairns_magnet(): void
    {
        $expected = [
            '2103-cm-survival.zip' => ['9c2be6e4b19feabe9aa2d2be9f043921dc1110a4', '59a1af2b487f0ed600e62f2c6ad3baae748b4116c1c2b3728601d1bb39cb0763'],
            '2205-cm-creative.zip' => ['c31a0ef36de080a6e4b5c171209e96fb4deea000', '0a49cb3c3a6572bda5fa6add661330014ee26ef3e8013bd165541bb6d37e1103'],
            '2205-cm-creative-complete.zip' => ['a5204ad169b365015c73f1519b3130dfbaa34fb7', '77728dfa1f8fd2444eddcbd9b39cfa0d0b08ba4e27fe2c7c7039c86efb5f81a0'],
        ];

        foreach ([route('cairns.minecraft'), '/minecraft'] as $url) {
            $response = $this->get($url)->assertOk();
            preg_match_all('/href="(magnet:[^"]+)"/', $response->getContent(), $matches);
            $verified = [];
            foreach ($matches[1] as $href) {
                $parameters = [];
                foreach (explode('&', substr(html_entity_decode($href), strlen('magnet:?'))) as $part) {
                    [$key, $value] = explode('=', $part, 2);
                    $parameters[$key][] = rawurldecode($value);
                }

                $filename = $parameters['dn'][0];
                if (! isset($expected[$filename])) {
                    continue;
                }

                [$v1, $v2] = $expected[$filename];
                $this->assertSame(['urn:btih:'.$v1, 'urn:btmh:1220'.$v2], $parameters['xt']);
                $this->assertSame('https://www.stemmechanics.com.au/minecraft/tracker/announce', $parameters['tr'][0]);
                $this->assertEqualsCanonicalizing([
                    'udp://exodus.desync.com:6969/announce',
                    'udp://open.stealth.si:80/announce',
                    'udp://tracker.torrent.eu.org:451/announce',
                    'udp://tracker.opentrackr.org:1337/announce',
                ], array_slice($parameters['tr'], 1));
                $verified[] = $filename;
            }

            $this->assertEqualsCanonicalizing(array_keys($expected), $verified);
        }
    }
}
