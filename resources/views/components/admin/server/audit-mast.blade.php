@props(['event' => null])

@php
    $security = request()->routeIs('admin.server.security.*');
    $tabs = [
        ['title' => 'Audit Log', 'route' => route('admin.server.audit'), 'active' => !$security],
        ['title' => 'Website Security', 'route' => route('admin.server.security.index'), 'active' => $security],
    ];
@endphp

<x-mast
    :title="$event?->label() ?? ($security ? 'Website Security' : 'Audit Log')"
    :description="$security && !$event ? 'Review unusual sign-ins, blocked attempts and sensitive downloads.' : null"
    :back-route="$event ? 'admin.server.security.index' : null"
    :back-title="$event ? 'Website Security' : null"
    :tabs="$tabs"
/>
