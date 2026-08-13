<?php

declare(strict_types=1);

namespace Crmleaf\Payroll\Results;

use Crmleaf\Payroll\Contracts\Step;
use Crmleaf\Payroll\Money;
use Crmleaf\Payroll\Support\Result;

/**
 * A GST tax invoice: the lines, the tax heads the place of supply demands, and
 * the payable rounded to the rupee.
 *
 * The field that matters most here is `supplyType`. Everything downstream of it
 * - whether `cgst` and `sgst` carry the tax or `igst` does, which government the
 * money reaches, whether the recipient can take credit - follows from that one
 * decision, and it is a fact about the place of supply rather than a setting.
 * It is exposed as a first-class field so a template can never quietly print the
 * wrong pair of columns.
 */
final class InvoiceResult extends Result
{
    private const ONES = [
        '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen',
        'Eighteen', 'Nineteen',
    ];

    private const TENS = [
        '', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety',
    ];

    /**
     * @param 'intra'|'inter' $supplyType
     * @param array<int, array<string, mixed>> $lines one entry per invoice line, amounts as Money
     * @param array<int, string> $warnings things worth telling the issuer about that do not
     *                                     make the invoice wrong - a buyer GSTIN registered
     *                                     in a state other than the place of supply, chiefly
     * @param array<int, array{clause: string, particular: string}> $mandatoryParticulars
     */
    public function __construct(
        public readonly string $invoiceNumber,
        public readonly \DateTimeImmutable $invoiceDate,
        public readonly string $sellerState,
        public readonly string $sellerStateCode,
        public readonly string $buyerState,
        public readonly string $buyerStateCode,
        public readonly string $buyerGstin,
        public readonly string $supplyType,
        public readonly array $lines,
        public readonly Money $grossValue,
        public readonly Money $totalDiscount,
        public readonly Money $taxableTotal,
        public readonly Money $cgst,
        public readonly Money $sgst,
        public readonly Money $igst,
        public readonly Money $totalTax,
        public readonly Money $totalBeforeRounding,
        public readonly Money $roundOff,
        public readonly Money $grandTotal,
        public readonly bool $reverseCharge,
        public readonly ?string $reverseChargeDeclaration = null,
        public readonly array $warnings = [],
        public readonly array $mandatoryParticulars = [],
    ) {
    }

    /**
     * @param array<int, Step> $steps
     * @param array<int, string> $citations
     */
    public static function withSteps(self $result, array $steps, array $citations = []): self
    {
        return $result->withWorking($steps, $citations);
    }

    public function isInterState(): bool
    {
        return $this->supplyType === 'inter';
    }

    /**
     * 'IGST' or 'CGST + SGST' - the column heading the invoice needs.
     */
    public function taxHead(): string
    {
        return $this->isInterState() ? 'IGST' : 'CGST + SGST';
    }

    /**
     * The amount the supplier actually collects. On a reverse charge supply that
     * is the taxable value alone: the tax is computed and disclosed, but the
     * recipient pays it to the government directly.
     */
    public function amountCollected(): Money
    {
        return $this->grandTotal;
    }

    /**
     * "Rupees Fifty Nine Thousand Only" - rule 46 does not require the words,
     * but every Indian invoice carries them and a cheque drawn against one is
     * read from the words rather than the figures.
     *
     * Written out here rather than borrowed from a formatter package because
     * ext-intl renders a lakh as "hundred thousand" in several ICU versions, and
     * a tax invoice that says "hundred thousand" is not an Indian invoice.
     */
    public function amountInWords(): string
    {
        return self::toWords($this->grandTotal);
    }

    public function explain(): string
    {
        $tax = $this->isInterState()
            ? sprintf('IGST %s', $this->igst->format())
            : sprintf('CGST %s + SGST %s', $this->cgst->format(), $this->sgst->format());

        return sprintf(
            'Tax invoice %s dated %s: %s (%s) → %s (%s) is an %s-state supply, so the tax is %s. '
            .'Taxable value %s, tax %s, %s = %s, rounded to %s (round-off %s).',
            $this->invoiceNumber,
            $this->invoiceDate->format('d-m-Y'),
            $this->sellerState,
            $this->sellerStateCode,
            $this->buyerState,
            $this->buyerStateCode,
            $this->supplyType,
            $tax,
            $this->taxableTotal->format(),
            $this->totalTax->format(),
            $this->reverseCharge
                ? 'tax payable by the recipient on reverse charge so the invoice total excludes it'
                : 'total',
            $this->totalBeforeRounding->format(),
            $this->grandTotal->format(),
            $this->roundOff->format(),
        );
    }

    public function toArray(): array
    {
        return [
            'invoice_number' => $this->invoiceNumber,
            'invoice_date' => $this->invoiceDate->format('Y-m-d'),
            'seller_state' => $this->sellerState,
            'seller_state_code' => $this->sellerStateCode,
            'buyer_state' => $this->buyerState,
            'buyer_state_code' => $this->buyerStateCode,
            'buyer_gstin' => $this->buyerGstin,
            'place_of_supply' => sprintf('%s (%s)', $this->buyerState, $this->buyerStateCode),
            'supply_type' => $this->supplyType,
            'tax_head' => $this->taxHead(),

            'lines' => array_map(self::lineToArray(...), $this->lines),

            'gross_value' => $this->grossValue->toRupees(),
            'gross_value_formatted' => $this->grossValue->format(),
            'total_discount' => $this->totalDiscount->toRupees(),
            'total_discount_formatted' => $this->totalDiscount->format(),
            'taxable_total' => $this->taxableTotal->toRupees(),
            'taxable_total_formatted' => $this->taxableTotal->format(),
            'cgst' => $this->cgst->toRupees(),
            'cgst_formatted' => $this->cgst->format(),
            'sgst' => $this->sgst->toRupees(),
            'sgst_formatted' => $this->sgst->format(),
            'igst' => $this->igst->toRupees(),
            'igst_formatted' => $this->igst->format(),
            'total_tax' => $this->totalTax->toRupees(),
            'total_tax_formatted' => $this->totalTax->format(),
            'total_before_rounding' => $this->totalBeforeRounding->toRupees(),
            'total_before_rounding_formatted' => $this->totalBeforeRounding->format(),
            'round_off' => $this->roundOff->toRupees(),
            'round_off_formatted' => $this->roundOff->format(),
            'grand_total' => $this->grandTotal->toRupees(),
            'grand_total_formatted' => $this->grandTotal->format(),
            'amount_in_words' => $this->amountInWords(),

            'reverse_charge' => $this->reverseCharge,
            'reverse_charge_declaration' => $this->reverseChargeDeclaration,
            'warnings' => $this->warnings,
            'mandatory_particulars' => $this->mandatoryParticulars,
        ];
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return array<string, mixed>
     */
    private static function lineToArray(array $line): array
    {
        $row = [];

        foreach ($line as $key => $value) {
            if ($value instanceof Money) {
                $row[$key] = $value->toRupees();
                $row[$key.'_formatted'] = $value->format();

                continue;
            }

            $row[$key] = $value;
        }

        return $row;
    }

    private static function toWords(Money $amount): string
    {
        $paise = abs($amount->paise);
        $words = 'Rupees '.self::words(intdiv($paise, 100));

        if ($paise % 100 > 0) {
            $words .= ' and '.self::words($paise % 100).' Paise';
        }

        return ($amount->isNegative() ? 'Minus ' : '').$words.' Only';
    }

    private static function words(int $number): string
    {
        if ($number === 0) {
            return 'Zero';
        }

        $parts = [];

        // Indian units stop being powers of a thousand after the first: past
        // thousand come lakh (10^5) and crore (10^7), so the divisors step by a
        // hundred rather than by a thousand.
        foreach ([10_000_000 => 'Crore', 100_000 => 'Lakh', 1_000 => 'Thousand', 100 => 'Hundred'] as $divisor => $label) {
            if ($number >= $divisor) {
                $parts[] = self::words(intdiv($number, $divisor)).' '.$label;
                $number %= $divisor;
            }
        }

        if ($number > 0) {
            $parts[] = $number < 20
                ? self::ONES[$number]
                : trim(self::TENS[intdiv($number, 10)].' '.self::ONES[$number % 10]);
        }

        return implode(' ', $parts);
    }
}
