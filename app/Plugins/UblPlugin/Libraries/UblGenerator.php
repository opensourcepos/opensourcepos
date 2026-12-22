<?php

declare(strict_types=1);

namespace App\Plugins\UblPlugin\Libraries;

use DOMDocument;
use DOMElement;

/**
 * Generates a Peppol BIS 3.0 compliant UBL 2.1 invoice XML document.
 *
 * The XML is built directly with DOMDocument so the plugin carries no
 * third-party dependency. Element order follows the UBL 2.1 schema
 * sequences, which Peppol validators enforce strictly.
 */
class UblGenerator
{
    private const NS_UBL = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
    private const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private const CUSTOMIZATION_ID = 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0';
    private const PROFILE_ID       = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';
    private const UNIT_CODE        = 'C62';

    private DOMDocument $doc;
    private DOMElement $invoice;
    private string $currency;

    /**
     * @param array $saleData Sale data assembled by SaleData::build()
     */
    public function generate(array $saleData): string
    {
        $this->doc      = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = true;
        $this->currency = (string) ($saleData['currency_code'] ?? 'EUR');

        $this->invoice = $this->doc->createElementNS(self::NS_UBL, 'Invoice');
        $this->invoice->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', self::NS_CBC);
        $this->invoice->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', self::NS_CAC);
        $this->doc->appendChild($this->invoice);

        $this->appendHeader($saleData);
        $this->invoice->appendChild($this->buildAccountingParty($saleData, 'supplier'));
        $this->invoice->appendChild($this->buildAccountingParty($saleData, 'customer'));
        $this->invoice->appendChild($this->buildTaxTotal($saleData));
        $this->invoice->appendChild($this->buildMonetaryTotal($saleData));

        foreach ($this->buildLines($saleData) as $line) {
            $this->invoice->appendChild($line);
        }

        return (string) $this->doc->saveXML();
    }

    private function appendHeader(array $saleData): void
    {
        $this->invoice->appendChild($this->cbc('UBLVersionID', '2.1'));
        $this->invoice->appendChild($this->cbc('CustomizationID', self::CUSTOMIZATION_ID));
        $this->invoice->appendChild($this->cbc('ProfileID', self::PROFILE_ID));
        $this->invoice->appendChild($this->cbc('ID', (string) ($saleData['invoice_number'] ?? '')));
        $this->invoice->appendChild($this->cbc('IssueDate', $this->formatDate($saleData['transaction_date'] ?? null)));
        $this->invoice->appendChild($this->cbc('InvoiceTypeCode', '380'));
        $this->invoice->appendChild($this->cbc('DocumentCurrencyCode', $this->currency));
    }

    private function buildAccountingParty(array $saleData, string $role): DOMElement
    {
        $tagName          = $role === 'supplier' ? 'AccountingSupplierParty' : 'AccountingCustomerParty';
        $accountingParty  = $this->cac($tagName);
        $accountingParty->appendChild($role === 'supplier'
            ? $this->buildSupplierParty($saleData)
            : $this->buildCustomerParty($saleData));

        return $accountingParty;
    }

    private function buildSupplierParty(array $saleData): DOMElement
    {
        $config = $saleData['config'] ?? [];
        $party  = $this->cac('Party');

        $this->appendPartyName($party, (string) ($config['company'] ?? ''));

        $address = $this->buildAddress(
            $this->parseAddress((string) ($config['address'] ?? '')),
            (string) ($config['state'] ?? ''),
            (string) ($config['country'] ?? '')
        );
        $party->appendChild($address);

        $taxId = (string) ($config['account_number'] ?? '');
        if ($taxId === '') {
            $taxId = (string) ($config['tax_id'] ?? '');
        }
        if ($taxId !== '') {
            $party->appendChild($this->buildPartyTaxScheme($taxId));
        }

        return $party;
    }

    private function buildCustomerParty(array $saleData): DOMElement
    {
        $customer = $saleData['customer_object'] ?? null;
        $party    = $this->cac('Party');

        if (!is_object($customer)) {
            return $party;
        }

        $name = (string) ($customer->company_name ?? '');
        if ($name === '') {
            $name = trim((($customer->first_name ?? '')) . ' ' . (($customer->last_name ?? '')));
        }
        $this->appendPartyName($party, $name);

        $address = $this->buildAddress([
            'street' => (string) ($customer->address_1 ?? ''),
            'number' => '',
            'city'   => (string) ($customer->city ?? ''),
            'zip'    => (string) ($customer->zip ?? ''),
        ], (string) ($customer->state ?? ''), (string) ($customer->country ?? ''), (string) ($customer->address_2 ?? ''));
        $party->appendChild($address);

        if (!empty($customer->email) || !empty($customer->phone_number)) {
            $contact = $this->cac('Contact');
            if (!empty($customer->email)) {
                $contact->appendChild($this->cbc('ElectronicMail', (string) $customer->email));
            }
            if (!empty($customer->phone_number)) {
                $contact->appendChild($this->cbc('Telephone', (string) $customer->phone_number));
            }
            $party->appendChild($contact);
        }

        $taxId = (string) ($customer->tax_id ?? '');
        if ($taxId !== '') {
            $party->appendChild($this->buildPartyTaxScheme($taxId));
        }

        return $party;
    }

    private function appendPartyName(DOMElement $party, string $name): void
    {
        if ($name === '') {
            return;
        }

        $partyName = $this->cac('PartyName');
        $partyName->appendChild($this->cbc('Name', $name));
        $party->appendChild($partyName);
    }

    private function buildPartyTaxScheme(string $taxId): DOMElement
    {
        $partyTaxScheme = $this->cac('PartyTaxScheme');
        $partyTaxScheme->appendChild($this->cbc('CompanyID', $taxId));
        $partyTaxScheme->appendChild($this->buildTaxScheme());

        return $partyTaxScheme;
    }

    private function buildTaxScheme(): DOMElement
    {
        $taxScheme = $this->cac('TaxScheme');
        $taxScheme->appendChild($this->cbc('ID', 'VAT'));

        return $taxScheme;
    }

    private function buildAddress(array $parts, string $state, string $country, string $additionalStreet = ''): DOMElement
    {
        $address = $this->cac('PostalAddress');

        $street = (string) ($parts['street'] ?? '');
        if ($street !== '') {
            $address->appendChild($this->cbc('StreetName', $street));
        }

        $number = (string) ($parts['number'] ?? '');
        if ($number !== '') {
            $address->appendChild($this->cbc('BuildingNumber', $number));
        }

        if ($additionalStreet !== '') {
            $address->appendChild($this->cbc('AdditionalStreetName', $additionalStreet));
        }

        $city = (string) ($parts['city'] ?? '');
        if ($city !== '') {
            $address->appendChild($this->cbc('CityName', $city));
        }

        $zip = (string) ($parts['zip'] ?? '');
        if ($zip !== '') {
            $address->appendChild($this->cbc('PostalZone', $zip));
        }

        if ($state !== '') {
            $address->appendChild($this->cbc('CountrySubentity', $state));
        }

        $countryEl = $this->cac('Country');
        $countryEl->appendChild($this->cbc('IdentificationCode', CountryMapper::getCode($country)));
        $address->appendChild($countryEl);

        return $address;
    }

    private function buildTaxTotal(array $saleData): DOMElement
    {
        $taxTotal = $this->cac('TaxTotal');

        $totalTax = 0.0;
        $subTotals = [];

        foreach (($saleData['taxes'] ?? []) as $tax) {
            if (!isset($tax['tax_rate'])) {
                continue;
            }

            $taxRate   = (float) $tax['tax_rate'];
            $taxAmount = (float) ($tax['sale_tax_amount'] ?? 0);
            $taxable   = (float) ($tax['sale_tax_basis'] ?? 0);

            $totalTax += $taxAmount;

            $subTotal        = $this->cac('TaxSubTotal');
            $subTotal->appendChild($this->cbc('TaxableAmount', $this->amount($taxable), ['currencyID' => $this->currency]));
            $subTotal->appendChild($this->cbc('TaxAmount', $this->amount($taxAmount), ['currencyID' => $this->currency]));

            $taxCategory        = $this->cac('TaxCategory');
            $taxCategory->appendChild($this->cbc('ID', $this->taxCategoryId($taxRate)));
            $taxCategory->appendChild($this->cbc('Percent', $this->percent($taxRate)));
            $taxCategory->appendChild($this->buildTaxScheme());
            $subTotal->appendChild($taxCategory);

            $subTotals[] = $subTotal;
        }

        $taxTotal->appendChild($this->cbc('TaxAmount', $this->amount($totalTax), ['currencyID' => $this->currency]));

        foreach ($subTotals as $subTotal) {
            $taxTotal->appendChild($subTotal);
        }

        return $taxTotal;
    }

    private function buildMonetaryTotal(array $saleData): DOMElement
    {
        $subtotal     = (float) ($saleData['subtotal'] ?? 0);
        $total        = (float) ($saleData['total'] ?? 0);
        $amountDue    = (float) ($saleData['amount_due'] ?? 0);
        $taxInclusive = (float) ($saleData['non_cash_total'] ?? $total);
        $prepaid      = max(0.0, $total - $amountDue);

        $monetaryTotal       = $this->cac('LegalMonetaryTotal');
        $monetaryTotal->appendChild($this->cbc('LineExtensionAmount', $this->amount($subtotal), ['currencyID' => $this->currency]));
        $monetaryTotal->appendChild($this->cbc('TaxExclusiveAmount', $this->amount($subtotal), ['currencyID' => $this->currency]));
        $monetaryTotal->appendChild($this->cbc('TaxInclusiveAmount', $this->amount($taxInclusive), ['currencyID' => $this->currency]));
        $monetaryTotal->appendChild($this->cbc('PrepaidAmount', $this->amount($prepaid), ['currencyID' => $this->currency]));
        $monetaryTotal->appendChild($this->cbc('PayableRoundingAmount', $this->amount($total - $taxInclusive), ['currencyID' => $this->currency]));
        $monetaryTotal->appendChild($this->cbc('PayableAmount', $this->amount($amountDue), ['currencyID' => $this->currency]));

        return $monetaryTotal;
    }

    private function buildLines(array $saleData): array
    {
        $lines     = [];
        $itemTaxes = $saleData['item_taxes'] ?? [];
        $isTaxInc  = !empty($saleData['tax_included']);

        foreach (($saleData['cart'] ?? []) as $item) {
            $itemId       = (int) ($item['item_id'] ?? 0);
            $quantity     = (float) ($item['quantity'] ?? 0);
            $unitPrice    = (float) ($item['price'] ?? 0);
            $discount     = (float) ($item['discount'] ?? 0);
            $discountType = (int) ($item['discount_type'] ?? 0);

            $extendedPrice = round($unitPrice * $quantity, 2);

            if ($discountType === PERCENT && $discount > 0) {
                $discountAmount = round($extendedPrice * $discount / 100, 2);
            } else {
                $discountAmount = round($discount, 2);
            }

            $lineExtensionAmount = max(0.0, round($extendedPrice - $discountAmount, 2));
            $pricePerUnit        = $quantity > 0 ? round($lineExtensionAmount / $quantity, 4) : 0.0;

            $taxRate = 0.0;
            if (isset($itemTaxes[$itemId][0])) {
                $taxRate = (float) ($itemTaxes[$itemId][0]['percent'] ?? 0);
            }

            if ($isTaxInc && $taxRate > 0) {
                $pricePerUnit = round($pricePerUnit / (1 + $taxRate / 100), 4);
            }

            $lines[] = $this->buildLine($item, $quantity, $pricePerUnit, $lineExtensionAmount, $taxRate);
        }

        return $lines;
    }

    private function buildLine(array $item, float $quantity, float $pricePerUnit, float $lineExtensionAmount, float $taxRate): DOMElement
    {
        $line = $this->cac('InvoiceLine');

        $line->appendChild($this->cbc('ID', (string) ($item['line'] ?? '1')));

        $invoicedQuantity = $this->cbc('InvoicedQuantity', $this->quantity($quantity), ['unitCode' => self::UNIT_CODE]);
        $line->appendChild($invoicedQuantity);

        $line->appendChild($this->cbc('LineExtensionAmount', $this->amount($lineExtensionAmount), ['currencyID' => $this->currency]));

        $itemEl        = $this->cac('Item');
        $itemEl->appendChild($this->cbc('Name', (string) ($item['name'] ?? '')));
        if (!empty($item['description'])) {
            $itemEl->appendChild($this->cbc('Description', (string) $item['description']));
        }
        if (!empty($item['item_number'])) {
            $sellersItemIdentification = $this->cac('SellersItemIdentification');
            $sellersItemIdentification->appendChild($this->cbc('ID', (string) $item['item_number']));
            $itemEl->appendChild($sellersItemIdentification);
        }
        $itemEl->appendChild($this->buildTaxCategory($taxRate));
        $line->appendChild($itemEl);

        $price        = $this->cac('Price');
        $price->appendChild($this->cbc('PriceAmount', $this->amount($pricePerUnit), ['currencyID' => $this->currency]));
        $baseQuantity = $this->cbc('BaseQuantity', '1', ['unitCode' => self::UNIT_CODE]);
        $price->appendChild($baseQuantity);
        $line->appendChild($price);

        return $line;
    }

    private function buildTaxCategory(float $taxRate): DOMElement
    {
        $taxCategory        = $this->cac('TaxCategory');
        $taxCategory->appendChild($this->cbc('ID', $this->taxCategoryId($taxRate)));
        $taxCategory->appendChild($this->cbc('Percent', $this->percent($taxRate)));
        $taxCategory->appendChild($this->buildTaxScheme());

        return $taxCategory;
    }

    private function taxCategoryId(float $taxRate): string
    {
        if (abs($taxRate) < 0.001) {
            return 'Z';
        }
        if ($taxRate < 0) {
            return 'E';
        }

        return 'S';
    }

    private function parseAddress(string $address): array
    {
        $parts = array_values(array_filter(array_map(trim(...), explode("\n", $address)), static fn (string $p): bool => $p !== ''));

        $result = ['street' => '', 'number' => '', 'city' => '', 'zip' => ''];

        if (!empty($parts)) {
            $result['street'] = $parts[0];
            if (isset($parts[1]) && preg_match('/(\d{4,5})\s*(.+)/', $parts[1], $matches)) {
                $result['zip']  = $matches[1];
                $result['city'] = $matches[2];
            } elseif (isset($parts[1])) {
                $result['city'] = $parts[1];
            }
        }

        return $result;
    }

    private function formatDate(?string $date): string
    {
        if ($date === null || $date === '') {
            return date('Y-m-d');
        }

        $timestamp = strtotime($date);

        return $timestamp !== false ? date('Y-m-d', $timestamp) : date('Y-m-d');
    }

    private function amount(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private function quantity(float $value): string
    {
        $formatted = number_format($value, 4, '.', '');
        $trimmed   = rtrim(rtrim($formatted, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }

    private function percent(float $value): string
    {
        $formatted = number_format($value, 2, '.', '');
        $trimmed   = rtrim(rtrim($formatted, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }

    private function cbc(string $name, ?string $value = null, array $attrs = []): DOMElement
    {
        return $this->make(self::NS_CBC, 'cbc:' . $name, $value, $attrs);
    }

    private function cac(string $name): DOMElement
    {
        return $this->make(self::NS_CAC, 'cac:' . $name, null, []);
    }

    private function make(string $ns, string $qname, ?string $value, array $attrs): DOMElement
    {
        $element = $this->doc->createElementNS($ns, $qname);

        foreach ($attrs as $name => $val) {
            $element->setAttribute($name, (string) $val);
        }

        if ($value !== null && $value !== '') {
            $element->appendChild($this->doc->createTextNode($value));
        }

        return $element;
    }
}