<?php

declare(strict_types=1);

namespace Crmleaf\Payroll\Calculators;

use Crmleaf\Payroll\Contracts\Step;
use Crmleaf\Payroll\Exceptions\InvalidInputException;
use Crmleaf\Payroll\Money;
use Crmleaf\Payroll\Rates\RateRepository;
use Crmleaf\Payroll\Rates\RateTable;
use Crmleaf\Payroll\Results\InvoiceResult;

/**
 * A GST tax invoice: line values, the right tax heads, and the payable rounded
 * to the rupee.
 *
 * One decision in here matters more than all the arithmetic around it. Whether
 * the tax lands as CGST plus SGST or as IGST is not a preference, not a
 * per-customer setting and not something to infer from the buyer's GSTIN: it
 * follows from the place of supply. Same state as the supplier, and the notified
 * rate splits in half between the centre and the state; different state, and the
 * whole of it is integrated tax. Getting it backwards does not produce a
 * rounding error - it pays the money to a government that is not entitled to it
 * and leaves the recipient unable to claim the credit. So the decision is made
 * once, explicitly, near the top, and carried on the result as a field a
 * template cannot ignore.
 */
final class InvoiceGenerator
{
    /**
     * Slab comparison tolerance. Rates arrive as floats from JSON and from form
     * input, and 18.0 read out of one is not always bit-identical to 18 read out
     * of the other.
     */
    private const RATE_EPSILON = 0.0001;

    public function __construct(private readonly RateRepository $rates = new RateRepository())
    {
    }

    /**
     * Each item is ['description' => string, 'sac' => string, 'quantity' => float,
     * 'rate' => numeric, 'gstRate' => float] with an optional 'discount' => numeric.
     * 'hsn' is accepted in place of 'sac': goods and services share the one column
     * on the invoice, and rule 46(f) asks for whichever applies.
     *
     * @param array<int, array<string, mixed>> $items the invoice lines, at least one
     * @param string $buyerGstin the recipient's registration. Validated for shape
     *                           and checksum when given; an empty string is an
     *                           unregistered recipient, which is not an error
     * @param bool $reverseCharge where the recipient is liable for the tax under
     *                            section 9(3) or 9(4), the invoice discloses the
     *                            tax but does not collect it
     * @param \DateTimeImmutable|string|null $asOf overrides the rate version;
     *                                             defaults to the invoice date,
     *                                             so an invoice raised late still
     *                                             applies the law of its own date
     */
    public function calculate(
        string $invoiceNumber,
        \DateTimeImmutable|string $invoiceDate,
        string $sellerState,
        string $buyerState,
        array $items,
        string $buyerGstin = '',
        bool $reverseCharge = false,
        \DateTimeImmutable|string|null $asOf = null,
    ): InvoiceResult {
        $invoiceDate = self::date($invoiceDate);
        $asOf ??= $invoiceDate;

        $table = $this->rates->for('gst', $asOf);
        $citations = self::citations($table);

        $invoiceNumber = $this->validateInvoiceNumber($invoiceNumber, $table);

        $stateCodes = self::stateCodes($table);
        $sellerCode = self::resolveState($sellerState, $stateCodes, 'Seller state');
        $buyerCode = self::resolveState($buyerState, $stateCodes, 'Place of supply');

        // The whole invoice turns on this comparison.
        $interState = $sellerCode !== $buyerCode;
        $supplyType = $interState ? 'inter' : 'intra';

        [$buyerGstin, $warnings] = $this->validateGstin($buyerGstin, $buyerCode, $stateCodes, $table);

        if ($items === []) {
            throw InvalidInputException::outOfRange('Items', 'at least one line', 0);
        }

        $steps = [new Step(
            label: 'Place of supply',
            formula: sprintf(
                '%s (%s) → %s (%s): %s, so the supply is %s-state and the tax is %s',
                $stateCodes[$sellerCode],
                $sellerCode,
                $stateCodes[$buyerCode],
                $buyerCode,
                $interState ? 'different states' : 'the same state',
                $supplyType,
                $interState ? 'IGST at the full rate' : 'CGST and SGST at half the rate each',
            ),
            citation: $citations['place_of_supply'],
            context: ['supply_type' => $supplyType, 'inter_state' => $interState],
        )];

        $slabs = self::slabs($table);
        $divisor = $table->float('intra_state_divisor');

        $lines = [];
        $grossValue = Money::zero();
        $totalDiscount = Money::zero();
        $taxableTotal = Money::zero();
        $cgstTotal = Money::zero();
        $sgstTotal = Money::zero();
        $igstTotal = Money::zero();

        foreach (array_values($items) as $index => $item) {
            $line = $this->line($item, $index, $slabs, $interState, $divisor);

            $lines[] = $line;
            $grossValue = $grossValue->add($line['gross_value']);
            $totalDiscount = $totalDiscount->add($line['discount']);
            $taxableTotal = $taxableTotal->add($line['taxable_value']);
            $cgstTotal = $cgstTotal->add($line['cgst']);
            $sgstTotal = $sgstTotal->add($line['sgst']);
            $igstTotal = $igstTotal->add($line['igst']);

            foreach ($this->lineSteps($line, $index, $interState, $citations) as $step) {
                $steps[] = $step;
            }
        }

        $steps[] = new Step(
            label: 'Total taxable value',
            amount: $taxableTotal,
            formula: $totalDiscount->isZero()
                ? sprintf('sum of %d line%s', count($lines), count($lines) === 1 ? '' : 's')
                : sprintf('%s less discount of %s', $grossValue->format(), $totalDiscount->format()),
            citation: $citations['value_of_supply'],
        );

        if ($interState) {
            $steps[] = new Step(
                label: 'IGST',
                amount: $igstTotal,
                citation: $citations['inter_state_levy'],
            );
        } else {
            $steps[] = new Step(
                label: 'CGST',
                amount: $cgstTotal,
                citation: $citations['intra_state_levy'],
            );
            $steps[] = new Step(
                label: 'SGST',
                amount: $sgstTotal,
                citation: $citations['intra_state_levy'],
            );
        }

        $totalTax = $cgstTotal->add($sgstTotal, $igstTotal);

        // Reverse charge does not remove the tax from the invoice - rule 46(l)
        // still wants it disclosed under each head. It removes it from what the
        // supplier collects, because the recipient pays it to the government
        // themselves under section 9(3) or 9(4).
        $declaration = null;

        if ($reverseCharge) {
            $declaration = $table->string('reverse_charge_declaration');

            $steps[] = new Step(
                label: 'Tax payable by the recipient on reverse charge basis',
                amount: $totalTax,
                formula: 'disclosed on the invoice but not collected, so the invoice total is the taxable value alone',
                citation: $citations['reverse_charge'],
            );
        }

        $totalBeforeRounding = $reverseCharge ? $taxableTotal : $taxableTotal->add($totalTax);

        // Section 170 rounds the payable to the nearest rupee. The difference is
        // shown rather than absorbed: the recipient reconciles the credit they
        // claim against the tax charged, and a silently dropped forty paise
        // breaks that reconciliation.
        $grandTotal = self::roundOff($totalBeforeRounding, $table);
        $roundOff = $grandTotal->subtract($totalBeforeRounding);

        $steps[] = new Step(
            label: 'Round off',
            amount: $roundOff,
            formula: sprintf('%s → %s', $totalBeforeRounding->format(), $grandTotal->format()),
            citation: $citations['rounding'],
        );

        $steps[] = new Step(
            label: 'Invoice total',
            amount: $grandTotal,
            formula: $reverseCharge
                ? sprintf('%s taxable value; tax of %s is payable by the recipient', $taxableTotal->format(), $totalTax->format())
                : sprintf('%s + %s tax', $taxableTotal->format(), $totalTax->format()),
            citation: $citations['invoice_particulars'],
        );

        $result = new InvoiceResult(
            invoiceNumber: $invoiceNumber,
            invoiceDate: $invoiceDate,
            sellerState: $stateCodes[$sellerCode],
            sellerStateCode: $sellerCode,
            buyerState: $stateCodes[$buyerCode],
            buyerStateCode: $buyerCode,
            buyerGstin: $buyerGstin,
            supplyType: $supplyType,
            lines: $lines,
            grossValue: $grossValue,
            totalDiscount: $totalDiscount,
            taxableTotal: $taxableTotal,
            cgst: $cgstTotal,
            sgst: $sgstTotal,
            igst: $igstTotal,
            totalTax: $totalTax,
            totalBeforeRounding: $totalBeforeRounding,
            roundOff: $roundOff,
            grandTotal: $grandTotal,
            reverseCharge: $reverseCharge,
            reverseChargeDeclaration: $declaration,
            warnings: $warnings,
            mandatoryParticulars: self::particulars($table),
        );

        return InvoiceResult::withSteps($result, $steps);
    }

    /**
     * One invoice line, valued and taxed.
     *
     * @param array<string, mixed> $item
     * @param array<int, float> $slabs
     *
     * @return array<string, mixed>
     */
    private function line(array $item, int $index, array $slabs, bool $interState, float $divisor): array
    {
        $position = $index + 1;

        $description = trim((string) ($item['description'] ?? ''));

        if ($description === '') {
            throw InvalidInputException::outOfRange(
                sprintf('Line %d description', $position),
                'a non-empty description, as rule 46(g) requires',
                $description,
            );
        }

        // Rule 46(f) asks for the HSN of goods or the SAC of services in the
        // same column, so either key names the same field.
        $sac = trim((string) ($item['sac'] ?? $item['hsn'] ?? ''));

        if ($sac === '') {
            throw InvalidInputException::outOfRange(
                sprintf('Line %d HSN or SAC', $position),
                'an HSN or SAC code, as rule 46(f) requires',
                $sac,
            );
        }

        $quantity = self::numeric($item['quantity'] ?? null, sprintf('Line %d quantity', $position));

        if ($quantity <= 0) {
            throw InvalidInputException::outOfRange(sprintf('Line %d quantity', $position), 'above zero', $quantity);
        }

        $rate = Money::fromRupees(self::numeric($item['rate'] ?? null, sprintf('Line %d rate', $position)));

        if ($rate->isNegative()) {
            throw InvalidInputException::negative(sprintf('Line %d rate', $position));
        }

        $discount = Money::fromRupees(
            self::numeric($item['discount'] ?? 0, sprintf('Line %d discount', $position)),
        );

        if ($discount->isNegative()) {
            throw InvalidInputException::negative(sprintf('Line %d discount', $position));
        }

        $gstRate = self::numeric($item['gstRate'] ?? null, sprintf('Line %d GST rate', $position));

        if (!self::isSlab($gstRate, $slabs)) {
            throw InvalidInputException::outOfRange(
                sprintf('Line %d GST rate', $position),
                'one of the notified slabs '.implode(', ', array_map(self::percent(...), $slabs)).' per cent',
                self::percent($gstRate),
            );
        }

        $grossValue = $rate->multiply($quantity);

        // Section 15(3)(a): a discount given at the time of supply and shown on
        // the invoice comes out of the value of supply, so it is taxed on the
        // net rather than deducted from the gross afterwards.
        $taxableValue = $grossValue->subtract($discount);

        if ($taxableValue->isNegative()) {
            throw InvalidInputException::outOfRange(
                sprintf('Line %d discount', $position),
                sprintf('no more than the line value of %s', $grossValue->format()),
                $discount->format(),
            );
        }

        // Each head is computed on its own half-rate rather than by halving the
        // total tax, which is what the two State and Central returns are filed
        // on and keeps each head correct to the paise in its own right.
        $halfRate = $gstRate / $divisor;

        return [
            'position' => $position,
            'description' => $description,
            'sac' => $sac,
            'quantity' => $quantity,
            'rate' => $rate,
            'gross_value' => $grossValue,
            'discount' => $discount,
            'taxable_value' => $taxableValue,
            'gst_rate' => $gstRate,
            'cgst_rate' => $interState ? 0.0 : $halfRate,
            'sgst_rate' => $interState ? 0.0 : $halfRate,
            'igst_rate' => $interState ? $gstRate : 0.0,
            'cgst' => $interState ? Money::zero() : $taxableValue->percentage($halfRate),
            'sgst' => $interState ? Money::zero() : $taxableValue->percentage($halfRate),
            'igst' => $interState ? $taxableValue->percentage($gstRate) : Money::zero(),
        ];
    }

    /**
     * @param array<string, mixed> $line
     * @param array<string, string> $citations
     *
     * @return array<int, Step>
     */
    private function lineSteps(array $line, int $index, bool $interState, array $citations): array
    {
        /** @var Money $rate */
        $rate = $line['rate'];
        /** @var Money $discount */
        $discount = $line['discount'];
        /** @var Money $taxableValue */
        $taxableValue = $line['taxable_value'];

        $label = sprintf('Line %d - %s (%s)', $index + 1, $line['description'], $line['sac']);

        $steps = [new Step(
            label: $label,
            amount: $taxableValue,
            formula: $discount->isZero()
                ? sprintf('%s × %s', self::quantity((float) $line['quantity']), $rate->format())
                : sprintf(
                    '(%s × %s) − %s discount',
                    self::quantity((float) $line['quantity']),
                    $rate->format(),
                    $discount->format(),
                ),
            citation: $citations['value_of_supply'],
            context: ['sac' => $line['sac'], 'quantity' => $line['quantity']],
        )];

        if ($interState) {
            $steps[] = new Step(
                label: sprintf('Line %d IGST at %s%%', $index + 1, self::percent((float) $line['igst_rate'])),
                amount: $line['igst'],
                formula: sprintf('%s%% × %s', self::percent((float) $line['igst_rate']), $taxableValue->format()),
                citation: $citations['inter_state_levy'],
            );

            return $steps;
        }

        foreach (['cgst' => 'CGST', 'sgst' => 'SGST'] as $key => $head) {
            $steps[] = new Step(
                label: sprintf('Line %d %s at %s%%', $index + 1, $head, self::percent((float) $line[$key.'_rate'])),
                amount: $line[$key],
                formula: sprintf(
                    '%s%% × %s - half of the %s%% slab',
                    self::percent((float) $line[$key.'_rate']),
                    $taxableValue->format(),
                    self::percent((float) $line['gst_rate']),
                ),
                citation: $citations['intra_state_levy'],
            );
        }

        return $steps;
    }

    /**
     * The recipient's GSTIN, checked for shape and checksum.
     *
     * A mistyped registration number is a caller error and is refused, because
     * an invoice carrying one denies the recipient their credit. A registration
     * in a state other than the place of supply is *not* an error - a
     * Karnataka-registered buyer can lawfully take delivery in Tamil Nadu - so
     * that comes back as a warning on the result instead.
     *
     * @param array<int|string, string> $stateCodes
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private function validateGstin(string $gstin, string $buyerCode, array $stateCodes, RateTable $table): array
    {
        $gstin = strtoupper(trim($gstin));

        if ($gstin === '') {
            return ['', []];
        }

        $length = $table->int('gstin.length');

        if (strlen($gstin) !== $length) {
            throw InvalidInputException::outOfRange(
                'Buyer GSTIN',
                sprintf('exactly %d characters', $length),
                sprintf('%s (%d characters)', $gstin, strlen($gstin)),
            );
        }

        if (preg_match('#'.$table->string('gstin.pattern').'#', $gstin) !== 1) {
            throw InvalidInputException::outOfRange(
                'Buyer GSTIN',
                sprintf(
                    'a two-digit state code, a ten-character PAN, an entity digit, the letter %s and a checksum '
                    .'character - for example 27AAPFU0939F1ZV',
                    $table->string('gstin.fourteenth_character'),
                ),
                $gstin,
            );
        }

        $expected = self::checksumCharacter($gstin, $table);

        if ($gstin[$length - 1] !== $expected) {
            throw InvalidInputException::outOfRange(
                'Buyer GSTIN',
                sprintf('a valid MOD-36 checksum - %s should end in "%s"', substr($gstin, 0, $length - 1), $expected),
                $gstin,
            );
        }

        $gstinCode = substr($gstin, 0, 2);

        if (!isset($stateCodes[$gstinCode])) {
            throw InvalidInputException::unknownOption(
                'GST state code in the buyer GSTIN',
                $gstinCode,
                self::codeList($stateCodes),
            );
        }

        $warnings = [];

        if ($gstinCode !== $buyerCode) {
            $warnings[] = sprintf(
                'Buyer GSTIN %s is registered in %s (%s) but the place of supply is %s (%s). That is lawful where '
                .'delivery is elsewhere, but check it: the two normally agree, and if the place of supply is wrong '
                .'so is the choice between IGST and CGST plus SGST.',
                $gstin,
                $stateCodes[$gstinCode],
                $gstinCode,
                $stateCodes[$buyerCode],
                $buyerCode,
            );
        }

        return [$gstin, $warnings];
    }

    /**
     * The MOD-36 check character of a GSTIN.
     *
     * Every character maps to its index in 0-9A-Z. Positions are weighted 1, 2,
     * 1, 2 … from the left, and *both digits* of each base-36 product go into
     * the sum - which is the part hand-rolled implementations drop, and why they
     * accept transpositions the portal rejects.
     */
    private static function checksumCharacter(string $gstin, RateTable $table): string
    {
        $charset = $table->string('gstin.checksum_charset');
        $over = $table->int('gstin.checksum_over_characters');
        $base = strlen($charset);
        $sum = 0;

        for ($position = 0; $position < $over; ++$position) {
            $value = strpos($charset, $gstin[$position]);

            if ($value === false) {
                throw InvalidInputException::outOfRange(
                    'Buyer GSTIN',
                    'made up only of the characters '.$charset,
                    $gstin,
                );
            }

            $product = $value * ($position % 2 === 0 ? 1 : 2);
            $sum += intdiv($product, $base) + $product % $base;
        }

        return $charset[($base - $sum % $base) % $base];
    }

    private function validateInvoiceNumber(string $invoiceNumber, RateTable $table): string
    {
        $invoiceNumber = trim($invoiceNumber);
        $maxLength = $table->int('invoice_number_max_length');

        // '#' rather than '/' as the delimiter: rule 46(b) allows a slash inside
        // an invoice series, so the pattern itself contains one.
        if (preg_match('#'.$table->string('invoice_number_pattern').'#', $invoiceNumber) !== 1) {
            throw InvalidInputException::outOfRange(
                'Invoice number',
                sprintf(
                    'at most %d characters of letters, numerals, hyphen and slash, as rule 46(b) requires',
                    $maxLength,
                ),
                $invoiceNumber,
            );
        }

        return $invoiceNumber;
    }

    /**
     * @param array<int|string, string> $stateCodes
     */
    private static function resolveState(string $state, array $stateCodes, string $field): string
    {
        $state = trim($state);

        if ($state === '') {
            throw InvalidInputException::outOfRange($field, 'a state name or two-digit GST state code', $state);
        }

        // A two-digit code is accepted as readily as a name: the field is filled
        // from a GSTIN as often as it is typed out.
        if (preg_match('/^\d{1,2}$/', $state) === 1) {
            $code = str_pad($state, 2, '0', STR_PAD_LEFT);

            if (isset($stateCodes[$code])) {
                return $code;
            }

            throw InvalidInputException::unknownOption($field, $state, self::codeList($stateCodes));
        }

        $needle = self::normaliseState($state);

        foreach ($stateCodes as $code => $name) {
            if (self::normaliseState($name) === $needle) {
                return self::code($code);
            }
        }

        throw InvalidInputException::unknownOption($field, $state, array_values($stateCodes));
    }

    private static function normaliseState(string $state): string
    {
        return strtolower((string) preg_replace('/[^a-z]/i', '', $state));
    }

    /**
     * The state map straight off the table.
     *
     * Its keys are not uniformly typed and cannot be made so: PHP turns the JSON
     * key "27" into the integer 27 while "07" keeps its leading zero and stays a
     * string, and writing an integer-like string back into an array key converts
     * it again. So the keys are read through code() wherever one escapes into a
     * result or a message, and lookups rely on PHP casting them back.
     *
     * @return array<int|string, string>
     */
    private static function stateCodes(RateTable $table): array
    {
        $codes = [];

        foreach ($table->array('state_codes') as $code => $name) {
            $codes[$code] = (string) $name;
        }

        return $codes;
    }

    private static function code(int|string $code): string
    {
        return str_pad((string) $code, 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param array<int|string, string> $stateCodes
     *
     * @return array<int, string>
     */
    private static function codeList(array $stateCodes): array
    {
        return array_map(self::code(...), array_keys($stateCodes));
    }

    /**
     * @return array<int, float>
     */
    private static function slabs(RateTable $table): array
    {
        return array_map(static fn (mixed $slab): float => (float) $slab, array_values($table->array('slabs')));
    }

    /**
     * @param array<int, float> $slabs
     */
    private static function isSlab(float $rate, array $slabs): bool
    {
        foreach ($slabs as $slab) {
            if (abs($slab - $rate) < self::RATE_EPSILON) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array{clause: string, particular: string}>
     */
    private static function particulars(RateTable $table): array
    {
        $particulars = [];

        foreach ($table->array('invoice_particulars') as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $particulars[] = [
                'clause' => (string) ($entry['clause'] ?? ''),
                'particular' => (string) ($entry['particular'] ?? ''),
            ];
        }

        return $particulars;
    }

    /**
     * The per-rule citations, taken from the table rather than assembled from
     * its statute line. GST spans three enactments and a set of rules, and a
     * step that cites all four says nothing - the reader needs the section that
     * decides *that* step.
     *
     * @return array<string, string>
     */
    private static function citations(RateTable $table): array
    {
        $citations = [];

        foreach ($table->array('citations') as $key => $citation) {
            $citations[(string) $key] = (string) $citation;
        }

        return $citations;
    }

    private static function roundOff(Money $amount, RateTable $table): Money
    {
        $multiple = $table->int('round_off_to');

        return Money::fromPaise((int) round($amount->paise / $multiple) * $multiple);
    }

    private static function date(\DateTimeImmutable|string $date): \DateTimeImmutable
    {
        if ($date instanceof \DateTimeImmutable) {
            return $date->setTime(0, 0);
        }

        try {
            return (new \DateTimeImmutable($date))->setTime(0, 0);
        } catch (\Exception) {
            throw InvalidInputException::outOfRange('Invoice date', 'a parseable date', $date);
        }
    }

    private static function numeric(mixed $value, string $field): float
    {
        if (!is_numeric($value)) {
            throw InvalidInputException::outOfRange($field, 'a number', $value);
        }

        return (float) $value;
    }

    private static function percent(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.');
    }

    private static function quantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }
}
