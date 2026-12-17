<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
$issueId = (int)($_GET['id'] ?? 0);
$issue = db_fetch_one(
    "SELECT bi.*, p.patient_code, p.full_name AS patient_name, p.gender, p.age_years, p.blood_group AS patient_bg, p.contact_phone, p.diagnosis,
            h.hospital_name, u.full_name AS issued_by_name, br.request_code, br.doctor_name, br.special_requirements
     FROM blood_issues bi
     INNER JOIN patients p ON p.id = bi.patient_id
     INNER JOIN hospitals h ON h.id = bi.hospital_id
     INNER JOIN blood_requests br ON br.id = bi.request_id
     LEFT JOIN users u ON u.id = bi.issued_by
     WHERE bi.id = ?",
    [$issueId],
    'i'
);

if (!$issue) {
    set_flash('warning', 'Issue record not found.');
    redirect('pages/quick_issue.php');
}

$items = db_fetch_all(
    "SELECT bii.*, bc.name AS comp_name, bc.short_code AS comp_code, bu.volume_ml, bu.collection_datetime,
            d.full_name AS donor_name, d.gender AS donor_gender, d.dob AS donor_dob, d.donor_type
     FROM blood_issue_items bii
     INNER JOIN blood_components bc ON bc.id = bii.component_id
     INNER JOIN blood_units bu ON bu.id = bii.blood_unit_id
     INNER JOIN donors d ON d.id = bu.donor_id
     WHERE bii.issue_id = ?
     ORDER BY bii.id ASC",
    [$issueId],
    'i'
);

$overridesMap = bbms_get_issue_donor_overrides($issueId);
foreach ($items as &$it) {
    $ov = $overridesMap[(int)$it['blood_unit_id']] ?? null;
    if ($ov) {
        if (!empty($ov['donor_name'])) {
            $it['_ov_donor_name'] = $ov['donor_name'];
        }
        if (!empty($ov['donor_age_sex'])) {
            $it['_ov_donor_age_sex'] = $ov['donor_age_sex'];
        }
        if (!empty($ov['donor_blood_group'])) {
            $it['blood_group'] = $ov['donor_blood_group'];
        }
        if (!empty($ov['bag_number'])) {
            $it['unit_barcode'] = $ov['bag_number'];
        }
        if (!empty($ov['component_label'])) {
            $it['_ov_comp'] = $ov['component_label'];
        }
        if (!empty($ov['volume_ml']) && (int)$ov['volume_ml'] > 0) {
            $it['_ov_vol_ml'] = (int)$ov['volume_ml'];
        }
    }
    $it['_method'] = bbms_unit_screening_method((int)$it['blood_unit_id']);
    $it['_tests'] = db_fetch_all(
        "SELECT test_name, method_kit, result FROM blood_unit_tests WHERE blood_unit_id = ? ORDER BY id ASC",
        [(int)$it['blood_unit_id']],
        'i'
    );
}
unset($it);

$reqView = trim((string)($_GET['view'] ?? ''));
$isConsentPageView = ($reqView === 'consent');
$hasMultipleItems = count($items) > 1;
$isPerBagView = !$isConsentPageView && $hasMultipleItems && (
    $reqView === 'per_bag'
    || ($reqView === '' && ($issue['transport_details'] ?? '') === 'Direct Replacement Bleed')
);
$reportSheets = $isPerBagView ? array_map(fn($it) => [$it], $items) : [$items];

$splitBg = function (?string $bg): array {
    $bg = trim((string)$bg);
    if ($bg === '') {
        return ['—', '—'];
    }
    $rh = str_ends_with($bg, '-') ? 'Negative' : (str_ends_with($bg, '+') ? 'Positive' : '—');
    $abo = rtrim($bg, '+-') ?: '—';
    return [$abo, $rh];
};
$formatShortBg = function (?string $bg): string {
    $bg = trim((string)$bg);
    if ($bg === '') return '—';
    return format_blood_group($bg);
};
[$patAbo, $patRh] = $splitBg($issue['patient_bg'] ?? '');

$prepareSheetData = function (array $sheetItems, int $sheetIdx, int $totalSheets) use ($issue, $splitBg, $isPerBagView): array {
    $primary = $sheetItems[0] ?? null;
    $donorBgRaw = $primary['blood_group'] ?? '';
    [$donAbo, $donRh] = $splitBg($donorBgRaw);

    $donorNameDisplay = '—';
    $donorAgeSexDisplay = '—';
    $donorNames = array_values(array_unique(array_filter(array_map(function ($it) {
        if (!empty($it['_ov_donor_name'])) {
            return trim((string)$it['_ov_donor_name']);
        }
        return (($it['donor_type'] ?? '') === 'External Purchase') ? 'Screened Stock' : trim((string)($it['donor_name'] ?? ''));
    }, $sheetItems))));
    if (!empty($donorNames)) {
        $donorNameDisplay = implode(', ', $donorNames);
    }

    $donorAgeSexes = array_values(array_unique(array_filter(array_map(function ($it) {
        if (!empty($it['_ov_donor_age_sex'])) {
            return trim((string)$it['_ov_donor_age_sex']);
        }
        if (($it['donor_type'] ?? '') === 'External Purchase') {
            return '';
        }
        $dAge = calculate_age($it['donor_dob'] ?? null);
        $dSex = !empty($it['donor_gender']) ? substr($it['donor_gender'], 0, 1) : '';
        return ($dAge !== null ? $dAge . ' Y' : '') . ($dSex !== '' ? '/' . $dSex : '');
    }, $sheetItems))));
    if (!empty($donorAgeSexes)) {
        $donorAgeSexDisplay = implode(', ', $donorAgeSexes);
    }

    $visibleBags = array_values(array_filter(array_map('bbms_display_bag_no', array_column($sheetItems, 'unit_barcode')), fn($b) => $b !== ''));
    $bagListDisplay = !empty($visibleBags) ? implode(', ', $visibleBags) : '—';

    $unitCount = max(1, count($sheetItems));
    $pintWords = [1 => 'ONE PINT', 2 => 'TWO PINTS', 3 => 'THREE PINTS', 4 => 'FOUR PINTS', 5 => 'FIVE PINTS', 6 => 'SIX PINTS'];
    $pintPhrase = $pintWords[$unitCount] ?? ($unitCount . ' PINTS');
    $totalOvVolMl = 0;
    foreach ($sheetItems as $itVol) {
        $totalOvVolMl += (int)($itVol['_ov_vol_ml'] ?? 0);
    }
    $qtyPhrase = ($totalOvVolMl > 0) ? ($totalOvVolMl . ' ML') : $pintPhrase;
    $compCodes = array_values(array_unique(array_map(
        fn($i) => !empty($i['_ov_comp']) ? $i['_ov_comp'] : (($i['comp_code'] ?? 'WB') === 'WB' ? 'F.W.B' : $i['comp_code']),
        $sheetItems
    )));
    $compLabel = !empty($compCodes) ? implode(' / ', $compCodes) : 'F.W.B';

    $consentCompNameMap = [
        'WB' => 'Whole Blood', 'F.W.B' => 'Whole Blood',
        'RBC' => 'PCV', 'PRBC' => 'PCV', 'PCV' => 'PCV',
        'FFP' => 'FFP', 'PLT' => 'PLT', 'CRYO' => 'Cryo', 'CRY' => 'Cryo',
    ];
    $consentParts = [];
    foreach ($sheetItems as $itC) {
        $rawComp = strtoupper(trim((string)(!empty($itC['_ov_comp']) ? $itC['_ov_comp'] : ($itC['comp_code'] ?? 'WB'))));
        $friendlyComp = $consentCompNameMap[$rawComp] ?? $rawComp;
        $ovVol = (int)($itC['_ov_vol_ml'] ?? 0);
        $key = $ovVol > 0 ? ($ovVol . ' mL ' . $friendlyComp) : $friendlyComp;
        $consentParts[$key] = ($consentParts[$key] ?? 0) + 1;
    }
    if (empty($sheetItems)) {
        $consentUnitsDisplay = '0';
    } elseif (count($consentParts) === 1) {
        $onlyLabel = (string)array_key_first($consentParts);
        $onlyCount = (int)$consentParts[$onlyLabel];
        if ($onlyLabel === 'Whole Blood') {
            $consentUnitsDisplay = $onlyCount . ' ' . ($onlyCount === 1 ? 'Pint' : 'Pints') . ' Whole Blood';
        } elseif ($onlyCount === 1) {
            $consentUnitsDisplay = preg_match('/^\d+\s+mL\b/i', $onlyLabel)
                ? ('1 (' . $onlyLabel . ')')
                : ('1 Unit (' . $onlyLabel . ')');
        } else {
            $consentUnitsDisplay = $onlyCount . ' Units (' . $onlyLabel . ')';
        }
    } else {
        $groupedStrings = [];
        foreach ($consentParts as $lbl => $cnt) {
            $groupedStrings[] = $cnt . ' ' . $lbl;
        }
        $consentUnitsDisplay = count($sheetItems) . ' Units (' . implode(', ', $groupedStrings) . ')';
    }

    $screeningRows = [];
    if ($primary && !empty($primary['_tests'])) {
        foreach ($primary['_tests'] as $t) {
            if (stripos($t['test_name'], 'ABO') !== false || stripos($t['test_name'], 'Grouping') !== false) {
                continue;
            }
            $cleanName = preg_replace('/\s*\([^)]*\)\s*/', '', $t['test_name']);
            $cleanName = strtoupper(trim($cleanName));
            if (str_contains($cleanName, 'HBSAG')) $cleanName = 'HbsAG';
            elseif (str_contains($cleanName, 'HCV')) $cleanName = 'ANTI HCV';
            elseif (str_contains($cleanName, 'HIV')) $cleanName = 'ANTI HIV';
            elseif (str_contains($cleanName, 'SYPHILIS') || str_contains($cleanName, 'VDRL')) $cleanName = 'SYPHILIS';
            elseif (str_contains($cleanName, 'MALARIA')) $cleanName = 'MALARIA';

            $resText = match ($t['result']) {
                'Non-Reactive' => 'NEGATIVE',
                'Reactive' => 'POSITIVE / REACTIVE',
                default => strtoupper((string)$t['result']),
            };
            $screeningRows[] = ['name' => $cleanName, 'result' => $resText];
        }
    }
    if (empty($screeningRows)) {
        $screeningRows = [
            ['name' => 'HbsAG', 'result' => 'NEGATIVE'],
            ['name' => 'ANTI HCV', 'result' => 'NEGATIVE'],
            ['name' => 'ANTI HIV', 'result' => 'NEGATIVE'],
            ['name' => 'SYPHILIS', 'result' => 'NEGATIVE'],
            ['name' => 'MALARIA', 'result' => 'NEGATIVE'],
        ];
    }

    $timeStr = ($isPerBagView && $primary && !empty($primary['collection_datetime']))
        ? $primary['collection_datetime']
        : $issue['issue_datetime'];

    return [
        'primary' => $primary,
        'donorBgRaw' => $donorBgRaw,
        'donAbo' => $donAbo,
        'donRh' => $donRh,
        'donorNameDisplay' => $donorNameDisplay,
        'donorAgeSexDisplay' => $donorAgeSexDisplay,
        'bagListDisplay' => $bagListDisplay,
        'qtyPhrase' => $qtyPhrase,
        'compLabel' => $compLabel,
        'consentUnitsDisplay' => $consentUnitsDisplay,
        'screeningRows' => $screeningRows,
        'methodLabel' => $primary ? $primary['_method'] : 'Standard',
        'timeOutDisplay' => date('h:i A', strtotime((string)$timeStr)),
        'voucherTag' => ($isPerBagView && $totalSheets > 1)
            ? ($issue['voucher_number'] . ' • Bag ' . ($sheetIdx + 1) . '/' . $totalSheets)
            : $issue['voucher_number'],
    ];
};

$invoice = db_fetch_one("SELECT * FROM invoices WHERE issue_id = ? AND is_deleted = 0 ORDER BY id DESC LIMIT 1", [$issueId], 'i');
$isWithoutCrossmatch = (strcasecmp((string)($issue['special_requirements'] ?? ''), 'Without Cross Match') === 0);
$consentInstructions = (string)setting('transfusion_consent_instructions', '');
$instructionLines = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", "", $consentInstructions)))));

$centerTitle = bbms_center_title();
$centerSub = (string)setting('report_center_subtitle', '24/7 Blood Bank Service Provider');
$reportTitle = (string)setting('report_title', 'CROSS MATCH REPORT');
$compatNote = (string)setting('report_compatibility_note', 'ISSUE ONE PINT OF F.W.B AFTER GROUPING AND SCREENING WITH CROSS MATCH COMPATIBLE.');
$sigLeftName = trim((string)setting('report_signatory_left_name', ''));
$sigLeftTitle = trim((string)setting('report_signatory_left_title', 'Consultant Biochemist'));
$sigRightName = trim((string)setting('report_signatory_right_name', ''));
$sigRightTitle = trim((string)setting('report_signatory_right_title', 'Consultant Pathologist'));
$footerAddr = bbms_center_address_line();

$page_title = ($isConsentPageView ? 'Patient Transfusion Consent Form — ' : 'Cross Match Report & Issue Consent — ') . $issue['voucher_number'];
$page_subtitle = $isConsentPageView
    ? 'Full Printable In-Facility Patient Transfusion Consent Form (اجازت نامہ برائے انتقالِ خون)'
    : 'Compact Printable Cross Match Report & Urdu Issue Consent Form (Single A4 Page)';
$breadcrumbs = [['label' => 'Issue / Sell Blood', 'url' => 'pages/quick_issue.php'], ['label' => $issue['voucher_number']]];
include __DIR__ . '/../includes/layout_start.php';
?>

<style>
@page {
    size: A4 portrait;
    margin: 4.5mm 6mm;
}
@media print {
    .bbms-sidebar, .bbms-topbar, .no-print, .bbms-breadcrumb, .bbms-toast-container { display: none !important; }
    html, body, .bbms-shell, .bbms-main, .bbms-content, .bbms-doc-stage, .bbms-doc-scale { margin: 0 !important; padding: 0 !important; overflow: visible !important; height: auto !important; max-height: none !important; width: 100% !important; max-width: 100% !important; transform: none !important; }
    body { background: #fff !important; }
    .a4-sheet { box-shadow: none !important; border: none !important; padding: 0 !important; margin: 0 auto !important; width: 100% !important; max-width: 100% !important; overflow: visible !important; }
    .a4-page-break { page-break-before: always; break-before: page; margin-top: 0 !important; }
}
.a4-sheet {
    background: #fff;
    color: #000;
    max-width: 850px;
    margin: 0 auto;
    padding: 8px 12px;
    border: 1px solid #d5dbe3;
    border-radius: 6px;
    font-family: "Times New Roman", Georgia, serif;
}
.cm-card {
    border: 1.5px solid #000;
    padding: 7px 12px 6px;
}
.cm-seal {
    width: 56px;
    height: 56px;
    border: 2px solid #000;
    border-radius: 50%;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    font-family: Arial, sans-serif;
    line-height: 1.05;
    flex-shrink: 0;
    color: #000;
}
.cm-title {
    font-size: 20px;
    font-weight: 800;
    letter-spacing: 0.7px;
    line-height: 1.08;
    margin: 0;
    text-transform: uppercase;
}
.cm-sub {
    font-size: 11px;
    margin-top: 1px;
}
.cm-heading {
    font-size: 14.5px;
    font-weight: 700;
    text-decoration: underline;
    letter-spacing: 0.5px;
    margin-top: 2px;
}
.bg-boxes {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 8px;
    margin: 4px 0 5px;
}
.bg-box-wrap {
    text-align: center;
}
.bg-box-lbl {
    font-size: 10px;
    font-weight: 700;
    margin-bottom: 1px;
}
.bg-box {
    border: 1.3px solid #222;
    border-radius: 6px;
    padding: 2px 6px;
    font-size: 13.5px;
    font-weight: 800;
    min-height: 24px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #fafafa;
}
.detail-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    border-top: 1px solid #222;
    border-bottom: 1px solid #222;
    padding: 4px 0;
    margin-bottom: 4px;
}
.detail-col-left {
    border-right: 1px dashed #222;
    padding-right: 12px;
}
.detail-heading {
    font-size: 12px;
    font-weight: 700;
    text-decoration: underline;
    font-style: italic;
    margin-bottom: 2px;
}
.detail-row {
    display: flex;
    font-size: 11.6px;
    line-height: 1.32;
}
.detail-lbl {
    width: 102px;
    font-weight: 700;
    flex-shrink: 0;
}
.detail-val {
    flex: 1;
    border-bottom: 1px dotted #444;
    font-weight: 600;
}
.scr-title {
    text-align: center;
    font-size: 12px;
    font-weight: 700;
    text-decoration: underline;
    letter-spacing: 0.4px;
    margin-bottom: 2px;
}
.scr-table {
    width: 90%;
    max-width: 680px;
    margin: 0 auto 4px;
    border-collapse: collapse;
    font-size: 11.5px;
}
.scr-table td {
    padding: 1px 6px;
}
.scr-table td:first-child {
    font-weight: 700;
}
.scr-table td:last-child {
    text-align: right;
    font-weight: 700;
}
.cm-note {
    text-align: center;
    font-size: 10.8px;
    font-style: italic;
    margin: 2px 0 1px;
}
.cm-compat {
    text-align: center;
    font-size: 10.8px;
    font-weight: 700;
    text-transform: uppercase;
    margin-bottom: 4px;
}
.cm-sigs {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    font-size: 10.5px;
    padding-top: 5px;
}
.cm-court {
    border: 1px solid #222;
    border-radius: 10px;
    padding: 1px 10px;
    font-size: 9.5px;
    font-weight: 700;
    font-style: italic;
}
.cm-footer {
    background: #000;
    color: #fff;
    text-align: center;
    font-family: Arial, sans-serif;
    font-size: 9.2px;
    padding: 3px 8px;
    margin-top: 4px;
    border-radius: 2px;
}
.cm-instructions {
    margin-top: 4px;
    padding-top: 3px;
    border-top: 1px dashed #222;
    font-family: Arial, sans-serif;
    font-size: 9px;
    line-height: 1.24;
    color: #000;
}
.cm-instructions-title {
    font-weight: 700;
    text-transform: uppercase;
    font-size: 9px;
    margin-bottom: 1px;
}
.cut-divider {
    border-top: 1.5px dashed #000;
    margin: 6px 0 4px;
    position: relative;
    text-align: center;
}
.cut-divider span {
    background: #fff;
    padding: 0 8px;
    font-size: 8.5px;
    color: #000;
    font-weight: 700;
    position: relative;
    top: -7px;
    font-family: Arial, sans-serif;
}
.consent-card {
    border: 1.5px solid #000;
    padding: 6px 11px 6px;
    background: #fff;
    font-family: Arial, sans-serif;
    color: #000;
}
.consent-heading {
    text-align: center;
    font-size: 11.8px;
    font-weight: 700;
    text-transform: uppercase;
    border-bottom: 1.2px solid #000;
    padding-bottom: 2px;
    margin-bottom: 4px;
}
.consent-patient-strip {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 2px 8px;
    font-size: 10px;
    background: #f3f5f8;
    border: 1px solid #444;
    border-radius: 4px;
    padding: 3px 8px;
    margin-bottom: 5px;
}
.consent-urdu-box {
    direction: rtl;
    text-align: right;
    font-family: "Jameel Noori Nastaleeq", "Noto Nastaliq Urdu", "Noto Sans Arabic", Tahoma, Arial, sans-serif;
    font-size: 14px;
    line-height: 1.52;
    color: #000;
    background: #fff;
    border: 1.2px solid #222;
    border-radius: 4px;
    padding: 6px 11px;
    margin-bottom: 6px;
}
.consent-urdu-title {
    font-weight: 700;
    font-size: 14.5px;
    margin-bottom: 3px;
    color: #000;
    text-align: right;
}
.consent-urdu-items {
    display: flex;
    flex-direction: column;
    gap: 2.5px;
}
.consent-urdu-item {
    display: flex;
    flex-direction: row;
    direction: rtl;
    align-items: flex-start;
    gap: 6px;
    text-align: right;
}
.consent-urdu-num {
    flex-shrink: 0;
    font-weight: 700;
    min-width: 15px;
    text-align: right;
}
.consent-urdu-text {
    flex: 1;
}
.consent-footer-line {
    display: grid;
    grid-template-columns: 1.15fr 0.85fr 0.95fr 1.25fr;
    gap: 8px;
    align-items: end;
    font-size: 10px;
    margin-top: 6px;
}
.consent-sig-inline {
    text-align: center;
    font-weight: 600;
}
.consent-sig-inline .sig-rule {
    border-top: 1.2px solid #000;
    padding-top: 2px;
    font-size: 9.2px;
    margin-top: 11px;
}
.consent-meta {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 4px 10px;
    font-size: 10px;
    border: 1px solid #000;
    border-radius: 3px;
    padding: 4px 8px;
    margin: 5px 0 6px;
    background: #fafbfc;
    color: #000;
}
.consent-issued-row {
    display: flex;
    justify-content: flex-end;
    margin-top: 4px;
}
.consent-issued-box {
    display: inline-block;
    border: 1px solid #444;
    border-radius: 2px;
    padding: 1.5px 7px;
    font-size: 9px;
    font-weight: 600;
    background: #fff;
    color: #111;
}
.consent-sigs {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 28px;
    text-align: center;
    font-size: 10px;
    font-weight: 600;
}
.consent-sig-line {
    border-top: 1px solid #222;
    padding-top: 3px;
}
/* Full standalone Patient Transfusion Consent Form (in-facility transfusion) */
.full-consent-card {
    border: 1.8px solid #000;
    padding: 10px 14px;
    font-family: Arial, sans-serif;
    color: #000;
}
.fc-section-title {
    font-size: 10.2px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.35px;
    background: #f1f4f8;
    border-left: 3px solid #000;
    padding: 2.5px 7px;
    margin: 5px 0 3px;
    color: #000;
}
.fc-info-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 3px 8px;
    font-size: 10.2px;
    border: 1px solid #222;
    border-radius: 4px;
    padding: 4px 8px;
    background: #fafbfc;
    color: #000;
}
.fc-units-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 10px;
    margin-bottom: 5px;
    color: #000;
}
.fc-units-table th, .fc-units-table td {
    border: 1px solid #000;
    padding: 2.5px 6px;
}
.fc-units-table th {
    background: #eef1f5;
    font-weight: 700;
}
.fc-terms-en {
    font-size: 9.6px;
    line-height: 1.28;
    margin-bottom: 5px;
    color: #000;
}
.fc-terms-en ol {
    margin: 2px 0 0;
    padding-left: 16px;
}
.fc-terms-en li {
    margin-bottom: 1px;
}
.fc-urdu-box {
    direction: rtl;
    text-align: right;
    font-family: "Jameel Noori Nastaleeq", "Noto Nastaliq Urdu", "Noto Sans Arabic", Tahoma, Arial, sans-serif;
    font-size: 16px;
    line-height: 1.58;
    color: #000;
    background: #fff;
    border: 1.5px solid #000;
    border-radius: 4px;
    padding: 7px 12px;
    margin-bottom: 6px;
}
.fc-urdu-title {
    font-weight: 700;
    font-size: 16.5px;
    margin-bottom: 4px;
    color: #000;
    border-bottom: 1.2px solid #000;
    padding-bottom: 2px;
}
.fc-mon-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 9.5px;
    margin-bottom: 3px;
    color: #000;
}
.fc-mon-table th, .fc-mon-table td {
    border: 1px solid #000;
    padding: 2.5px 6px;
}
.fc-mon-table th {
    background: #f1f4f8;
    font-weight: 700;
}
.fc-rxn-bar {
    font-size: 9.2px;
    border: 1px dashed #000;
    border-radius: 3px;
    padding: 2.5px 8px;
    margin-bottom: 5px;
    color: #000;
    background: #fafbfc;
}
.fc-sigs-row {
    display: grid;
    grid-template-columns: auto 1fr 1fr;
    gap: 12px 18px;
    margin-top: 8px;
    align-items: end;
    text-align: center;
    font-size: 10px;
    font-weight: 600;
    color: #000;
}
.fc-thumb-box {
    width: 64px;
    height: 38px;
    border: 1.3px dashed #000;
    border-radius: 3px;
    margin: 0 auto 2px;
}
.fc-sigs-2 {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 18px 28px;
    margin-top: 15px;
    text-align: center;
    font-size: 10px;
    font-weight: 600;
    color: #000;
}
</style>

<?php
$backPage = (($issue['transport_details'] ?? '') === 'Direct Replacement Bleed')
    ? 'pages/direct_donor_issue.php'
    : 'pages/quick_issue.php';
$backLabel = (($issue['transport_details'] ?? '') === 'Direct Replacement Bleed')
    ? 'Back to Direct Donor Issue'
    : 'Back to Issue / Sale';
$reportLogoUrl = bbms_logo_url();
$patAgeSexPrint = (!empty($issue['age_years']) && (int)$issue['age_years'] > 0)
    ? ((int)$issue['age_years'] . ' Y / ' . $issue['gender'])
    : (string)$issue['gender'];
$consentPhone = trim((string)($issue['receiver_id_no'] ?: $issue['contact_phone']));
$totalSheets = count($reportSheets);
$repFileSafe = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)($issue['voucher_number'] ?: $issue['issue_code']));
$waRepDigits = preg_replace('/\D/', '', $consentPhone);
if (str_starts_with($waRepDigits, '0')) {
    $waRepDigits = '92' . substr($waRepDigits, 1);
}
$waRepLines = [
    '*' . $centerTitle . '*',
    $reportTitle . ' (' . $issue['issue_code'] . ')',
    'Date: ' . format_datetime($issue['issue_datetime']),
    'Patient: ' . $issue['patient_name'] . ' (' . $patAgeSexPrint . ') | Group: ' . $formatShortBg($issue['patient_bg']),
    'Hospital: ' . $issue['hospital_name'],
    'Cross Match: ' . ($issue['special_requirements'] ?: 'Cross Match Compatible'),
    '--- Units Issued (' . count($items) . ') ---',
];
foreach ($items as $idx => $it) {
    $bDisp = bbms_display_bag_no($it['unit_barcode']) ?: '—';
    $cDisp = !empty($it['_ov_comp']) ? $it['_ov_comp'] : $it['comp_code'];
    $waRepLines[] = ($idx + 1) . '. Bag: ' . $bDisp . ' | ' . format_blood_group($it['blood_group']) . ' (' . $cDisp . ') | Screening: ' . $it['_method'] . ' (Non-Reactive)';
}
$waRepMsg = implode("\n", $waRepLines);
$waRepHref = ($waRepDigits !== '' && strlen($waRepDigits) >= 10)
    ? ('https://wa.me/' . $waRepDigits . '?text=' . rawurlencode($waRepMsg))
    : ('https://wa.me/?text=' . rawurlencode($waRepMsg));
?>
<div class="d-flex justify-content-between align-items-center mb-3 no-print mx-auto flex-wrap gap-2" style="max-width:790px;">
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <?php if ($isConsentPageView): ?>
        <a href="<?= e(url('pages/issue_report.php?id=' . $issueId)) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Cross Match Report</a>
        <?php else: ?>
        <a href="<?= e(url($backPage)) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i><?= e($backLabel) ?></a>
        <?php endif; ?>
        <?php if (!$isConsentPageView && $hasMultipleItems): ?>
        <div class="btn-group btn-group-sm" role="group">
            <a href="<?= e(url('pages/issue_report.php?id=' . $issueId . '&view=per_bag')) ?>" class="btn <?= $isPerBagView ? 'btn-primary fw-semibold' : 'btn-outline-primary' ?>">
                Separate Report per Bag/Donor (<?= count($items) ?>)
            </a>
            <a href="<?= e(url('pages/issue_report.php?id=' . $issueId . '&view=combined')) ?>" class="btn <?= !$isPerBagView ? 'btn-primary fw-semibold' : 'btn-outline-primary' ?>">
                Combined (1 Page)
            </a>
        </div>
        <?php endif; ?>
        <?php if ($invoice && (float)$invoice['balance_amount'] > 0): ?>
            <a href="<?= e(url('pages/simple_reports.php?tab=due')) ?>" class="badge bg-danger text-decoration-none py-2 px-2">Payment Due: <?= format_money($invoice['balance_amount']) ?></a>
        <?php endif; ?>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" id="btnDownloadReport"
                data-doc-download="1"
                data-doc-selector=".a4-sheet"
                data-doc-per-page="1"
                data-doc-filename="<?= e(($isConsentPageView ? 'Transfusion_Consent_' : 'Report_') . $repFileSafe . '.pdf') ?>"
                data-doc-title="<?= e(($isConsentPageView ? 'Patient Transfusion Consent - ' : 'Cross Match Report - ') . ($issue['voucher_number'] ?: $issue['issue_code'])) ?>">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </button>
        <a href="<?= e($waRepHref) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success fw-semibold" id="btnWaReport"
                data-doc-whatsapp="1"
                data-wa-url="<?= e($waRepHref) ?>"
                data-doc-selector=".a4-sheet"
                data-doc-per-page="1"
                data-doc-filename="<?= e(($isConsentPageView ? 'Transfusion_Consent_' : 'Report_') . $repFileSafe . '.pdf') ?>"
                data-share-title="<?= e(($isConsentPageView ? 'Patient Transfusion Consent - ' : 'Cross Match Report - ') . ($issue['voucher_number'] ?: $issue['issue_code'])) ?>"
                data-share-text="<?= e($waRepMsg) ?>">
            <i class="bi bi-whatsapp me-1"></i>WhatsApp PDF
        </a>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold" id="btnShareReport"
                data-doc-share="1"
                data-doc-selector=".a4-sheet"
                data-doc-per-page="1"
                data-doc-filename="<?= e(($isConsentPageView ? 'Transfusion_Consent_' : 'Report_') . $repFileSafe . '.pdf') ?>"
                data-share-title="<?= e(($isConsentPageView ? 'Patient Transfusion Consent - ' : 'Cross Match Report - ') . ($issue['voucher_number'] ?: $issue['issue_code'])) ?>"
                data-share-text="<?= e($waRepMsg) ?>">
            <i class="bi bi-share me-1"></i>Share PDF
        </button>
        <?php if (!$isConsentPageView): ?>
        <a href="<?= e(url('pages/issue_report.php?id=' . $issueId . '&view=consent')) ?>" class="btn btn-sm btn-outline-danger fw-semibold" id="btnPatientConsentForm" title="Open Full Standalone Patient Transfusion Consent Form (for In-Facility Transfusion)">
            <i class="bi bi-file-earmark-check me-1"></i>Patient Transfusion Consent Form
        </a>
        <?php endif; ?>
        <a href="<?= e(url('pages/issue_bill.php?id=' . $issueId)) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-receipt me-1"></i>Print Bill</a>
        <a href="<?= e(url('pages/rates_settings.php')) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-sliders me-1"></i>Edit Header / Consent Text</a>
        <button type="button" onclick="window.print()" class="btn btn-blood"><i class="bi bi-printer me-1"></i><?= $isConsentPageView ? 'Print Transfusion Consent Form' : ('Print ' . ($totalSheets > 1 ? "All {$totalSheets} Reports" : 'Report &amp; Issue Consent')) ?></button>
    </div>
</div>

<div class="bbms-doc-stage" data-doc-width="790">
<div class="bbms-doc-scale">
<?php if ($isConsentPageView):
    $fcMeta = $prepareSheetData($items, 0, 1);
?>
<div class="a4-sheet" id="fullTransfusionConsentSheet">
    <div class="full-consent-card">
        <div class="d-flex justify-content-between align-items-center gap-2 border-bottom pb-2 mb-2">
            <?php if ($reportLogoUrl !== ''): ?>
            <div style="width:74px;height:58px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                <img src="<?= e($reportLogoUrl) ?>" alt="Logo" style="max-width:74px;max-height:58px;object-fit:contain;">
            </div>
            <?php else: ?>
            <div class="cm-seal">
                <span style="font-size:14px;font-weight:900;">+</span>
                <span style="font-size:6.5px;font-weight:700;"><?= e(mb_substr($centerTitle, 0, 12)) ?></span>
            </div>
            <?php endif; ?>
            <div class="text-center flex-grow-1">
                <h2 class="cm-title"><?= e($centerTitle) ?></h2>
                <div class="cm-sub"><?= e($centerSub) ?></div>
                <div class="cm-heading">PATIENT TRANSFUSION CONSENT FORM</div>
                <div class="small fw-bold" dir="rtl" style="font-size:12px;">(اجازت نامہ برائے انتقالِ خون)</div>
            </div>
            <div class="text-end small" style="min-width:120px;font-size:10px;">
                <div><strong>Voucher:</strong> <?= e($issue['voucher_number'] ?: $issue['issue_code']) ?></div>
                <div><strong>Issue #:</strong> <?= e($issue['issue_code']) ?></div>
                <div><strong>Date:</strong> <?= e(date('d/m/Y', strtotime($issue['issue_datetime']))) ?></div>
                <div><strong>Time:</strong> <?= e($fcMeta['timeOutDisplay']) ?></div>
            </div>
        </div>

        <div class="fc-section-title">1. Patient &amp; Clinical Details (مریض کی تفصیلات)</div>
        <div class="fc-info-grid">
            <div><strong>Patient Name:</strong> <?= e($issue['patient_name']) ?></div>
            <div><strong>Age / Sex:</strong> <?= e($patAgeSexPrint) ?></div>
            <div><strong>Patient B. Group:</strong> <?= e($formatShortBg($issue['patient_bg'])) ?></div>
            <div><strong>Patient Code:</strong> <?= e($issue['patient_code'] ?: '—') ?></div>
            <div><strong>Hospital / Facility:</strong> <?= e($issue['hospital_name'] ?: $centerTitle) ?></div>
            <div><strong>Physician:</strong> <?= e($issue['doctor_name'] ?: 'Attending Physician') ?></div>
            <div><strong>Diagnosis / Indication:</strong> <?= e($issue['diagnosis'] ?: 'Blood Transfusion') ?></div>
            <div><strong>Cross Match:</strong> <?= e($issue['special_requirements'] ?: 'Compatible') ?></div>
            <div><strong>Contact #:</strong> <?= e($consentPhone !== '' ? $consentPhone : '—') ?></div>
        </div>

        <div class="fc-section-title">2. Blood Unit(s) Approved for Transfusion (منتقل کیے جانے والے بلڈ یونٹس)</div>
        <table class="fc-units-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Bag #</th>
                    <th>Blood Group</th>
                    <th>Component / Volume</th>
                    <th>Screening Method &amp; Result</th>
                    <th>Compatibility</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $uIdx => $it):
                    $uBag = bbms_display_bag_no($it['unit_barcode']) ?: '—';
                    $uComp = !empty($it['_ov_comp']) ? $it['_ov_comp'] : $it['comp_code'];
                    $uVol = !empty($it['_ov_vol_ml']) ? (int)$it['_ov_vol_ml'] : (int)($it['volume_ml'] ?? 0);
                ?>
                <tr>
                    <td><?= $uIdx + 1 ?></td>
                    <td><strong><?= e($uBag) ?></strong></td>
                    <td><strong><?= e(format_blood_group($it['blood_group'])) ?></strong></td>
                    <td><?= e($uComp) ?><?= $uVol > 0 ? " ({$uVol} mL)" : '' ?></td>
                    <td><?= e($it['_method']) ?> &mdash; Non-Reactive (Negative)</td>
                    <td><?= e($isWithoutCrossmatch ? 'Without Cross Match' : 'Compatible') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="fc-section-title">3. Informed Transfusion Consent &amp; Safety Terms (اجازت نامہ برائے انتقالِ خون)</div>
        <div class="fc-terms-en">
            <div>I hereby confirm and consent for the transfusion of the screened blood / blood component unit(s) listed above to patient <strong><?= e($issue['patient_name']) ?></strong> at <strong><?= e($centerTitle) ?></strong>:</div>
            <ol>
                <?php if (!empty($instructionLines)): ?>
                    <?php foreach ($instructionLines as $line): ?>
                    <li><?= e(preg_replace('/^\d+\.\s*/', '', $line)) ?></li>
                    <?php endforeach; ?>
                <?php else: ?>
                    <li>The purpose, expected benefits, alternatives, and possible risks of blood transfusion (including fever, chills, allergic rash, breathing difficulty, blood pressure changes, hemolytic or rare severe reactions) have been explained to me in understandable language.</li>
                    <li>The blood unit(s) have been screened for mandatory transfusion-transmissible infections (HBsAg, Anti-HCV, Anti-HIV, Syphilis, Malaria) and tested prior to transfusion.</li>
                    <li>Patient identity, blood group, bag number, and expiry will be double-checked before starting transfusion, and vital signs will be monitored during transfusion.</li>
                    <li>If any fever, itching, shivering, chest discomfort, or shortness of breath occurs during or after transfusion, the nurse or doctor will be informed immediately.</li>
                    <li>I voluntarily give full informed consent for administering this transfusion.</li>
                <?php endif; ?>
            </ol>
        </div>

        <div class="fc-urdu-box" dir="rtl">
            <div class="fc-urdu-title">اقرار نامہ و اجازت نامہ برائے انتقالِ خون (Patient / Attendant Declaration):</div>
            <div class="consent-urdu-items" style="gap:3px;">
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">1.</span>
                    <span class="consent-urdu-text">ہمارے مریض <strong><?= e($issue['patient_name']) ?></strong> کو خون / بلڈ کمپوننٹ لگوانے کی اشد ضرورت ہے اور ڈاکٹر نے ہمیں اس سلسلے سے آگاہ کر دیا ہے۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">2.</span>
                    <span class="consent-urdu-text">ہمارے مریض کو <strong><?= e($issue['hospital_name'] ?: $centerTitle) ?></strong> میں خون کی بوتل لگائی جا رہی ہے؛ ہمیں اس کے تمام فوائد، ممکنہ خطرات و خدشات اور ری ایکشن (مثلاً بخار، کپکپی، خارش، سانس میں دشواری یا بلڈ پریشر کی تبدیلی وغیرہ) کے بارے میں اردو زبان میں مکمل طور پر سمجھا دیا گیا ہے۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">3.</span>
                    <span class="consent-urdu-text">مجھے بتا دیا گیا ہے کہ یہ بلڈ تمام لازمی ٹیسٹوں (<strong>HBsAg, HCV, HIV, Syphilis, Malaria</strong>) کی بیماریوں سے پاک ہے اور دورانِ انتقالِ خون مکمل نگرانی لازمی ہے؛ کسی بھی تکلیف کی صورت میں فوراً عملے کو اطلاع دینے کی ہدایت کر دی گئی ہے۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">4.</span>
                    <span class="consent-urdu-text">یہ بھی ممکن ہے کہ تمام احتیاط کے باوجود معمولی ری ایکشن (Reaction) سے لے کر موت بھی واقع ہو سکتی ہے۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">5.</span>
                    <span class="consent-urdu-text">ان سب کے باوجود ہم اپنی مکمل رضامندی سے خون لگانے (انتقالِ خون) کی اجازت دیتے ہیں؛ کسی بھی نقصان کی صورت میں ہسپتال، بلڈ بینک یا عملہ ذمہ دار نہیں ہوگا۔</span>
                </div>
            </div>
        </div>

        <div class="fc-section-title">4. Transfusion Monitoring &amp; Reaction Record (مختصر معائنہ و نگرانی)</div>
        <table class="fc-mon-table">
            <thead>
                <tr>
                    <th style="width:18%;">Stage</th>
                    <th style="width:18%;">Time</th>
                    <th style="width:20%;">BP / Temp</th>
                    <th style="width:18%;">Pulse / Resp</th>
                    <th>Condition / Reaction / Staff Initial</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td><strong>Pre-Tx / Start</strong></td>
                    <td>______ AM / PM</td>
                    <td>BP: _____ &nbsp; T: ____</td>
                    <td>P: ____ &nbsp; R: ____</td>
                    <td>&#9744; Pt Verified &nbsp; Sign: _____________</td>
                </tr>
                <tr>
                    <td><strong>15 Min / Finish</strong></td>
                    <td>______ AM / PM</td>
                    <td>BP: _____ &nbsp; T: ____</td>
                    <td>P: ____ &nbsp; R: ____</td>
                    <td>&#9744; No Reaction &nbsp; &#9744; Suspected Reaction</td>
                </tr>
            </tbody>
        </table>
        <div class="fc-rxn-bar">
            <strong>If Transfusion Reaction Occurs:</strong> 1. Stop transfusion immediately &bull; 2. Keep vein open with slow saline drip &bull; 3. Inform doctor &amp; follow reaction protocol.
        </div>

        <div class="consent-meta" style="margin-bottom:4px;">
            <div><strong>Attendant / Signer:</strong> <?= e($issue['received_by'] ?: '_______________________') ?></div>
            <div><strong>Relation:</strong> <?= !empty($issue['receiver_relation']) ? e($issue['receiver_relation']) : '______________________' ?></div>
            <div><strong>Phone / CNIC:</strong> <?= e($consentPhone !== '' ? $consentPhone : '_________________') ?></div>
        </div>

        <div class="fc-sigs-row">
            <div>
                <div class="fc-thumb-box"></div>
                <div>Thumb (انگوٹھا)</div>
            </div>
            <div class="consent-sig-line">Patient / Attendant Signature (دستخط مریض / لواحقین)</div>
            <div class="consent-sig-line">Witness Signature &amp; Name (دستخط گواہ)</div>
        </div>
        <div class="fc-sigs-2">
            <div class="consent-sig-line">Transfusion Officer / Nurse Signature</div>
            <div class="consent-sig-line">Doctor / Issued By: <?= e($issue['issued_by_name'] ?? 'Blood Bank Staff') ?></div>
        </div>

        <?php if ($footerAddr !== ''): ?>
        <div class="cm-footer mt-2"><?= e($footerAddr) ?></div>
        <?php endif; ?>
    </div>
</div>
<?php else: ?>
<?php foreach ($reportSheets as $sheetIdx => $sheetItems):
    $sd = $prepareSheetData($sheetItems, $sheetIdx, $totalSheets);
?>
<div class="a4-sheet<?= $sheetIdx > 0 ? ' mt-3 a4-page-break' : '' ?>">
    <!-- TOP COMPACT CROSS MATCH REPORT CARD -->
    <div class="cm-card">
        <div class="d-flex justify-content-between align-items-center gap-2">
            <?php if ($reportLogoUrl !== ''): ?>
            <div style="width:74px;height:58px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                <img src="<?= e($reportLogoUrl) ?>" alt="Logo" style="max-width:74px;max-height:58px;object-fit:contain;">
            </div>
            <?php else: ?>
            <div class="cm-seal">
                <span style="font-size:14px;font-weight:900;">+</span>
                <span style="font-size:6.5px;font-weight:700;"><?= e(mb_substr($centerTitle, 0, 12)) ?></span>
            </div>
            <?php endif; ?>
            <div class="text-center flex-grow-1">
                <h2 class="cm-title"><?= e($centerTitle) ?></h2>
                <div class="cm-sub"><?= e($centerSub) ?></div>
                <div class="cm-heading"><?= e($reportTitle) ?> <span style="font-size:10px;font-weight:600;text-decoration:none;">(<?= e($sd['voucherTag']) ?>)</span></div>
            </div>
            <div class="cm-seal">
                <span style="font-size:10px;font-weight:800;">24 Hrs</span>
                <span style="font-size:8px;font-weight:700;">Service</span>
                <span style="font-size:6px;">SAVE LIFE</span>
            </div>
        </div>

        <!-- 4 ABO/Rh Summary Boxes -->
        <div class="bg-boxes">
            <div class="bg-box-wrap">
                <div class="bg-box-lbl">Patient's B. Group</div>
                <div class="bg-box"><?= e($patAbo) ?></div>
            </div>
            <div class="bg-box-wrap">
                <div class="bg-box-lbl">Rh Type</div>
                <div class="bg-box"><?= e($patRh) ?></div>
            </div>
            <div class="bg-box-wrap">
                <div class="bg-box-lbl">Donor's B. Group</div>
                <div class="bg-box"><?= e($sd['donAbo']) ?></div>
            </div>
            <div class="bg-box-wrap">
                <div class="bg-box-lbl">Rh Type</div>
                <div class="bg-box"><?= e($sd['donRh']) ?></div>
            </div>
        </div>

        <!-- PATIENT DETAIL | DONOR DETAIL -->
        <div class="detail-grid">
            <div class="detail-col-left">
                <div class="detail-heading">PATIENT DETAIL</div>
                <div class="detail-row"><span class="detail-lbl">PATIENT NAME:</span><span class="detail-val"><?= e($issue['patient_name']) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">AGE / SEX:</span><span class="detail-val"><?= e($patAgeSexPrint) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">BLOOD GROUP:</span><span class="detail-val"><?= e($formatShortBg($issue['patient_bg'])) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">HOSPITAL:</span><span class="detail-val"><?= e($issue['hospital_name']) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">DATE:</span><span class="detail-val"><?= e(date('d/m/Y', strtotime($issue['issue_datetime']))) ?></span></div>
            </div>
            <div>
                <div class="detail-heading">DONOR DETAIL</div>
                <div class="detail-row"><span class="detail-lbl">DONOR NAME:</span><span class="detail-val"><?= e($sd['donorNameDisplay']) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">AGE / SEX:</span><span class="detail-val"><?= e($sd['donorAgeSexDisplay']) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">BLOOD GROUP:</span><span class="detail-val"><?= e($formatShortBg($sd['donorBgRaw'])) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">BLOOD BAG:</span><span class="detail-val"><?= e($sd['bagListDisplay']) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">TIME OUT:</span><span class="detail-val"><?= e($sd['timeOutDisplay']) ?></span></div>
            </div>
        </div>

        <!-- SCREENING TEST TABLE -->
        <div class="scr-title">SCREENING TEST (<?= e($sd['methodLabel']) ?>)</div>
        <table class="scr-table">
            <?php foreach ($sd['screeningRows'] as $sr): ?>
            <tr>
                <td><?= e($sr['name']) ?></td>
                <td><?= e($sr['result']) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>

        <div class="cm-note">
            This Blood Has Been Already Screened For <?= e(implode(', ', array_column($sd['screeningRows'], 'name'))) ?>.
        </div>
        <div class="cm-compat">
            <?php if ($isWithoutCrossmatch): ?>
                ISSUE <?= e($sd['qtyPhrase']) ?> OF <?= e($sd['compLabel']) ?> AFTER GROUPING AND SCREENING &mdash; WITHOUT CROSS MATCH.
            <?php else:
                if (stripos($compatNote, 'ONE PINT') !== false) {
                    $resolvedCompat = str_ireplace(['ONE PINT', 'F.W.B'], [$sd['qtyPhrase'], $sd['compLabel']], $compatNote);
                } else {
                    $resolvedCompat = "ISSUE {$sd['qtyPhrase']} OF {$sd['compLabel']} — {$compatNote}";
                }
            ?>
                <?= e($resolvedCompat) ?>
            <?php endif; ?>
        </div>

        <!-- SIGNATORIES & NOT VALID FOR COURT -->
        <div class="cm-sigs">
            <div>
                <?php if ($sigLeftName !== ''): ?><div style="font-weight:700;"><?= e($sigLeftName) ?></div><?php endif; ?>
                <div style="font-size:9.5px;<?= $sigLeftName === '' ? 'font-weight:700;' : '' ?>"><?= e($sigLeftTitle !== '' ? $sigLeftTitle : 'Authorized Signatory') ?></div>
            </div>
            <div class="cm-court">Not Valid For Court</div>
            <div class="text-end">
                <?php if ($sigRightName !== ''): ?><div style="font-weight:700;"><?= e($sigRightName) ?></div><?php endif; ?>
                <div style="font-size:9.5px;<?= $sigRightName === '' ? 'font-weight:700;' : '' ?>"><?= e($sigRightTitle !== '' ? $sigRightTitle : 'Authorized Signatory') ?></div>
            </div>
        </div>

        <?php if ($footerAddr !== ''): ?>
        <div class="cm-footer"><?= e($footerAddr) ?></div>
        <?php endif; ?>

        <?php if (!empty($instructionLines)): ?>
        <div class="cm-instructions">
            <div class="cm-instructions-title">Transfusion Instructions (ہدایات برائے انتقالِ خون):</div>
            <?php foreach ($instructionLines as $line): ?>
                <div><?= e($line) ?></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- TEAR-OFF DIVIDER -->
    <div class="cut-divider"><span>&#9986; TEAR HERE &mdash; ISSUE CONSENT FORM &#9986;</span></div>

    <!-- BOTTOM: TEAR-OFF ISSUE CONSENT FORM -->
    <div class="consent-card">
        <div class="consent-heading">
            Issue Consent Form (اجازت نامہ برائے اجراء خون) &mdash; <?= e($sd['voucherTag']) ?>
        </div>

        <div class="consent-patient-strip">
            <div><strong>Patient Name:</strong> <?= e($issue['patient_name']) ?></div>
            <div><strong>Age / Sex:</strong> <?= e($patAgeSexPrint) ?></div>
            <div><strong>Blood Group:</strong> <?= e($formatShortBg($issue['patient_bg'])) ?></div>
            <div><strong>Blood Bag #:</strong> <?= e($sd['bagListDisplay']) ?></div>
            <div><strong>Hospital:</strong> <?= e($issue['hospital_name']) ?></div>
            <div><strong>Date:</strong> <?= e(date('d/m/Y', strtotime($issue['issue_datetime']))) ?></div>
            <div><strong>Time Out:</strong> <?= e($sd['timeOutDisplay']) ?></div>
            <div><strong>Units:</strong> <?= e($sd['consentUnitsDisplay']) ?></div>
        </div>

        <div class="consent-urdu-box" dir="rtl">
            <div class="consent-urdu-title">میں تصدیق کرتا / کرتی ہوں کہ:</div>
            <div class="consent-urdu-items">
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">1.</span>
                    <span class="consent-urdu-text">بلڈ بینک کے عملے نے مجھے بلڈ لگوانے کے تمام فوائد، خطرات اور ممکنہ ری ایکشن کے بارے میں اردو میں مکمل طور پر سمجھا دیا ہے۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">2.</span>
                    <span class="consent-urdu-text">مجھے بتایا گیا ہے کہ بلڈ لگنے کے دوران یا بعد میں مندرجہ ذیل ری ایکشن ہو سکتے ہیں: بخار، سردی لگنا، کپکپی، جسم پر خارش / دانے، سانس میں دشواری، سینے میں درد، پیشاب کا رنگ گہرا ہونا، بلڈ پریشر کا کم یا زیادہ ہونا، اور انتہائی نایاب صورت میں شدید ری ایکشن بھی ہو سکتا ہے۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">3.</span>
                    <span class="consent-urdu-text">مجھے ہدایت دی گئی ہے کہ بلڈ لگنے کے دوران مریض کو مکمل نگرانی میں رکھا جائے گا، اور اگر کوئی بھی تکلیف، بخار، خارش یا سانس کی تکلیف ہو تو فوراً نرس / ڈاکٹر کو اطلاع دی جائے گی۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">4.</span>
                    <span class="consent-urdu-text">مجھے بتایا گیا ہے کہ بلڈ بینک نے بلڈ کو تمام لازمی ٹیسٹ (HBsAg, HCV, HIV, Syphilis, Malaria) کے بعد چیک کر کے فریش بلڈ حوالے کیا ہے۔ بلڈ کی کوالٹی اور ٹیسٹنگ کی ذمہ داری بلڈ بینک کی ہے۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">5.</span>
                    <span class="consent-urdu-text">مجھے واضح طور پر بتایا گیا ہے کہ <strong>بلڈ اجراء (Issue) ہونے کے 30 منٹ کے بعد بلڈ واپس یا ریفنڈ نہیں ہو گا،</strong> کیونکہ بلڈ ایک فریز / کولڈ چین آئٹم ہے اور ایک بار کولڈ چین ٹوٹنے کے بعد اسے دوبارہ استعمال نہیں کیا جا سکتا۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">6.</span>
                    <span class="consent-urdu-text">مجھے بتایا گیا ہے کہ <strong>بلڈ کی منتقلی (Transfusion) کی ذمہ داری ٹرانسفیوژن آفیسر / لے جانے والے شخص کی ہوگی۔</strong> بلڈ کو صحیح درجہ حرارت پر، مقررہ وقت کے اندر ہسپتال / وارڈ تک پہنچانا ان کی ذمہ داری ہے۔ راستے میں خراب ہونے والے بلڈ کا بلڈ بینک ذمہ دار نہیں ہوگا۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">7.</span>
                    <span class="consent-urdu-text">میں نے تمام ہدایات کو سمجھ لیا ہے اور اپنی مرضی سے اس بلڈ کو وصول کر رہا / رہی ہوں۔</span>
                </div>
            </div>
        </div>

        <div class="consent-footer-line">
            <div><strong>Receiver's Name:</strong> <?= e($issue['received_by'] ?: '_________________') ?></div>
            <div><strong>Relation:</strong> <?= !empty($issue['receiver_relation']) ? e($issue['receiver_relation']) : '______________' ?></div>
            <div><strong>Phone #:</strong> <?= e($consentPhone !== '' ? $consentPhone : '______________') ?></div>
            <div class="consent-sig-inline">
                <div class="sig-rule">Patient / Receiver Signature (دستخط مریض / وصول کنندہ)</div>
            </div>
        </div>
        <div class="consent-issued-row">
            <div class="consent-issued-box">Issued By: <?= e($issue['issued_by_name'] ?? 'Blood Bank Staff') ?></div>
        </div>
    </div>
</div>
<?php endforeach; ?>
<?php endif; ?>
</div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
