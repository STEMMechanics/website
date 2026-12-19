@php($copy = \App\Support\EndOfDaysCopy::content())
<!doctype html>
<html lang="en-AU">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#24170f">
  <meta name="description" content="The world archives of STEMCraft and Cairns Minecraft.">
  <title>{{ $copy['archive_title'] }} | STEMMechanics</title>
  <style>
    @font-face{font-family:Poppins;src:url("/finale/assets/poppins-regular.woff2") format("woff2");font-weight:400;font-display:swap}
    @font-face{font-family:Poppins;src:url("/finale/assets/poppins-bold.woff2") format("woff2");font-weight:700;font-display:swap}
    :root{color-scheme:dark;--paper:#fff9f0;--muted:#f6e9d9;--link:#abebff;--background:#24170f}
    *,*::before,*::after{box-sizing:border-box}
    body{margin:0;min-height:100vh;background:var(--background);color:var(--paper);font-family:Poppins,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;font-size:1rem;line-height:1.75}
    .scene,.shade{position:fixed;inset:0;z-index:-1;pointer-events:none}
    .scene{background:#41291b url("/finale/assets/workbench.webp") 62% center/cover no-repeat}
    .shade{background:linear-gradient(90deg,rgba(21,13,9,.96) 0%,rgba(26,16,10,.94) 27%,rgba(31,18,10,.80) 38%,rgba(31,18,10,.46) 48%,rgba(31,18,10,.03) 72%)}
    main{isolation:isolate;min-height:100vh;min-height:100svh;display:grid;align-items:center;
      padding:clamp(2rem,6vw,6.5rem);padding-left:max(clamp(1.5rem,6vw,6.5rem),env(safe-area-inset-left));
      padding-right:max(clamp(1.5rem,6vw,6.5rem),env(safe-area-inset-right))}
    .note{max-width:min(36vw,29rem)}
    h1{margin:0 0 clamp(1.2rem,2.7vw,2.25rem);font-size:inherit}
    .brand{display:inline-flex;align-items:center;width:min(100%,18rem);}
    .brand img{display:block;width:100%;height:auto}
    .copy{white-space:pre-line;overflow-wrap:anywhere}
    p{margin:0 0 1rem;color:var(--muted)}
    .signoff{margin:0 0 1.1rem}
    .signoff strong{font-weight:700;color:var(--paper)}
    a{display:inline-block;max-width:100%;padding:.2rem 0;color:var(--link);text-underline-offset:.22em;overflow-wrap:anywhere}
    a:focus-visible{outline:2px solid var(--link);outline-offset:.25rem;border-radius:.1rem}
    @media(max-width:62rem) and (min-width:46.01rem){
      .note{max-width:min(42vw,26rem)}
      .shade{background:linear-gradient(90deg,rgba(21,13,9,.96),rgba(26,16,10,.93) 31%,rgba(31,18,10,.80) 43%,rgba(31,18,10,.10) 77%)}
    }
    @media(max-width:46rem){
      .scene{background-position:72% center}
      .shade{background:linear-gradient(180deg,rgba(21,13,9,.98),rgba(26,16,10,.94) 39%,rgba(31,18,10,.87) 64%,rgba(31,18,10,.33) 83%,rgba(31,18,10,.06) 100%)}
      main{align-items:start;padding-top:max(2.6rem,calc(env(safe-area-inset-top) + 1.5rem));padding-bottom:max(15rem,calc(env(safe-area-inset-bottom) + 11rem))}
      .note{max-width:31rem}
      h1{margin-bottom:1.35rem}
      .brand{width:min(100%,18rem);padding:.67rem .85rem}
      p{margin-bottom:.85rem}
    }
    @media(max-width:23rem){
      main{padding-left:max(1rem,env(safe-area-inset-left));padding-right:max(1rem,env(safe-area-inset-right));padding-top:max(1.6rem,env(safe-area-inset-top));padding-bottom:8rem}
      .note{line-height:1.58}
      a{font-size:.93rem}
    }
    @media(max-width:46rem) and (max-height:42rem){
      main{padding-top:max(1.5rem,env(safe-area-inset-top));padding-bottom:10.5rem}
    }
    .archive-page main{align-items:start}

    .note.archive{max-width:min(45vw,38rem)}
    .archive h1{font-size:clamp(1.8rem,3.7vw,3rem);line-height:1.13;margin:1.35rem 0 .85rem}
    .archive h2{font-size:1.38rem;line-height:1.3;margin:0 0 .6rem}
    .archive h3{font-size:1rem;line-height:1.4;margin:0 0 .2rem}
    .archives{margin:1.25rem 0;padding:1rem 1.1rem;background:rgba(33,21,14,.83);border:1px solid rgba(255,249,240,.28);border-radius:.55rem;scroll-margin-top:1rem;overflow-wrap:anywhere}
    .archives p:last-child{margin:0}
    .world-links{display:flex;flex-wrap:wrap;gap:.25rem 1.2rem}
    .worlds{padding:0;margin:0;list-style:none}
    .world{padding:.85rem 0;border-top:1px solid rgba(255,249,240,.24)}
    .world:last-child{padding-bottom:0}
    .world p{margin-bottom:.15rem}
    @media(max-width:46rem){

      .archive-page main{padding-bottom:3rem}
      .note.archive{max-width:34rem}
    }
  </style>
</head>
<body class="archive-page">
  <main>
    <div class="scene" aria-hidden="true"></div>
    <div class="shade" aria-hidden="true"></div>
    <section class="note archive" aria-labelledby="archive-title">
      <a class="brand" href="/" aria-label="STEMMechanics home"><img src="/finale/assets/stemmechanics-logo.png" width="2047" height="364" alt="STEMMechanics"></a>
      <h1 id="archive-title">{{ $copy['archive_title'] }}</h1>
      @if($copy['archive_intro'] !== '')<p class="copy">{{ $copy['archive_intro'] }}</p>@endif
      <section class="archives" id="stemcraft" aria-labelledby="stemcraft-title">
        <h2 id="stemcraft-title">{{ $copy['stemcraft_heading'] }}</h2>
        @if($downloads->isEmpty())
          @if($copy['stemcraft_availability'] !== '')<p class="copy">{{ $copy['stemcraft_availability'] }}</p>@endif
        @else
          <ul class="worlds">
            @foreach($downloads as $download)
              <li class="world">
                <h3>{{ $download->title }}</h3>
                <p>Minecraft {{ $download->edition }} {{ $download->version }} · {{ \Illuminate\Support\Number::fileSize($download->bytes, precision: 2) }}</p>
                <div class="world-links">
                  <a href="{{ route('minecraft.archive.download', ['filename' => $download->filename]) }}" aria-label="Download {{ $download->title }}">Download ZIP</a>
                  @if($download->magnet_uri)
                    <a href="{{ $download->magnet_uri }}" aria-label="Torrent magnet link for {{ $download->title }}">Torrent magnet link</a>
                  @endif
                </div>
              </li>
            @endforeach
          </ul>
        @endif
        @if($copy['stemcraft_compatibility'] !== '')<p class="copy">{{ $copy['stemcraft_compatibility'] }}</p>@endif
      </section>
      <section class="archives" id="cairns-minecraft" aria-labelledby="cairns-title">
        <h2 id="cairns-title">{{ $copy['cairns_heading'] }}</h2>
        @if($copy['cairns_intro'] !== '')<p class="copy">{{ $copy['cairns_intro'] }}</p>@endif
        <ul class="worlds"><li class="world"><h3>Creative worlds</h3><p>3.59 GB · The Creative maps without the server software.</p><div class="world-links"><a href="/downloads/2205-cm-creative.zip" aria-label="Download Creative worlds">Download ZIP</a><a href="magnet:?xt=urn:btih:c31a0ef36de080a6e4b5c171209e96fb4deea000&amp;xt=urn:btmh:12200a49cb3c3a6572bda5fa6add661330014ee26ef3e8013bd165541bb6d37e1103&amp;dn=2205-cm-creative.zip&amp;xl=3585899092&amp;tr=https%3A%2F%2Fwww.stemmechanics.com.au%2Fminecraft%2Ftracker%2Fannounce&amp;tr=udp%3A%2F%2Fexodus.desync.com%3A6969%2Fannounce&amp;tr=udp%3A%2F%2Fopen.stealth.si%3A80%2Fannounce&amp;tr=udp%3A%2F%2Ftracker.torrent.eu.org%3A451%2Fannounce&amp;tr=udp%3A%2F%2Ftracker.opentrackr.org%3A1337%2Fannounce" aria-label="Torrent magnet link for Creative worlds">Torrent magnet link</a></div></li>
<li class="world"><h3>Survival server archive</h3><p>6.09 GB · The original Survival server archive.</p><div class="world-links"><a href="/downloads/2103-cm-survival.zip" aria-label="Download Survival server archive">Download ZIP</a><a href="magnet:?xt=urn:btih:9c2be6e4b19feabe9aa2d2be9f043921dc1110a4&amp;xt=urn:btmh:122059a1af2b487f0ed600e62f2c6ad3baae748b4116c1c2b3728601d1bb39cb0763&amp;dn=2103-cm-survival.zip&amp;xl=6094337868&amp;tr=https%3A%2F%2Fwww.stemmechanics.com.au%2Fminecraft%2Ftracker%2Fannounce&amp;tr=udp%3A%2F%2Ftracker.torrent.eu.org%3A451%2Fannounce&amp;tr=udp%3A%2F%2Fexodus.desync.com%3A6969%2Fannounce&amp;tr=udp%3A%2F%2Fopen.stealth.si%3A80%2Fannounce&amp;tr=udp%3A%2F%2Ftracker.opentrackr.org%3A1337%2Fannounce" aria-label="Torrent magnet link for Survival server archive">Torrent magnet link</a></div></li>
<li class="world"><h3>Complete Creative server archive</h3><p>6.71 GB · The final Creative server export, including plugins and server software. Most players only need the Creative worlds download.</p><div class="world-links"><a href="/downloads/2205-cm-creative-complete.zip" aria-label="Download Complete Creative server archive">Download ZIP</a><a href="magnet:?xt=urn:btih:a5204ad169b365015c73f1519b3130dfbaa34fb7&amp;xt=urn:btmh:122077728dfa1f8fd2444eddcbd9b39cfa0d0b08ba4e27fe2c7c7039c86efb5f81a0&amp;dn=2205-cm-creative-complete.zip&amp;xl=6712439230&amp;tr=https%3A%2F%2Fwww.stemmechanics.com.au%2Fminecraft%2Ftracker%2Fannounce&amp;tr=udp%3A%2F%2Ftracker.torrent.eu.org%3A451%2Fannounce&amp;tr=udp%3A%2F%2Ftracker.opentrackr.org%3A1337%2Fannounce&amp;tr=udp%3A%2F%2Fopen.stealth.si%3A80%2Fannounce&amp;tr=udp%3A%2F%2Fexodus.desync.com%3A6969%2Fannounce" aria-label="Torrent magnet link for Complete Creative server archive">Torrent magnet link</a></div></li></ul>
      </section>
    </section>
  </main>
</body>
</html>
