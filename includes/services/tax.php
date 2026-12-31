<?php
/**
 * Organisation tax registration (e.g. GST). Configured by the platform operator only;
 * fees are treated as tax-inclusive so dues never change when a rate is set.
 */

function oxyfitLoadTaxSettings(PDO $db, string $instId): array {
    $row = [];
    try {
        $stmt = $db->prepare("SELECT taxEnabled, taxLabel, taxId, taxRate, legalName, name FROM institutions WHERE id = ? LIMIT 1");
        $stmt->execute([$instId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $row = [];
    }
    $rate = round((float)($row['taxRate'] ?? 0), 2);
    return [
        'enabled' => ((int)($row['taxEnabled'] ?? 0)) === 1 && $rate > 0,
        'label' => trim((string)($row['taxLabel'] ?? '')) ?: 'GST',
        'taxId' => trim((string)($row['taxId'] ?? '')),
        'rate' => $rate,
        'legalName' => trim((string)($row['legalName'] ?? '')) ?: trim((string)($row['name'] ?? '')),
        'inclusive' => true,
    ];
}

/** Split a tax-inclusive amount into taxable value and tax. */
function oxyfitTaxBreakdown(float $grossAmount, array $tax): array {
    if (empty($tax['enabled']) || (float)$tax['rate'] <= 0 || $grossAmount <= 0) {
        return ['taxable' => round($grossAmount, 2), 'tax' => 0.0];
    }
    $rate = (float)$tax['rate'];
    $taxable = round($grossAmount * 100 / (100 + $rate), 2);
    return ['taxable' => $taxable, 'tax' => round($grossAmount - $taxable, 2)];
}

// ---------------------------------------------------------------------------------------
// GST: per-branch registration, supplier identity and CGST/SGST/IGST split
// ---------------------------------------------------------------------------------------

/** The platform operator's own legal identity, used only for the operator tenant. */
const OXYFIT_OPERATOR_INSTITUTION = 'inst_default';
const OXYFIT_OPERATOR_LEGAL_NAME = 'CONZEX GLOBAL PRIVATE LIMITED';
const OXYFIT_OPERATOR_GSTIN = '27AAMCC0247J1ZK';

const OXYFIT_GST_STATES = [
    '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
    '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
    '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya',
    '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh',
    '24' => 'Gujarat', '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
    '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman and Nicobar Islands',
    '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh', '97' => 'Other Territory',
];

/** Validates GSTIN format, state code and the mod-36 check character. */
function oxyfitGstinValid(string $gstin): bool {
    $gstin = strtoupper(trim($gstin));
    if (!preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $gstin)) return false;
    if (!isset(OXYFIT_GST_STATES[substr($gstin, 0, 2)])) return false;
    $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $sum = 0;
    for ($i = 0; $i < 14; $i++) {
        $p = strpos($chars, $gstin[$i]) * ($i % 2 === 0 ? 1 : 2);
        $sum += intdiv($p, 36) + ($p % 36);
    }
    return $chars[(36 - ($sum % 36)) % 36] === $gstin[14];
}

function oxyfitGstinStateCode(string $gstin): string {
    $gstin = strtoupper(trim($gstin));
    return preg_match('/^(\d{2})[A-Z]{5}\d{4}/', $gstin, $m) && isset(OXYFIT_GST_STATES[$m[1]]) ? $m[1] : '';
}

function oxyfitGstStateLabel(string $code): string {
    return isset(OXYFIT_GST_STATES[$code]) ? OXYFIT_GST_STATES[$code] . ' (' . $code . ')' : '';
}

/**
 * Who is issuing a document for this tenant and branch. Tenants other than the platform operator
 * never inherit the operator's legal name or GSTIN.
 */
function oxyfitSupplierIdentity(PDO $db, string $instId, string $branchId = ''): array {
    $inst = [];
    $branch = [];
    try {
        $st = $db->prepare('SELECT * FROM institutions WHERE id = ? LIMIT 1');
        $st->execute([$instId]);
        $inst = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        if ($branchId !== '') {
            $bs = $db->prepare('SELECT * FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1');
            $bs->execute([$instId, $branchId, $branchId]);
            $branch = $bs->fetch(PDO::FETCH_ASSOC) ?: [];
        }
    } catch (Throwable $e) {}
    $isOperator = $instId === OXYFIT_OPERATOR_INSTITUTION;
    $tradeName = trim((string)($inst['name'] ?? '')) ?: 'OxyFit';
    $legalName = trim((string)($inst['legalName'] ?? ''));
    if ($legalName === '') $legalName = $isOperator ? OXYFIT_OPERATOR_LEGAL_NAME : $tradeName;
    $branchEntity = trim((string)($branch['legalEntityName'] ?? ''));
    // A branch run by a different legal entity carries its own name and footer, never the operator's.
    if ($branchEntity !== '' && strcasecmp($branchEntity, $legalName) !== 0) {
        $legalName = $branchEntity;
        $isOperator = false;
    }
    $orgGstin = strtoupper(trim((string)($inst['taxId'] ?? '')));
    if ($orgGstin !== '' && oxyfitGstinStateCode($orgGstin) === '') $orgGstin = '';
    $gstin = strtoupper(trim((string)($branch['gstin'] ?? ''))) ?: $orgGstin;
    if ($gstin === '' && $isOperator) $gstin = OXYFIT_OPERATOR_GSTIN;
    $stateCode = $gstin !== '' ? oxyfitGstinStateCode($gstin) : (string)($branch['gstStateCode'] ?? '');
    $tagline = $isOperator ? 'Trading as Oxyfit' : (strcasecmp($legalName, $tradeName) !== 0 ? 'Trading as ' . $tradeName : '');
    $splitLines = static fn($v) => array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)$v))));
    $address = trim((string)($branch['invoiceAddress'] ?? '')) !== ''
        ? $splitLines($branch['invoiceAddress'])
        : array_values(array_filter(array_map('trim', [
            (string)($branch['address'] ?? '') ?: (string)($inst['address'] ?? ''),
            implode(', ', array_filter([trim((string)($branch['city'] ?? '') ?: (string)($inst['city'] ?? '')), oxyfitGstStateLabel($stateCode) ?: trim((string)($branch['state'] ?? '') ?: (string)($inst['state'] ?? ''))])),
        ])));
    $registered = trim((string)($branch['registeredAddress'] ?? '')) !== '' ? $splitLines($branch['registeredAddress']) : $address;
    $email = trim((string)($branch['email'] ?? '')) ?: trim((string)($inst['email'] ?? ''));
    $fromLines = $isOperator && trim((string)($inst['legalName'] ?? '')) === '' && empty($branch['gstin'])
        ? [OXYFIT_OPERATOR_LEGAL_NAME, 'Trading as Oxyfit', 'enquiry@oxyfit.org']
        : array_values(array_filter(array_merge([$legalName, $tagline], $address, [$gstin !== '' ? 'GSTIN ' . $gstin : '', $email])));
    return [
        'isOperator' => $isOperator,
        'legalName' => $legalName,
        'tagline' => $tagline,
        'gstin' => $gstin,
        'stateCode' => $stateCode,
        'addressLines' => $address,
        'registeredAddressLines' => $registered,
        'email' => $email,
        'fromLines' => $fromLines,
        // null keeps the Brand Kit footer (the operator's registered office and CIN).
        'footerLines' => $isOperator ? null : array_values(array_filter([$legalName, 'Registered office: ' . implode(', ', $registered), implode('  |  ', array_filter([$gstin !== '' ? 'GSTIN ' . $gstin : '', $email]))])),
    ];
}

/**
 * Split GST into CGST+SGST (supply within the supplier's state) or IGST (inter-state).
 * Place of supply: the customer's GSTIN state when given, else the explicit state code,
 * else the supplier's state (services consumed at the branch).
 */
function oxyfitGstSplit(float $taxAmount, string $supplierState, string $customerGstin = '', string $placeOfSupply = ''): array {
    $pos = oxyfitGstinStateCode($customerGstin);
    if ($pos === '' && isset(OXYFIT_GST_STATES[$placeOfSupply])) $pos = $placeOfSupply;
    if ($pos === '') $pos = $supplierState;
    $taxAmount = round($taxAmount, 2);
    if ($taxAmount <= 0) {
        return ['taxType' => 'none', 'placeOfSupply' => $pos, 'cgstAmount' => 0.0, 'sgstAmount' => 0.0, 'igstAmount' => 0.0];
    }
    if ($supplierState !== '' && $pos !== '' && $pos !== $supplierState) {
        return ['taxType' => 'inter', 'placeOfSupply' => $pos, 'cgstAmount' => 0.0, 'sgstAmount' => 0.0, 'igstAmount' => $taxAmount];
    }
    $cgst = round($taxAmount / 2, 2);
    return ['taxType' => 'intra', 'placeOfSupply' => $pos, 'cgstAmount' => $cgst, 'sgstAmount' => round($taxAmount - $cgst, 2), 'igstAmount' => 0.0];
}

/** Template header/FROM data for an issued invoice; the issue-time snapshot wins over current settings. */
/** Supplier address details frozen onto an invoice when it is issued. */
function oxyfitSupplierAddressSnapshot(array $identity): string {
    return json_encode([
        'addressLines' => $identity['addressLines'], 'registeredAddressLines' => $identity['registeredAddressLines'] ?? $identity['addressLines'],
        'email' => $identity['email'], 'tagline' => $identity['tagline'], 'isOperator' => $identity['isOperator'],
    ], JSON_UNESCAPED_UNICODE);
}

function oxyfitInvoiceSupplierBlock(PDO $db, array $invoice): array {
    $id = oxyfitSupplierIdentity($db, (string)($invoice['institutionId'] ?? OXYFIT_OPERATOR_INSTITUTION), (string)($invoice['branchId'] ?? ''));
    $snap = !empty($invoice['supplierAddress']) ? json_decode((string)$invoice['supplierAddress'], true) : null;
    if (is_array($snap) && isset($snap['addressLines'])) {
        $id['addressLines'] = (array)$snap['addressLines'];
        $id['registeredAddressLines'] = (array)($snap['registeredAddressLines'] ?? $snap['addressLines']);
        $id['email'] = (string)($snap['email'] ?? '');
        $id['tagline'] = (string)($snap['tagline'] ?? '');
        $id['isOperator'] = !empty($snap['isOperator']);
        $id['footerLines'] = $id['isOperator'] ? null : [];
    }
    $name = trim((string)($invoice['supplierName'] ?? '')) ?: $id['legalName'];
    $gstin = array_key_exists('supplierGstin', $invoice) && !empty($invoice['supplierName']) ? (string)($invoice['supplierGstin'] ?? '') : $id['gstin'];
    $fromLines = ($name === OXYFIT_OPERATOR_LEGAL_NAME && $id['isOperator'] && $gstin === OXYFIT_OPERATOR_GSTIN)
        ? $id['fromLines']
        : array_values(array_filter(array_merge([$name, $id['tagline']], $id['addressLines'], [$gstin !== '' ? 'GSTIN ' . $gstin : '', $id['email']])));
    $footer = $id['footerLines'] === null ? null : array_values(array_filter([$name, 'Registered office: ' . implode(', ', $id['registeredAddressLines'] ?? $id['addressLines']), implode('  |  ', array_filter([$gstin !== '' ? 'GSTIN ' . $gstin : '', $id['email']]))]));
    return ['supplierName' => $name, 'supplierTagline' => $id['tagline'], 'supplierGstin' => $gstin, 'fromLines' => $fromLines, 'footerLines' => $footer];
}

/** Totals rows for the branded invoice template. */
function oxyfitGstTaxLines(array $invoice, float $taxRate): array {
    $fmtRate = static fn($r) => rtrim(rtrim(number_format($r, 2, '.', ''), '0'), '.') . '%';
    $type = (string)($invoice['taxType'] ?? '');
    if ($type === 'intra') {
        return [['CGST @ ' . $fmtRate($taxRate / 2), (float)$invoice['cgstAmount']], ['SGST @ ' . $fmtRate($taxRate / 2), (float)$invoice['sgstAmount']]];
    }
    if ($type === 'inter') {
        return [['IGST @ ' . $fmtRate($taxRate), (float)$invoice['igstAmount']]];
    }
    return [];
}

/** GSTIN and state fields for a branch; returns ['ok'=>bool, ...]. */
function oxyfitValidateBranchGst(PDO $db, string $instId, array $body, array $existing = []): array {
    $gstin = array_key_exists('gstin', $body) ? strtoupper(preg_replace('/\s+/', '', (string)$body['gstin'])) : strtoupper((string)($existing['gstin'] ?? ''));
    $state = array_key_exists('gstStateCode', $body) ? trim((string)$body['gstStateCode']) : (string)($existing['gstStateCode'] ?? '');
    if ($state !== '' && !isset(OXYFIT_GST_STATES[$state])) return ['ok' => false, 'error' => 'Choose a valid GST state.'];
    if ($gstin !== '') {
        if (!oxyfitGstinValid($gstin)) return ['ok' => false, 'error' => 'Branch GSTIN is not valid. Check the 15 characters and the final check digit.'];
        $fromGstin = substr($gstin, 0, 2);
        if ($state !== '' && $state !== $fromGstin) return ['ok' => false, 'error' => 'Branch GSTIN belongs to ' . OXYFIT_GST_STATES[$fromGstin] . ', not the selected state.'];
        $state = $fromGstin;
        $st = $db->prepare('SELECT taxId FROM institutions WHERE id = ?');
        $st->execute([$instId]);
        $orgGstin = strtoupper(trim((string)$st->fetchColumn()));
        if ($orgGstin === '' && $instId === OXYFIT_OPERATOR_INSTITUTION) $orgGstin = OXYFIT_OPERATOR_GSTIN;
        $entity = array_key_exists('legalEntityName', $body) ? trim((string)$body['legalEntityName']) : trim((string)($existing['legalEntityName'] ?? ''));
        $ln = $db->prepare('SELECT COALESCE(NULLIF(legalName, \'\'), name) FROM institutions WHERE id = ?');
        $ln->execute([$instId]);
        $separateEntity = $entity !== '' && strcasecmp($entity, trim((string)$ln->fetchColumn())) !== 0;
        if (!$separateEntity && oxyfitGstinStateCode($orgGstin) !== '' && substr($orgGstin, 2, 10) !== substr($gstin, 2, 10)) {
            return ['ok' => false, 'error' => 'Branch GSTIN must be registered to the same PAN as the organisation GSTIN, unless the branch is run by a separate legal entity.'];
        }
    }
    $legal = [];
    foreach (['legalEntityName' => 160, 'registeredAddress' => 500, 'invoiceAddress' => 500] as $k => $max) {
        $v = array_key_exists($k, $body) ? trim((string)$body[$k]) : trim((string)($existing[$k] ?? ''));
        if (mb_strlen($v) > $max) return ['ok' => false, 'error' => 'Branch ' . strtolower(preg_replace('/([A-Z])/', ' $1', $k)) . " must be {$max} characters or fewer."];
        $legal[$k] = $v !== '' ? $v : null;
    }
    if ($legal['legalEntityName'] !== null && $legal['registeredAddress'] === null) {
        return ['ok' => false, 'error' => 'Add the registered address for the branch legal entity.'];
    }
    return ['ok' => true, 'gstin' => $gstin !== '' ? $gstin : null, 'gstStateCode' => $state !== '' ? $state : null] + $legal;
}

function oxyfitValidateTaxInput(array $body): array {
    $enabled = filter_var($body['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $label = strtoupper(trim((string)($body['label'] ?? 'GST')));
    if ($label === '' || !preg_match('/^[A-Z][A-Z0-9 \/-]{0,19}$/', $label)) {
        return ['ok' => false, 'error' => 'Tax name must be 1–20 letters, e.g. GST or VAT.'];
    }
    $taxId = strtoupper(preg_replace('/\s+/', '', (string)($body['taxId'] ?? '')));
    $rateRaw = $body['rate'] ?? 0;
    if (!is_numeric($rateRaw)) return ['ok' => false, 'error' => 'Tax rate must be a number.'];
    $rate = round((float)$rateRaw, 2);
    if ($rate < 0 || $rate > 50) return ['ok' => false, 'error' => 'Tax rate must be between 0 and 50%.'];
    if ($enabled) {
        if ($taxId === '') return ['ok' => false, 'error' => 'Tax registration number is required to enable tax.'];
        if ($rate <= 0) return ['ok' => false, 'error' => 'Tax rate must be greater than 0 to enable tax.'];
    }
    if ($taxId !== '') {
        if ($label === 'GST' && !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $taxId)) {
            return ['ok' => false, 'error' => 'GSTIN must be 15 characters, e.g. 27ABCDE1234F1Z5.'];
        }
        if (!preg_match('/^[A-Z0-9\/-]{5,30}$/', $taxId)) {
            return ['ok' => false, 'error' => 'Tax registration number may only contain letters, digits, / and -.'];
        }
    }
    $legalName = mb_substr(trim(strip_tags((string)($body['legalName'] ?? ''))), 0, 150);
    return ['ok' => true, 'enabled' => $enabled ? 1 : 0, 'label' => $label, 'taxId' => $taxId, 'rate' => $rate, 'legalName' => $legalName];
}
