@php
    $version = trim((string) config('app.version', ''));
    $commit = strtolower(trim((string) config('app.commit', '')));
    $validCommit = preg_match('/\A[0-9a-f]{40}\z/', $commit) === 1;
    $isRelease = preg_match('/\Av?(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\z/', $version) === 1;
    $repository = 'https://github.com/STEMMechanics/website';
    $url = $isRelease ? $repository.'/releases/tag/'.$version : ($validCommit ? $repository.'/commit/'.$commit : null);
    $label = $isRelease
        ? 'v'.ltrim($version, 'v')
        : (in_array($version, ['main', 'dev'], true) ? $version : ($validCommit ? 'Build' : 'dev'));
    if ($validCommit) {
        $label .= ' ('.substr($commit, 0, 10).')';
    }
@endphp
<span {{ $attributes }}>
    @if($url)
        <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">{{ $label }}</a>
    @else
        {{ $label }}
    @endif
</span>
