<?php

declare(strict_types=1);

namespace App\Plugins\UblPlugin\Tests;

use App\Plugins\UblPlugin\Libraries\UblGenerator;
use CodeIgniter\Test\CIUnitTestCase;
use DOMDocument;
use DOMElement;

final class UblGeneratorTest extends CIUnitTestCase
{
    public function testGenerate_ProducesWellFormedXml(): void
    {
        $xml = (new UblGenerator())->generate($this->saleData());

        $doc = new DOMDocument();
        $this->assertTrue($doc->loadXML($xml), 'Generated UBL must be well-formed XML');
    }

    public function testGenerate_UsesPeppolBis3CustomizationId(): void
    {
        $doc = $this->parse($this->generate());

        $this->assertSame(
            'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0',
            $this->text($doc, 'CustomizationID')
        );
    }

    public function testGenerate_SetsPeppolProfileId(): void
    {
        $doc = $this->parse($this->generate());

        $this->assertSame('urn:fdc:peppol.eu:2017:poacc:billing:01:1.0', $this->text($doc, 'ProfileID'));
    }

    public function testGenerate_PrepaidAmountEqualsPaidAmountForSettledSale(): void
    {
        // total 121.00, amount_due 0 => fully paid => PrepaidAmount 121.00 (BR-CO-16).
        $doc = $this->parse($this->generate());

        $this->assertSame('121.00', $this->text($doc, 'PrepaidAmount'));
        $this->assertSame('0.00', $this->text($doc, 'PayableAmount'));
    }

    public function testGenerate_UnpaidSaleHasZeroPrepaidAndFullPayable(): void
    {
        $doc = $this->parse($this->generate(['amount_due' => '121.00']));

        $this->assertSame('0.00', $this->text($doc, 'PrepaidAmount'));
        $this->assertSame('121.00', $this->text($doc, 'PayableAmount'));
    }

    public function testGenerate_SetsDocumentCurrencyCode(): void
    {
        $doc = $this->parse($this->generate());

        $this->assertSame('EUR', $this->text($doc, 'DocumentCurrencyCode'));
    }

    public function testGenerate_EmitsOneInvoiceLinePerCartItem(): void
    {
        $doc = $this->parse($this->generate());

        $lines = $doc->getElementsByTagNameNS('*', 'InvoiceLine');
        $this->assertCount(1, $lines);
        $this->assertSame('100.00', $this->text($lines->item(0), 'LineExtensionAmount'));
    }

    public function testGenerate_TaxTotalSumsTaxAmounts(): void
    {
        $doc = $this->parse($this->generate());

        $this->assertSame('21.00', $this->text($doc, 'TaxAmount'));
    }

    public function testGenerate_TaxIncludedExtractsNetPrice(): void
    {
        // Gross 50.00 with 21% VAT => net 50 / 1.21 = 41.32 per unit.
        $doc = $this->parse($this->generate(['tax_included' => true]));

        $this->assertSame('41.32', $this->text($doc, 'PriceAmount'));
    }

    public function testGenerate_TaxExclusiveKeepsCartPrice(): void
    {
        $doc = $this->parse($this->generate(['tax_included' => false]));

        $this->assertSame('50.00', $this->text($doc, 'PriceAmount'));
    }

    public function testGenerate_PercentDiscountReducesNetPrice(): void
    {
        $cart    = $this->saleData()['cart'];
        $cart[1]['discount']      = '10';
        $cart[1]['discount_type'] = PERCENT;

        $doc = $this->parse($this->generate(['cart' => $cart]));

        // 50.00 less 10% = 45.00 net per unit.
        $this->assertSame('45.00', $this->text($doc, 'PriceAmount'));
    }

    private function generate(array $overrides = []): string
    {
        return (new UblGenerator())->generate(array_merge($this->saleData(), $overrides));
    }

    private function parse(string $xml): DOMDocument
    {
        $doc = new DOMDocument();
        $doc->loadXML($xml);

        return $doc;
    }

    private function text(DOMDocument|DOMElement $node, string $localName): ?string
    {
        return $node->getElementsByTagNameNS('*', $localName)->item(0)?->textContent;
    }

    private function saleData(): array
    {
        return [
            'invoice_number'   => 'INV-001',
            'transaction_date' => '2026-01-15',
            'currency_code'    => 'EUR',
            'config'           => [
                'company'        => 'Acme BV',
                'address'        => "Meir 55\n2000 Antwerp",
                'state'          => 'Antwerp',
                'country'        => 'Belgium',
                'account_number' => 'BE0123456789',
                'tax_id'         => '',
                'phone'          => '+32 3 123 45 67',
            ],
            'customer_object'  => (object) [
                'company_name'   => '',
                'first_name'     => 'John',
                'last_name'      => 'Doe',
                'address_1'      => 'Main Street 1',
                'address_2'      => '',
                'city'           => 'Brussels',
                'zip'            => '1000',
                'state'          => '',
                'country'        => 'Belgium',
                'email'          => 'john@example.com',
                'phone_number'   => '',
                'account_number' => '',
                'tax_id'         => '',
            ],
            'cart'             => [
                1 => [
                    'item_id'       => 10,
                    'line'          => 1,
                    'name'          => 'Widget',
                    'description'   => 'A widget',
                    'item_number'   => 'WID-1',
                    'quantity'      => '2',
                    'price'         => '50.00',
                    'discount'      => '0',
                    'discount_type' => 0,
                ],
            ],
            'item_taxes'       => [
                10 => [['percent' => '21.00', 'name' => 'VAT 21%']],
            ],
            'taxes'            => [
                ['tax_rate' => '21.00', 'sale_tax_amount' => '21.00', 'sale_tax_basis' => '100.00'],
            ],
            'tax_included'     => false,
            'subtotal'         => '100.00',
            'total'            => '121.00',
            'amount_due'       => '0',
        ];
    }
}