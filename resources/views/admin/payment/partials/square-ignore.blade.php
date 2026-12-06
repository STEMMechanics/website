<section class="mb-4 rounded-lg border border-gray-200 bg-white p-4 text-sm">
    @if($squareIgnoreRecord)
        <p class="font-semibold text-amber-800">Ignored</p>
        @error('square_ignore')
            <p role="alert" class="mt-2 text-red-700">{{ $message }}</p>
        @enderror
        @if($squareIgnoreRecord->reason)
            <p class="mt-1 text-gray-700">{{ $squareIgnoreRecord->reason }}</p>
        @endif
        <p class="mt-1 text-gray-600">Kept in payment history, but excluded from Square sync, review alerts, and financial totals. Undo ignore before changing it.</p>
        <form method="POST" action="{{ route('admin.payment.square.unignore', $customerPayment) }}" class="mt-3">
            @csrf
            @method('DELETE')
            <x-ui.button type="submit" color="outline">Undo ignore</x-ui.button>
        </form>
    @else
        <details @if($errors->hasAny(['reason_code', 'reason_other', 'square_ignore'])) open @endif>
            <summary class="cursor-pointer font-semibold text-primary-color">Ignore Square Payment</summary>
            <p class="mt-2 text-gray-600">This removes the payment from Square review, alerts, and financial totals without deleting or refunding it.</p>
            @error('square_ignore')
                <p role="alert" class="mt-2 text-red-700">{{ $message }}</p>
            @enderror
            <form method="POST" action="{{ route('admin.payment.square.ignore', $customerPayment) }}" class="mt-3 max-w-lg">
                @csrf
                <x-ui.select label="Reason" name="reason_code" required>
                    <option value="">Select reason</option>
                    @foreach(\App\Services\SquarePaymentIgnore::REASONS as $reasonKey => $reasonLabel)
                        <option value="{{ $reasonKey }}" @selected(old('reason_code') === $reasonKey)>{{ $reasonLabel }}</option>
                    @endforeach
                </x-ui.select>
                @error('reason_code')
                    <p role="alert" class="text-red-700">{{ $message }}</p>
                @enderror
                <label for="square-ignore-reason-other" class="mt-3 block">Details (required if you select Other)</label>
                <x-ui.textarea-control id="square-ignore-reason-other" name="reason_other" rows="2" maxlength="1000">{{ old('reason_other') }}</x-ui.textarea-control>
                @error('reason_other')
                    <p role="alert" class="text-red-700">{{ $message }}</p>
                @enderror
                <x-ui.button type="submit" color="outline" class="mt-3">Confirm ignore</x-ui.button>
            </form>
        </details>
    @endif
</section>
