<?php

declare(strict_types=1);

namespace Crmleaf\Payroll\Tests\Calculators;

use Crmleaf\Payroll\Calculators\InvoiceGenerator;
use Crmleaf\Payroll\Contracts\Step;
use Crmleaf\Payroll\Exceptions\InvalidInputException;
use Crmleaf\Payroll\Exceptions\RateNotFoundException;
use Crmleaf\Payroll\Results\InvoiceResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InvoiceGeneratorTest extends TestCase
{
    private const INVOICE_DATE = '2025-08-01';

    /**
     * A GSTIN whose MOD-36 check character is genuinely correct - the sample
     * registration the GST portal's own documentation uses. Maharashtra, 27.
     */
    private const VALID_GSTIN = '27AAPFU0939F1ZV';

    /**
     * The same registration with the check character replaced. Every other
     * character is untouched, so anything that passes this is not checking the
     * checksum at all.
     */
    private const BAD_CHECKSUM_GSTIN = '27AAPFU0939F1ZA';

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private static function invoice(
        array $items,
        string $sellerState = 'Karnataka',
        string $buyerState = 'Karnataka',
        string $buyerGstin = '',
        bool $reverseCharge = false,
    ): InvoiceResult {
        return (new InvoiceGenerator())->calculate(
            invoiceNumber: 'INV-2025-0001',
            invoiceDate: self::INVOICE_DATE,
            sellerState: $sellerState,
            buyerState: $buyerState,
            items: $items,
            buyerGstin: $buyerGstin,
            reverseCharge: $reverseCharge,
            asOf: self::INVOICE_DATE,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function line(array $overrides = []): array
    {
        return $overrides + [
            'description' => 'Payroll processing services',
            'sac' => '998221',
            'quantity' => 1,
            'rate' => 50000,
            'gstRate' => 18,
        ];
    }

    // -----------------------------------------------------------------------
    // Place of supply: the decision the whole invoice turns on.
    // -----------------------------------------------------------------------

    public function testAnIntraStateSupplySplitsTheSlabIntoEqualCgstAndSgstHalves(): void
    {
        $result = self::invoice([self::line()], sellerState: 'Karnataka', buyerState: 'Karnataka');

        self::assertSame('intra', $result->supplyType);
        self::assertFalse($result->isInterState());
        self::assertSame('CGST + SGST', $result->taxHead());

        self::assertSame(5000000, $result->taxableTotal->paise);
        self::assertSame(450000, $result->cgst->paise, '18% intra-state is 9% CGST.');
        self::assertSame(450000, $result->sgst->paise, '18% intra-state is 9% SGST.');
        self::assertSame(0, $result->igst->paise, 'No integrated tax arises on an intra-state supply.');
        self::assertSame(900000, $result->totalTax->paise);
        self::assertSame(5900000, $result->grandTotal->paise);

        self::assertSame(9.0, $result->lines[0]['cgst_rate']);
        self::assertSame(9.0, $result->lines[0]['sgst_rate']);
        self::assertSame(0.0, $result->lines[0]['igst_rate']);
    }

    public function testAnInterStateSupplyCarriesTheWholeSlabAsIgst(): void
    {
        $result = self::invoice([self::line()], sellerState: 'Karnataka', buyerState: 'Maharashtra');

        self::assertSame('inter', $result->supplyType);
        self::assertTrue($result->isInterState());
        self::assertSame('IGST', $result->taxHead());

        self::assertSame(900000, $result->igst->paise, '18% inter-state is 18% IGST, undivided.');
        self::assertSame(0, $result->cgst->paise, 'Charging CGST here would pay a state not entitled to it.');
        self::assertSame(0, $result->sgst->paise);
        self::assertSame(900000, $result->totalTax->paise);
        self::assertSame(5900000, $result->grandTotal->paise);

        self::assertSame(18.0, $result->lines[0]['igst_rate']);
    }

    public function testTheTwoSupplyTypesRaiseTheSameTotalTaxByDifferentHeads(): void
    {
        $intra = self::invoice([self::line()], buyerState: 'Karnataka');
        $inter = self::invoice([self::line()], buyerState: 'Maharashtra');

        self::assertSame($intra->totalTax->paise, $inter->totalTax->paise);
        self::assertSame($intra->grandTotal->paise, $inter->grandTotal->paise);
        self::assertNotSame($intra->cgst->paise, $inter->cgst->paise);
    }

    public function testTheStateMayBeGivenAsATwoDigitGstCodeInsteadOfAName(): void
    {
        $result = self::invoice([self::line()], sellerState: '29', buyerState: '27');

        self::assertSame('inter', $result->supplyType);
        self::assertSame('Karnataka', $result->sellerState);
        self::assertSame('27', $result->buyerStateCode);
        self::assertSame('Maharashtra', $result->buyerState);
    }

    public function testStateNamesAreMatchedWithoutRegardToCaseOrPunctuation(): void
    {
        $result = self::invoice([self::line()], sellerState: 'tamil nadu', buyerState: 'TAMILNADU');

        self::assertSame('intra', $result->supplyType);
        self::assertSame('33', $result->buyerStateCode);
    }

    public function testAStateThatIsNotInTheGstCodeMapIsRejected(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessageMatches('/Place of supply/');

        self::invoice([self::line()], buyerState: 'Bangalore');
    }

    // -----------------------------------------------------------------------
    // Line arithmetic.
    // -----------------------------------------------------------------------

    /**
     * Each line is taxed at its own slab, which is the case a single
     * invoice-level rate quietly gets wrong.
     *
     * ₹1,000 at each of the five slabs, intra-state, so each head takes half:
     *   0% → 0, 5% → 2.5% = ₹25, 12% → 6% = ₹60, 18% → 9% = ₹90, 28% → 14% = ₹140.
     */
    public function testEachLineIsTaxedAtItsOwnSlab(): void
    {
        $items = [];

        foreach ([0, 5, 12, 18, 28] as $slab) {
            $items[] = self::line([
                'description' => sprintf('Line at %d%%', $slab),
                'rate' => 1000,
                'gstRate' => $slab,
            ]);
        }

        $result = self::invoice($items, buyerState: 'Karnataka');

        self::assertSame(500000, $result->taxableTotal->paise);
        self::assertSame(31500, $result->cgst->paise);
        self::assertSame(31500, $result->sgst->paise);
        self::assertSame(63000, $result->totalTax->paise);
        self::assertSame(563000, $result->grandTotal->paise);

        self::assertSame(0, $result->lines[0]['cgst']->paise, 'A nil-rated line is a valid line, not an error.');
        self::assertSame(2500, $result->lines[1]['cgst']->paise);
        self::assertSame(6000, $result->lines[2]['cgst']->paise);
        self::assertSame(9000, $result->lines[3]['cgst']->paise);
        self::assertSame(14000, $result->lines[4]['cgst']->paise);
    }

    /**
     * Section 15(3)(a): a discount shown on the invoice comes out of the value
     * of supply, so the tax is charged on the net rather than the gross.
     */
    public function testADiscountReducesTheValueTheTaxIsChargedOn(): void
    {
        $result = self::invoice(
            [self::line(['quantity' => 2, 'rate' => 1000, 'discount' => 200])],
            buyerState: 'Maharashtra',
        );

        self::assertSame(200000, $result->grossValue->paise);
        self::assertSame(20000, $result->totalDiscount->paise);
        self::assertSame(180000, $result->taxableTotal->paise);
        self::assertSame(32400, $result->igst->paise, '18% of ₹1,800, not of ₹2,000.');
        self::assertSame(212400, $result->grandTotal->paise);
    }

    public function testADiscountLargerThanTheLineValueIsRejected(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessageMatches('/Line 1 discount/');

        self::invoice([self::line(['quantity' => 1, 'rate' => 100, 'discount' => 500])]);
    }

    public function testAFractionalQuantityIsPricedThrough(): void
    {
        $result = self::invoice(
            [self::line(['quantity' => 2.5, 'rate' => 400, 'gstRate' => 12])],
            buyerState: 'Maharashtra',
        );

        self::assertSame(100000, $result->taxableTotal->paise);
        self::assertSame(12000, $result->igst->paise);
    }

    // -----------------------------------------------------------------------
    // Section 170 rounding.
    // -----------------------------------------------------------------------

    /**
     * @return array<string, array{float, int, int, int}>
     */
    public static function roundingProvider(): array
    {
        return [
            // rate, taxable paise, round-off paise, grand total paise
            // ₹1,234.56 + 18% IGST of ₹222.22 = ₹1,456.78, which rounds up.
            'a total above the half rupee rounds up' => [1234.56, 123456, 22, 145700],
            // ₹1,000.20 + 18% IGST of ₹180.04 = ₹1,180.24, which rounds down.
            'a total below the half rupee rounds down' => [1000.20, 100020, -24, 118000],
            // A whole-rupee total needs no adjustment at all.
            'a whole rupee total needs no adjustment' => [50000, 5000000, 0, 5900000],
        ];
    }

    #[DataProvider('roundingProvider')]
    public function testTheRoundOffIsShownRatherThanAbsorbed(
        float $rate,
        int $taxablePaise,
        int $roundOffPaise,
        int $grandTotalPaise,
    ): void {
        $result = self::invoice(
            [self::line(['rate' => $rate])],
            buyerState: 'Maharashtra',
        );

        self::assertSame($taxablePaise, $result->taxableTotal->paise);
        self::assertSame($roundOffPaise, $result->roundOff->paise);
        self::assertSame($grandTotalPaise, $result->grandTotal->paise);

        // The round-off has to reconcile, or the recipient cannot match the
        // credit they claim against the tax we charged.
        self::assertSame(
            $result->grandTotal->paise,
            $result->totalBeforeRounding->add($result->roundOff)->paise,
        );
        self::assertSame(0, $result->grandTotal->paise % 100, 'The payable is a whole number of rupees.');
    }

    // -----------------------------------------------------------------------
    // Reverse charge.
    // -----------------------------------------------------------------------

    public function testReverseChargeDisclosesTheTaxButExcludesItFromTheTotal(): void
    {
        $result = self::invoice(
            [self::line(['rate' => 10000])],
            buyerState: 'Maharashtra',
            reverseCharge: true,
        );

        self::assertTrue($result->reverseCharge);
        self::assertSame(1000000, $result->taxableTotal->paise);
        self::assertSame(180000, $result->igst->paise, 'The tax is still computed and disclosed.');
        self::assertSame(180000, $result->totalTax->paise);
        self::assertSame(1000000, $result->grandTotal->paise, 'But the supplier does not collect it.');
        self::assertSame(0, $result->roundOff->paise);

        self::assertNotNull($result->reverseChargeDeclaration);
        self::assertStringContainsString('reverse charge basis', (string) $result->reverseChargeDeclaration);
        self::assertStringContainsString(
            'reverse charge basis',
            (string) $result->toArray()['reverse_charge_declaration'],
        );
    }

    public function testTheSameSupplyWithoutReverseChargeCollectsTheTax(): void
    {
        $forward = self::invoice([self::line(['rate' => 10000])], buyerState: 'Maharashtra');
        $reverse = self::invoice([self::line(['rate' => 10000])], buyerState: 'Maharashtra', reverseCharge: true);

        self::assertSame($forward->totalTax->paise, $reverse->totalTax->paise);
        self::assertSame(1180000, $forward->grandTotal->paise);
        self::assertSame(1000000, $reverse->grandTotal->paise);
        self::assertNull($forward->reverseChargeDeclaration);
    }

    // -----------------------------------------------------------------------
    // GSTIN.
    // -----------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function validGstinProvider(): array
    {
        return [
            // Published sample registrations whose MOD-36 check characters hold.
            'the portal sample registration' => [self::VALID_GSTIN, 'Maharashtra'],
            'a Karnataka registration' => ['29AAGCB7383J1Z4', 'Karnataka'],
            'an Uttar Pradesh registration' => ['09AAACH7409R1ZZ', 'Uttar Pradesh'],
        ];
    }

    #[DataProvider('validGstinProvider')]
    public function testAGstinWithASoundChecksumIsAccepted(string $gstin, string $state): void
    {
        $result = self::invoice([self::line()], buyerState: $state, buyerGstin: $gstin);

        self::assertSame($gstin, $result->buyerGstin);
        self::assertSame([], $result->warnings);
    }

    public function testAGstinIsUppercasedAndTrimmedBeforeItIsChecked(): void
    {
        $result = self::invoice(
            [self::line()],
            buyerState: 'Maharashtra',
            buyerGstin: '  '.strtolower(self::VALID_GSTIN).' ',
        );

        self::assertSame(self::VALID_GSTIN, $result->buyerGstin);
    }

    public function testAGstinWithABrokenChecksumIsRefused(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessageMatches('/MOD-36 checksum/');

        self::invoice([self::line()], buyerState: 'Maharashtra', buyerGstin: self::BAD_CHECKSUM_GSTIN);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedGstinProvider(): array
    {
        return [
            'too short' => ['27AAPFU0939F1Z'],
            'too long' => ['27AAPFU0939F1ZVV'],
            'no state digits' => ['XXAAPFU0939F1ZV'],
            'PAN in the wrong shape' => ['27AAPF00939F1ZV'],
            'the fourteenth character is not Z' => ['27AAPFU0939F1YV'],
        ];
    }

    #[DataProvider('malformedGstinProvider')]
    public function testAMalformedGstinIsRefused(string $gstin): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessageMatches('/Buyer GSTIN/');

        self::invoice([self::line()], buyerState: 'Maharashtra', buyerGstin: $gstin);
    }

    public function testAnUnregisteredBuyerNeedsNoGstinAndRaisesNoWarning(): void
    {
        $result = self::invoice([self::line()], buyerGstin: '');

        self::assertSame('', $result->buyerGstin);
        self::assertSame([], $result->warnings);
    }

    /**
     * A registration in one state and a place of supply in another is lawful -
     * delivery can be elsewhere - so it warns rather than throws. It is still
     * worth saying, because when the place of supply *is* wrong, so is the
     * choice between IGST and CGST plus SGST.
     */
    public function testAGstinRegisteredInAnotherStateWarnsWithoutFailing(): void
    {
        $result = self::invoice(
            [self::line()],
            sellerState: 'Karnataka',
            buyerState: 'Karnataka',
            buyerGstin: self::VALID_GSTIN,
        );

        self::assertCount(1, $result->warnings);
        self::assertStringContainsString('Maharashtra (27)', $result->warnings[0]);
        self::assertStringContainsString('Karnataka (29)', $result->warnings[0]);

        // The supply is still taxed on the place of supply, not on the GSTIN.
        self::assertSame('intra', $result->supplyType);
        self::assertSame(450000, $result->cgst->paise);
        self::assertSame($result->warnings, $result->toArray()['warnings']);
    }

    // -----------------------------------------------------------------------
    // Slabs and other caller errors.
    // -----------------------------------------------------------------------

    /**
     * @return array<string, array{float}>
     */
    public static function invalidSlabProvider(): array
    {
        return [
            'between two slabs' => [17.0],
            'the old service tax rate' => [15.0],
            'negative' => [-5.0],
            'above every slab' => [40.0],
        ];
    }

    #[DataProvider('invalidSlabProvider')]
    public function testARateThatIsNotANotifiedSlabIsRejected(float $gstRate): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessageMatches('/Line 1 GST rate/');

        self::invoice([self::line(['gstRate' => $gstRate])]);
    }

    public function testTheSlabCheckNamesTheLineThatFailedIt(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessageMatches('/Line 2 GST rate/');

        self::invoice([self::line(), self::line(['gstRate' => 17])]);
    }

    public function testAnInvoiceWithNoLinesIsRejected(): void
    {
        $this->expectException(InvalidInputException::class);

        self::invoice([]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function badLineProvider(): array
    {
        return [
            'no description' => [['description' => '  '], 'Line 1 description'],
            'no HSN or SAC' => [['sac' => ''], 'Line 1 HSN or SAC'],
            'zero quantity' => [['quantity' => 0], 'Line 1 quantity'],
            'negative quantity' => [['quantity' => -1], 'Line 1 quantity'],
            'a rate that is not a number' => [['rate' => 'free'], 'Line 1 rate'],
            'a negative rate' => [['rate' => -100], 'Line 1 rate'],
            'a negative discount' => [['discount' => -1], 'Line 1 discount'],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('badLineProvider')]
    public function testAnUnusableLineIsRejectedWithTheFieldNamed(array $overrides, string $field): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessageMatches('/'.preg_quote($field, '/').'/');

        self::invoice([self::line($overrides)]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badInvoiceNumberProvider(): array
    {
        return [
            'empty' => [''],
            'over sixteen characters' => ['INV-2025-000000001'],
            'with characters rule 46(b) does not allow' => ['INV#2025*0001'],
        ];
    }

    #[DataProvider('badInvoiceNumberProvider')]
    public function testAnInvoiceNumberOutsideRule46bIsRejected(string $invoiceNumber): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessageMatches('/Invoice number/');

        (new InvoiceGenerator())->calculate(
            invoiceNumber: $invoiceNumber,
            invoiceDate: self::INVOICE_DATE,
            sellerState: 'Karnataka',
            buyerState: 'Karnataka',
            items: [self::line()],
            asOf: self::INVOICE_DATE,
        );
    }

    public function testASlashInTheSeriesIsAllowedByRule46b(): void
    {
        $result = (new InvoiceGenerator())->calculate(
            invoiceNumber: 'INV/2025-26/001',
            invoiceDate: self::INVOICE_DATE,
            sellerState: 'Karnataka',
            buyerState: 'Karnataka',
            items: [self::line()],
            asOf: self::INVOICE_DATE,
        );

        self::assertSame('INV/2025-26/001', $result->invoiceNumber);
    }

    // -----------------------------------------------------------------------
    // Rate versioning and presentation.
    // -----------------------------------------------------------------------

    public function testTheStatutoryVersionDefaultsToTheInvoiceDateRatherThanToday(): void
    {
        $this->expectException(RateNotFoundException::class);

        // The day before GST came into force. Nothing here is "the current
        // rate", so an invoice dated then finds no table rather than silently
        // applying today's.
        (new InvoiceGenerator())->calculate(
            invoiceNumber: 'INV-1',
            invoiceDate: '2017-06-30',
            sellerState: 'Karnataka',
            buyerState: 'Karnataka',
            items: [self::line()],
        );
    }

    public function testEveryStatutoryStepCarriesACitation(): void
    {
        $result = self::invoice([self::line()], buyerState: 'Maharashtra', reverseCharge: true);

        self::assertNotEmpty($result->steps());

        foreach ($result->steps() as $step) {
            self::assertInstanceOf(Step::class, $step);
            self::assertNotNull($step->citation, sprintf('Step "%s" has no citation.', $step->label));
            self::assertNotSame('', $step->citation);
        }

        self::assertNotEmpty($result->citations());
    }

    public function testThePlaceOfSupplyDecisionIsOnTheRecordAsItsOwnStep(): void
    {
        $result = self::invoice([self::line()], buyerState: 'Maharashtra');
        $step = $result->steps()[0];

        self::assertSame('Place of supply', $step->label);
        self::assertStringContainsString('IGST Act 2017', (string) $step->citation);
        self::assertSame('inter', $step->context['supply_type']);
        self::assertStringContainsString('Karnataka (29) → Maharashtra (27)', (string) $step->formula);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function amountInWordsProvider(): array
    {
        return [
            'a plain thousand' => [50000, 'Rupees Fifty Nine Thousand Only'],
            'crossing a lakh' => [1000000, 'Rupees Eleven Lakh Eighty Thousand Only'],
            'a nil-rated supply' => [0, 'Rupees Zero Only'],
        ];
    }

    #[DataProvider('amountInWordsProvider')]
    public function testTheAmountIsWrittenOutInIndianUnits(int $rate, string $words): void
    {
        $result = self::invoice([
            self::line(['rate' => $rate, 'gstRate' => $rate === 0 ? 0 : 18]),
        ], buyerState: 'Maharashtra');

        self::assertSame($words, $result->amountInWords());
        self::assertSame($words, $result->toArray()['amount_in_words']);
    }

    public function testTheResultSerialisesTheFiguresAndTheLineBreakdown(): void
    {
        $result = self::invoice(
            [self::line(['quantity' => 2, 'rate' => 1000, 'discount' => 200])],
            buyerState: 'Maharashtra',
            buyerGstin: self::VALID_GSTIN,
        );

        $data = $result->toArray();

        self::assertSame('inter', $data['supply_type']);
        self::assertSame('IGST', $data['tax_head']);
        self::assertSame('Maharashtra (27)', $data['place_of_supply']);
        self::assertSame(self::VALID_GSTIN, $data['buyer_gstin']);
        self::assertSame('2025-08-01', $data['invoice_date']);

        self::assertSame(1800.0, $data['taxable_total']);
        self::assertSame('₹1,800.00', $data['taxable_total_formatted']);
        self::assertSame(324.0, $data['igst']);
        self::assertSame(2124.0, $data['grand_total']);

        self::assertCount(1, $data['lines']);
        $line = $data['lines'][0];
        self::assertSame('998221', $line['sac']);
        self::assertSame(2000.0, $line['gross_value']);
        self::assertSame(200.0, $line['discount']);
        self::assertSame(1800.0, $line['taxable_value']);
        self::assertSame('₹324.00', $line['igst_formatted']);

        // Rule 46's own checklist travels with the invoice, so a template has
        // something to check itself against.
        self::assertNotEmpty($data['mandatory_particulars']);
        self::assertSame('46(o)', $data['mandatory_particulars'][14]['clause']);
    }

    public function testTheExplanationNamesBothStatesAndTheHeadTheTaxLandsUnder(): void
    {
        $explanation = self::invoice([self::line()], buyerState: 'Maharashtra')->explain();

        self::assertStringContainsString('Karnataka (29) → Maharashtra (27)', $explanation);
        self::assertStringContainsString('inter-state', $explanation);
        self::assertStringContainsString('IGST ₹9,000.00', $explanation);
    }

    public function testHsnIsAcceptedWhereverSacIs(): void
    {
        $result = self::invoice([[
            'description' => 'Desktop computer',
            'hsn' => '8471',
            'quantity' => 1,
            'rate' => 1000,
            'gstRate' => 18,
        ]]);

        self::assertSame('8471', $result->lines[0]['sac']);
    }
}
