@component('mail::message')
# A Square payment needs allocating

STEMMechanics received a completed Square EFTPOS payment that hasn't been matched to an invoice or ticket. Review the existing payment before making any changes.

@component('mail::button', ['url' => $reviewUrl])
Review payment
@endcomponent
@endcomponent
