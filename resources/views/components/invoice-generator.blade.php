@props([
    'action' => null,
    'method' => 'post',
    'defaults' => [],
    'input' => [],
    'result' => null,
    'error' => null,
    'heading' => 'Invoice Generator',
    'tagline' => 'GST-compliant invoices with HSN/SAC codes and tax breakdowns.',
    'showWorking' => true,
])

<section class="crmleaf-tool crmleaf-tool--invoice-generator" data-crmleaf-tool="invoice-generator">
    <header class="crmleaf-tool__header">
        <h2 class="crmleaf-tool__heading">{{ $heading }}</h2>
        <p class="crmleaf-tool__tagline">{{ $tagline }}</p>
    </header>

    @if ($error)
        <p class="crmleaf-tool__error" role="alert">{{ $error }}</p>
    @endif

    <form class="crmleaf-tool__form"
          method="{{ strtolower($method) === 'get' ? 'get' : 'post' }}"
          action="{{ $action }}"
          data-crmleaf-form>
        @if (strtolower($method) !== 'get')
            @csrf
        @endif

        <label class="crmleaf-field">
            <span>Invoice number</span>
            <input type="text" name="invoice_number" value="{{ old('invoice_number', $input['invoice_number'] ?? ($defaults['invoice_number'] ?? '')) }}" required>
            <small>Rule 46(b) caps this at sixteen characters and requires it to be unique within the financial year.</small>
        </label>

        <label class="crmleaf-field">
            <span>Invoice date</span>
            <input type="date" name="invoice_date" value="{{ old('invoice_date', $input['invoice_date'] ?? ($defaults['invoice_date'] ?? '')) }}" required>
        </label>

        <label class="crmleaf-field">
            <span>Seller state</span>
            <input type="text" name="seller_state" value="{{ old('seller_state', $input['seller_state'] ?? ($defaults['seller_state'] ?? '')) }}" required>
        </label>

        <label class="crmleaf-field">
            <span>Place of supply</span>
            <input type="text" name="buyer_state" value="{{ old('buyer_state', $input['buyer_state'] ?? ($defaults['buyer_state'] ?? '')) }}" required>
            <small>Different from the seller state means IGST; the same state means CGST plus SGST.</small>
        </label>

        <label class="crmleaf-field">
            <span>Buyer GSTIN</span>
            <input type="text" name="buyer_gstin" value="{{ old('buyer_gstin', $input['buyer_gstin'] ?? ($defaults['buyer_gstin'] ?? '')) }}">
        </label>

        <label class="crmleaf-field">
            <span>Line items</span>
            <textarea name="items" rows="4" spellcheck="false">{{ old('items', is_array($input['items'] ?? null) ? json_encode($input['items']) : ($defaults['items'] ?? '')) }}</textarea>
            <small>One object per line: description, hsn or sac, quantity, rate and gstRate.</small>
        </label>

        <label class="crmleaf-field crmleaf-field--bool">
            <input type="hidden" name="reverse_charge" value="0">
            <input type="checkbox" name="reverse_charge" value="1" @checked(old('reverse_charge', $input['reverse_charge'] ?? ($defaults['reverse_charge'] ?? false)))>
            <span>Reverse charge applies</span>
        </label>

        <label class="crmleaf-field">
            <span>Rates as on</span>
            <input type="date" name="as_of" value="{{ old('as_of', $input['as_of'] ?? ($defaults['as_of'] ?? '')) }}">
        </label>

        <input type="hidden" name="tool" value="invoice-generator">

        <div class="crmleaf-tool__actions">
            <button type="submit" class="crmleaf-tool__submit">Calculate</button>
        </div>
    </form>

    {{-- The client-side path writes its answer here; the server-side path fills it below. --}}
    <div class="crmleaf-tool__output" data-crmleaf-output hidden></div>

    @if ($result)
        <div class="crmleaf-tool__result">
            <p class="crmleaf-tool__explain"><code>{{ $result->explain() }}</code></p>

            <table class="crmleaf-tool__figures">
                <tbody>
                @foreach ($result->toArray() as $key => $value)
                    @continue(is_array($value) || str_ends_with((string) $key, '_formatted'))
                    <tr>
                        <th scope="row">{{ ucfirst(str_replace('_', ' ', (string) $key)) }}</th>
                        <td>{{ $result->toArray()[$key.'_formatted'] ?? (is_bool($value) ? ($value ? 'Yes' : 'No') : $value) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>

            @if ($showWorking && count($result->steps()))
                <details class="crmleaf-tool__working" open>
                    <summary>How this was worked out</summary>
                    <ol>
                        @foreach ($result->steps() as $step)
                            <li>
                                <span class="crmleaf-step__label">{{ $step->label }}</span>
                                @if ($step->amount)
                                    <span class="crmleaf-step__amount">{{ $step->amount->format() }}</span>
                                @endif
                                @if ($step->formula)
                                    <code class="crmleaf-step__formula">{{ $step->formula }}</code>
                                @endif
                                @if ($step->citation)
                                    <small class="crmleaf-step__citation">{{ $step->citation }}</small>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </details>
            @endif

            @if (count($result->citations()))
                <ul class="crmleaf-tool__citations">
                    @foreach ($result->citations() as $citation)
                        <li>{{ $citation }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
</section>
