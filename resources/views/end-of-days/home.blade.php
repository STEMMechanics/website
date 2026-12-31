@php($copy = \App\Support\EndOfDaysCopy::content())
<!doctype html>
<html lang="en-AU">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#24170f">
  <meta name="description" content="A note from James Collins at STEMMechanics.">
  <title>STEMMechanics</title>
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
    .corner-controls{position:fixed;z-index:2;right:max(1rem,calc(env(safe-area-inset-right) + .75rem));bottom:max(1rem,calc(env(safe-area-inset-bottom) + .75rem));
      display:flex;flex-direction:column;align-items:flex-end;gap:.6rem;max-width:calc(100% - 2rem)}
    .corner-links{display:flex;align-items:center;gap:.6rem}
    .corner-links a{display:grid;place-items:center;width:3rem;height:3rem;padding:0;border:1px solid #fff9f077;border-radius:50%;color:var(--paper);background:#24170fe6;box-shadow:0 .35rem 1.25rem #10090480}
    .corner-links a:is(:hover,:focus-visible){color:var(--link);background:#24170f;border-color:var(--link)}
    .corner-links a:focus-visible{border-radius:50%}
    .corner-links svg{width:1.35rem;height:1.35rem}
    .build-version{max-width:100%;padding:.12rem .5rem;border-radius:.3rem;background:#24170fe6;color:var(--muted);font-size:.75rem;line-height:1.4}
    .build-version a{padding:.15rem 0;color:inherit;font-size:inherit;text-decoration:none}
    .build-version a:is(:hover,:focus-visible){color:var(--link);text-decoration:underline}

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
  </style>
</head>
<body>
  <main>
    <div class="scene" aria-hidden="true"></div>
    <div class="shade" aria-hidden="true"></div>
    <section class="note" aria-label="A note from James">
      <h1><span class="brand"><img src="/finale/assets/stemmechanics-logo.png" width="2047" height="364" alt="STEMMechanics"></span></h1>
      @if($copy['farewell'] !== '')
        <p class="copy">{{ $copy['farewell'] }}</p>
      @endif
      @if($copy['future_projects'] !== '')
        <p class="copy">{{ $copy['future_projects'] }}</p>
      @endif
      @if($copy['signoff'] !== '')
        <p class="copy signoff">{{ $copy['signoff'] }}</p>
      @endif
      @if(filter_var($copy['contact_email'], FILTER_VALIDATE_EMAIL))
        <a href="mailto:{{ str_replace('%40', '@', rawurlencode($copy['contact_email'])) }}">{{ $copy['contact_email'] }}</a>
      @endif
    </section>
    <footer class="corner-controls">
      <div class="corner-links">
        <a class="gallery-link" href="{{ route('end-of-days.portfolio', [], false) }}" aria-label="See what we made" title="See what we made">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9" r="1.5"/><path d="m3 17 5-4 3 3 4.5-5 5.5 5"/>
          </svg>
        </a>
        <a class="minecraft-link" href="{{ route('minecraft.archive', [], false) }}" aria-label="Minecraft and STEMCraft downloads" title="Minecraft and STEMCraft downloads">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m12 3 9 4.5v9L12 21l-9-4.5v-9L12 3Z"/><path d="m3 7.5 9 4.5 9-4.5M12 12v9"/>
          </svg>
        </a>
      </div>
      <x-build-version class="build-version" />
    </footer>
  </main>
</body>
</html>
