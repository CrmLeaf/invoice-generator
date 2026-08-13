<?php

declare(strict_types=1);

namespace Crmleaf\Payroll\Tools\InvoiceGenerator\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the wire input for Invoice Generator and turns it into named arguments
 * for Crmleaf\Payroll\Calculators\InvoiceGenerator::calculate().
 *
 * Optional fields that were not sent are left out of the payload entirely
 * rather than passed as null, so the calculator's own documented defaults apply
 * and there is exactly one place each default is written down.
 */
final class InvoiceGeneratorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        if (!$this->submitted()) {
            return [];
        }

        return [
            'invoice_number' => ['required', 'string', 'max:16'],
            'invoice_date' => ['required', 'date'],
            'seller_state' => ['required', 'string', 'max:60'],
            'buyer_state' => ['required', 'string', 'max:60'],
            'buyer_gstin' => ['nullable', 'string', 'max:15'],
            'items' => ['required', 'array'],
            'reverse_charge' => ['nullable', 'boolean'],
            'as_of' => ['nullable', 'date'],
        ];
    }

    /**
     * Named arguments for InvoiceGenerator::calculate().
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        /** @var array<string, mixed> $input */
        $input = $this->validated();

        $payload = [
            'invoiceNumber' => (string) $input['invoice_number'],
            'invoiceDate' => new \DateTimeImmutable((string) $input['invoice_date']),
            'sellerState' => (string) $input['seller_state'],
            'buyerState' => (string) $input['buyer_state'],
            'items' => (array) $input['items'],
        ];

        if (array_key_exists('buyer_gstin', $input) && $input['buyer_gstin'] !== null) {
            $payload['buyerGstin'] = (string) $input['buyer_gstin'];
        }

        if (array_key_exists('reverse_charge', $input) && $input['reverse_charge'] !== null) {
            $payload['reverseCharge'] = (bool) $input['reverse_charge'];
        }

        if (array_key_exists('as_of', $input) && $input['as_of'] !== null) {
            $payload['asOf'] = new \DateTimeImmutable((string) $input['as_of']);
        }

        return $payload;
    }

    /**
     * A bare GET renders an empty form; everything else is a submission.
     */
    public function submitted(): bool
    {
        return $this->isMethod('post') || $this->expectsJson() || $this->query->count() > 0;
    }

    public function wantsDocument(): bool
    {
        return in_array($this->input('format'), ['pdf', 'download'], true);
    }

    public function documentFilename(): string
    {
        $name = (string) $this->input('filename', 'invoice-generator');

        // Anything that is not plainly a filename is discarded rather than
        // sanitised, because a Content-Disposition header is header-injection surface.
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '-', $name) ?? 'invoice-generator';

        return trim($safe, '-.') !== '' ? $safe.'.pdf' : 'invoice-generator.pdf';
    }

    /**
     * The HTML form posts these as JSON text in a textarea, the JSON API sends
     * them as real arrays, and both have to reach the same validator.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'items' => self::decodeJson($this->input('items')),
        ]);
    }

    private static function decodeJson(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : $value;
    }
}
