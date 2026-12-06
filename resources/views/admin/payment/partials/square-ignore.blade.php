@php
    $squareIgnoreFromList = $squareIgnoreFromList ?? false;
    $squareIgnorePaymentId = $squareIgnoreFromList
        ? (int) old('square_ignore_payment_id', 0)
        : $customerPayment->id;
    $squareIgnoreAction = $squareIgnoreFromList
        ? ($squareIgnoreListActions[$squareIgnorePaymentId] ?? null)
        : route('admin.payment.square.ignore', $customerPayment);
    $reopenSquareIgnore = $squareIgnoreAction && $errors->hasAny(['reason_code', 'reason_other', 'square_ignore']);
@endphp
<x-ui.list-dialog id="square-ignore-dialog" title="Ignore Square Payment" :centered="true" size="small">
    <form method="POST" @if($squareIgnoreAction) action="{{ $squareIgnoreAction }}" @endif class="space-y-4 p-4 text-sm">
        @csrf
        <input type="hidden" name="square_ignore_payment_id" value="{{ $squareIgnorePaymentId }}">
        @if($squareIgnoreFromList)
            <input type="hidden" name="square_ignore_from_list" value="1">
        @endif

        <p data-square-ignore-label class="font-semibold text-gray-900">
            @if($squareIgnorePaymentId > 0) Payment #{{ $squareIgnorePaymentId }} @endif
        </p>
        <p class="text-gray-600">This removes the payment from Square review, alerts and financial totals without deleting or refunding it.</p>

        <x-ui.select label="Reason" name="reason_code" required>
            <option value="">Select reason</option>
            @foreach(\App\Services\SquarePaymentIgnore::REASONS as $reasonKey => $reasonLabel)
                <option value="{{ $reasonKey }}" @selected($reopenSquareIgnore && old('reason_code') === $reasonKey)>{{ $reasonLabel }}</option>
            @endforeach
        </x-ui.select>
        <label for="square-ignore-reason-other" class="block">Details (required if you select Other)</label>
        <x-ui.textarea-control id="square-ignore-reason-other" name="reason_other" rows="2" maxlength="1000">{{ $reopenSquareIgnore ? old('reason_other') : '' }}</x-ui.textarea-control>
        @if($reopenSquareIgnore)
            <div data-square-ignore-errors role="alert" class="text-red-700">
                @foreach(['reason_code', 'reason_other', 'square_ignore'] as $field)
                    @error($field)
                        <p>{{ $message }}</p>
                    @enderror
                @endforeach
            </div>
        @endif
        <div class="flex flex-wrap justify-end gap-2">
            <x-ui.button type="button" color="outline" data-close-dialog>Cancel</x-ui.button>
            <x-ui.button type="submit">Confirm ignore</x-ui.button>
        </div>
    </form>
</x-ui.list-dialog>
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
(() => {
    const dialog = document.getElementById('square-ignore-dialog');
    const form = dialog.querySelector('form');
    const idField = form.elements.namedItem('square_ignore_payment_id');

    // Capture before the site's dialog handler opens the modal and closes the row menu.
    document.addEventListener('click', event => {
        const trigger = event.target.closest?.('[data-square-ignore-action]');
        if (!trigger) return;

        if (idField.value !== trigger.dataset.squareIgnoreId) {
            form.elements.namedItem('reason_code').value = '';
            form.elements.namedItem('reason_other').value = '';
            form.querySelector('[data-square-ignore-errors]')?.remove();
        }
        idField.value = trigger.dataset.squareIgnoreId;
        form.action = trigger.dataset.squareIgnoreAction;
        form.querySelector('[data-square-ignore-label]').textContent = 'Payment #' + idField.value;
    }, true);

    form.addEventListener('submit', event => {
        if (!form.getAttribute('action')) event.preventDefault();
    });

    @if($reopenSquareIgnore)
        dialog.showModal();
    @endif
})();
</script>
