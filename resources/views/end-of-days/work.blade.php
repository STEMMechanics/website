@php
    // Curated workshop photos, not a feed of attendance photos or unpublished media.
    $projects = [
        ['Operation Game', 'operation-game', 'A hand-drawn cardboard operation board wired to a battery.', 900, 675],
        ['Popsicle Bridges', 'popsicle-bridges', 'A model truss bridge made with wooden craft sticks.', 900, 675],
        ['Pinball Machines', 'pinball-machines', 'A tabletop pinball game made from a cardboard tray and found materials.', 900, 675],
        ['Paper Speakers', 'paper-speakers', 'A folded paper speaker wired up beside a tablet on a workbench.', 675, 900],
        ['micro:bit Rock Paper Scissors', 'microbit-rock-paper-scissors', 'A hand holds a lit micro:bit in front of the block code.', 900, 675],
        ['Piggy Strongholds', 'piggy-strongholds', 'A folded paper house beside cut-outs of a pig and a wolf.', 900, 506],
    ];
@endphp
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
        :root{color-scheme:dark;--background:#24170f;--paper:#fff9f0;--accent:#abebff}
        *,*::before,*::after{box-sizing:border-box}
        body{margin:0;background:radial-gradient(ellipse at 20% 0%,#4b311f 0,transparent 45rem),var(--background);color:var(--paper);font-family:Poppins,system-ui,sans-serif;line-height:1.6}
        main{max-width:82rem;margin-inline:auto;padding:clamp(1.15rem,4vw,4rem)}
        header{padding-block:clamp(.45rem,2vw,1.8rem) clamp(1rem,3.5vw,2.7rem)}
        .brand{display:inline-block;width:min(100%,14rem);border-radius:.2rem}
        .brand img{display:block;width:100%;height:auto}
        h1{font-size:clamp(1.8rem,5vw,3.75rem);line-height:1.15;margin:1.25rem 0 0;letter-spacing:-.035em}
        .wall{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:clamp(.7rem,1.4vw,1.2rem)}
        figure{position:relative;margin:0;overflow:hidden;border-radius:.4rem;background:#36251b;border:1px solid #70543f}
        figure img{display:block;width:100%;height:auto;aspect-ratio:4/3;object-fit:cover}
        figcaption{padding:.65rem .8rem;color:var(--paper);font-weight:700;font-size:clamp(.85rem,1.8vw,1.06rem)}
        .brand:focus-visible,figure:focus-visible{outline:3px solid var(--accent);outline-offset:4px}
        @media (max-width:59rem){.wall{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @media (max-width:30rem){.wall{grid-template-columns:1fr}}
        @media (hover:hover) and (pointer:fine) and (min-width:48rem){
            figcaption{position:absolute;inset:auto 0 0;padding:2.1rem 1rem .85rem;background:linear-gradient(transparent,#160f0a);opacity:0}
            figure:hover figcaption,figure:focus figcaption{opacity:1}
        }
        @media (prefers-reduced-motion:no-preference){figcaption{transition:opacity .16s ease}}
    </style>
</head>
<body>
    <main>
        <header>
            <a class="brand" href="/" aria-label="STEMMechanics home">
                <img src="/finale/assets/stemmechanics-logo.png" width="2047" height="364" alt="STEMMechanics">
            </a>
            <h1>See what we made</h1>
        </header>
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
</body>
</html>
