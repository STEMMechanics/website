@php($projects = config('workshop_portfolio.photos'))
<!doctype html>
<html lang="en-AU">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#24170f">
    <meta name="description" content="A look back at what we made in STEMMechanics workshops.">
    <title>See what we made | STEMMechanics</title>
    <style>
        @font-face{font-family:Poppins;src:url("/finale/assets/poppins-regular.woff2") format("woff2");font-weight:400;font-display:swap}
        @font-face{font-family:Poppins;src:url("/finale/assets/poppins-bold.woff2") format("woff2");font-weight:700;font-display:swap}
        :root{color-scheme:dark;--background:#18100c;--paper:#fff9f0;--accent:#abebff}
        *,*::before,*::after{box-sizing:border-box}
        body{margin:0;background:var(--background);color:var(--paper);font-family:Poppins,system-ui,sans-serif;line-height:1.35}
        .sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap;border:0}
        .return-control{position:fixed;z-index:2;top:max(.75rem,env(safe-area-inset-top));left:max(.75rem,env(safe-area-inset-left));
            display:inline-flex;align-items:center;gap:.75rem;min-height:2.75rem;padding:.5rem .8rem;color:var(--paper);background:#21160fee;
            border:1px solid #fff9f050;border-radius:.45rem;box-shadow:0 .35rem 1.1rem #0007;text-decoration:none}
        .return-control svg{width:1.2rem;height:1.2rem}
        .return-control img{display:block;width:clamp(7.75rem,14vw,11rem);height:auto}
        .return-control[data-hidden="true"]:not(:focus-visible):not(:hover){opacity:0;pointer-events:none}
        .return-control:focus-visible,figure:focus-visible{outline:3px solid var(--accent);outline-offset:-3px}
        .wall{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:0}
        figure{position:relative;margin:0;overflow:hidden;aspect-ratio:4/3;background:#36251b}
        figure img{display:block;width:100%;height:100%;object-fit:cover}
        figcaption{position:absolute;inset:auto 0 0;padding:1.5rem .65rem .5rem;background:linear-gradient(transparent,#160f0af5);
            color:var(--paper);font-weight:700;font-size:clamp(.72rem,1.4vw,1rem);overflow-wrap:break-word}
        @media (max-width:74rem){.wall{grid-template-columns:repeat(3,minmax(0,1fr))}}
        @media (max-width:45rem){.wall{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @media (hover:hover) and (pointer:fine){
            figcaption{opacity:0}
            figure:is(:hover,:focus-visible) figcaption{opacity:1}
        }
        @media (prefers-reduced-motion:no-preference){figcaption,.return-control{transition:opacity .18s ease}}
    </style>
</head>
<body>
    <a class="return-control" href="/" aria-label="STEMMechanics home" title="Back to STEMMechanics home" data-gallery-return>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M19 12H5m6-6-6 6 6 6"/>
        </svg>
        <img src="/finale/assets/stemmechanics-logo.png" width="2047" height="364" alt="">
    </a>
    <main>
        <h1 class="sr-only">See what we made</h1>
        <section class="wall" aria-label="Workshop portfolio">
            @foreach($projects as [$name, $filename, $description, $width, $height])
                <figure tabindex="0">
                    <img src="/finale/assets/work/{{ $filename }}.webp" alt="{{ $description }}"
                         width="{{ $width }}" height="{{ $height }}" loading="{{ $loop->first ? 'eager' : 'lazy' }}" decoding="async">
                    <figcaption>{{ $name }}</figcaption>
                </figure>
            @endforeach
        </section>
    </main>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        (() => {
            const control = document.querySelector('[data-gallery-return]');
            let previous = Math.max(0, window.scrollY);
            let scrollingUp = false;
            let pointerAtTop = false;
            let frame = 0;
            const update = () => {
                frame = 0;
                const current = Math.max(0, window.scrollY);
                if (Math.abs(previous - current) >= 5) {
                    scrollingUp = current < previous;
                    previous = current;
                }
                control.dataset.hidden = String(current > 72 && !scrollingUp && !pointerAtTop);
            };
            const schedule = () => {
                if (!frame) frame = window.requestAnimationFrame(update);
            };
            window.addEventListener('scroll', schedule, { passive: true });
            window.addEventListener('pointermove', (event) => {
                if (event.pointerType !== 'mouse') return;
                const nearTop = event.clientY <= 80;
                if (nearTop !== pointerAtTop) {
                    pointerAtTop = nearTop;
                    schedule();
                }
            }, { passive: true });
            document.documentElement.addEventListener('pointerleave', () => {
                pointerAtTop = false;
                schedule();
            });
            update();
        })();
    </script>
</body>
</html>
