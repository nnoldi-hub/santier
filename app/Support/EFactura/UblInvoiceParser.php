<?php

namespace App\Support\EFactura;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Reads a Romanian e-Factura (UBL 2.1, CIUS-RO): an Invoice or a CreditNote,
 * either as the XML file itself or as the ZIP downloaded from SPV (which
 * holds the invoice XML plus ANAF's signature XML).
 *
 * Credit notes are returned with negative amounts, so they reduce cost.
 */
class UblInvoiceParser
{
    private const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
    private const NS_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const NS_CREDIT_NOTE = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';

    /** UN/ECE Recommendation 20 unit codes most often seen on construction invoices. */
    public const UNIT_LABELS = [
        'H87' => 'buc',
        'C62' => 'buc',
        'EA' => 'buc',
        'KGM' => 'kg',
        'TNE' => 't',
        'MTR' => 'm',
        'MTK' => 'mp',
        'MTQ' => 'mc',
        'LTR' => 'l',
        'SET' => 'set',
        'PR' => 'pereche',
        'HUR' => 'ora',
        'DAY' => 'zi',
        'XPK' => 'pachet',
        'XPX' => 'palet',
        'XBG' => 'sac',
        'XRO' => 'rola',
        'XPP' => 'buc',
        'XBX' => 'cutie',
        'XCT' => 'bax',
        'XSA' => 'sac',
        'XDR' => 'tambur',
        'KMT' => 'km',
    ];

    /**
     * @return array{
     *   document_type: string, invoice_no: string, issue_date: ?string, due_date: ?string, currency: string,
     *   supplier: array{name: ?string, cui: ?string}, customer: array{name: ?string, cui: ?string},
     *   totals: array{net: float, vat: float, total: float},
     *   lines: array<int, array{line_no: int, supplier_code: ?string, description: string, quantity: float, unit_code: ?string, unit: ?string, unit_price: float, amount_net: float, vat_pct: ?float}>
     * }
     */
    public static function parseFile(string $path, ?string $originalName = null): array
    {
        $name = strtolower($originalName ?? $path);

        if (str_ends_with($name, '.zip')) {
            return self::parseXml(self::extractInvoiceXmlFromZip($path));
        }

        $content = @file_get_contents($path);
        if ($content === false || trim($content) === '') {
            throw new EFacturaParseException('Fisierul este gol sau nu poate fi citit.');
        }

        return self::parseXml($content);
    }

    public static function extractInvoiceXmlFromZip(string $path): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new EFacturaParseException('Serverul nu poate deschide arhive ZIP. Incarca direct fisierul XML al facturii.');
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new EFacturaParseException('Arhiva ZIP nu poate fi deschisa.');
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = (string) $zip->getNameIndex($i);
                $base = strtolower(basename($entry));

                // The SPV archive also holds ANAF's signature as "semnatura_<id>.xml".
                if (! str_ends_with($base, '.xml') || str_starts_with($base, 'semnatura')) {
                    continue;
                }

                $content = $zip->getFromIndex($i);
                if (is_string($content) && (str_contains($content, self::NS_INVOICE) || str_contains($content, self::NS_CREDIT_NOTE))) {
                    return $content;
                }
            }
        } finally {
            $zip->close();
        }

        throw new EFacturaParseException('Arhiva nu contine o factura e-Factura (XML UBL).');
    }

    public static function parseXml(string $xml): array
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        // LIBXML_NONET: never fetch anything over the network. External
        // entities are not expanded (no LIBXML_NOENT), so XXE is not possible.
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded || ! $dom->documentElement) {
            throw new EFacturaParseException('Fisierul nu este un XML valid.');
        }

        $root = $dom->documentElement;
        $isCreditNote = $root->namespaceURI === self::NS_CREDIT_NOTE && $root->localName === 'CreditNote';
        $isInvoice = $root->namespaceURI === self::NS_INVOICE && $root->localName === 'Invoice';

        if (! $isInvoice && ! $isCreditNote) {
            throw new EFacturaParseException('Fisierul nu este o factura e-Factura (lipseste elementul Invoice sau CreditNote UBL).');
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('cac', self::NS_CAC);
        $xpath->registerNamespace('cbc', self::NS_CBC);

        $sign = $isCreditNote ? -1 : 1;
        $currency = self::text($xpath, 'cbc:DocumentCurrencyCode', $root) ?: 'RON';

        $invoiceNo = self::text($xpath, 'cbc:ID', $root);
        if ($invoiceNo === null) {
            throw new EFacturaParseException('Factura nu are numar (cbc:ID).');
        }

        $dueDate = $isInvoice
            ? self::text($xpath, 'cbc:DueDate', $root)
            : self::text($xpath, 'cac:PaymentMeans/cbc:PaymentDueDate', $root);
        $dueDate ??= self::text($xpath, 'cac:PaymentMeans/cbc:PaymentDueDate', $root);

        $net = self::number($xpath, 'cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount', $root);
        $total = self::number($xpath, 'cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount', $root);
        $vat = self::documentVat($xpath, $root, $currency) ?? round($total - $net, 2);

        $lineTag = $isInvoice ? 'cac:InvoiceLine' : 'cac:CreditNoteLine';
        $quantityTag = $isInvoice ? 'cbc:InvoicedQuantity' : 'cbc:CreditedQuantity';

        $lines = [];
        foreach ($xpath->query($lineTag, $root) as $index => $lineNode) {
            /** @var DOMElement $lineNode */
            $quantityNode = $xpath->query($quantityTag, $lineNode)->item(0);
            $unitCode = $quantityNode instanceof DOMElement ? ($quantityNode->getAttribute('unitCode') ?: null) : null;

            $name = self::text($xpath, 'cac:Item/cbc:Name', $lineNode);
            $description = self::text($xpath, 'cac:Item/cbc:Description', $lineNode);

            $lines[] = [
                'line_no' => (int) (self::text($xpath, 'cbc:ID', $lineNode) ?? ($index + 1)),
                'supplier_code' => self::text($xpath, 'cac:Item/cac:SellersItemIdentification/cbc:ID', $lineNode)
                    ?? self::text($xpath, 'cac:Item/cac:StandardItemIdentification/cbc:ID', $lineNode),
                'description' => mb_substr(trim($name ?? $description ?? 'Linie ' . ($index + 1)), 0, 255),
                'quantity' => $sign * self::number($xpath, $quantityTag, $lineNode),
                'unit_code' => $unitCode,
                'unit' => $unitCode !== null ? (self::UNIT_LABELS[strtoupper($unitCode)] ?? $unitCode) : null,
                'unit_price' => self::unitPrice($xpath, $lineNode),
                'amount_net' => round($sign * self::number($xpath, 'cbc:LineExtensionAmount', $lineNode), 2),
                'vat_pct' => self::nullableNumber($xpath, 'cac:Item/cac:ClassifiedTaxCategory/cbc:Percent', $lineNode),
            ];
        }

        return [
            'document_type' => $isCreditNote ? 'credit_note' : 'invoice',
            'invoice_no' => $invoiceNo,
            'issue_date' => self::text($xpath, 'cbc:IssueDate', $root),
            'due_date' => $dueDate,
            'currency' => strtoupper($currency),
            'supplier' => self::party($xpath, $root, 'cac:AccountingSupplierParty/cac:Party'),
            'customer' => self::party($xpath, $root, 'cac:AccountingCustomerParty/cac:Party'),
            'totals' => [
                'net' => round($sign * $net, 2),
                'vat' => round($sign * $vat, 2),
                'total' => round($sign * $total, 2),
            ],
            'lines' => $lines,
        ];
    }

    /**
     * Digits of a Romanian CUI, without the "RO" VAT prefix and spaces.
     */
    public static function normalizeCui(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return $digits !== '' ? $digits : null;
    }

    /**
     * @return array{name: ?string, cui: ?string}
     */
    private static function party(DOMXPath $xpath, DOMElement $root, string $path): array
    {
        $party = $xpath->query($path, $root)->item(0);
        if (! $party instanceof DOMElement) {
            return ['name' => null, 'cui' => null];
        }

        $name = self::text($xpath, 'cac:PartyLegalEntity/cbc:RegistrationName', $party)
            ?? self::text($xpath, 'cac:PartyName/cbc:Name', $party);

        // VAT payers carry "RO<CUI>" in PartyTaxScheme; others only the CUI in PartyLegalEntity.
        $cui = self::text($xpath, 'cac:PartyTaxScheme/cbc:CompanyID', $party)
            ?? self::text($xpath, 'cac:PartyLegalEntity/cbc:CompanyID', $party);

        return ['name' => $name, 'cui' => self::normalizeCui($cui)];
    }

    private static function documentVat(DOMXPath $xpath, DOMElement $root, string $currency): ?float
    {
        // Invoices in another currency may carry a second TaxTotal in RON.
        foreach ($xpath->query('cac:TaxTotal/cbc:TaxAmount', $root) as $node) {
            /** @var DOMElement $node */
            if (strtoupper($node->getAttribute('currencyID')) === strtoupper($currency)) {
                return (float) trim($node->textContent);
            }
        }

        return self::nullableNumber($xpath, 'cac:TaxTotal/cbc:TaxAmount', $root);
    }

    private static function unitPrice(DOMXPath $xpath, DOMElement $line): float
    {
        $price = self::number($xpath, 'cac:Price/cbc:PriceAmount', $line);
        $baseQuantity = self::nullableNumber($xpath, 'cac:Price/cbc:BaseQuantity', $line);

        if ($baseQuantity !== null && $baseQuantity > 0 && $baseQuantity != 1.0) {
            $price = $price / $baseQuantity;
        }

        return round($price, 4);
    }

    private static function text(DOMXPath $xpath, string $query, DOMElement $context): ?string
    {
        $node = $xpath->query($query, $context)->item(0);
        if (! $node) {
            return null;
        }

        $value = trim($node->textContent);

        return $value === '' ? null : $value;
    }

    private static function number(DOMXPath $xpath, string $query, DOMElement $context): float
    {
        return self::nullableNumber($xpath, $query, $context) ?? 0.0;
    }

    private static function nullableNumber(DOMXPath $xpath, string $query, DOMElement $context): ?float
    {
        $value = self::text($xpath, $query, $context);

        return $value !== null && is_numeric($value) ? (float) $value : null;
    }
}
