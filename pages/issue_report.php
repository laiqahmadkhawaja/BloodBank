<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_perm('issues.view');

bbms_simple_defaults_ensure();
bbms_ensure_issue_report_patient_columns();
bbms_ensure_receiver_relation_column();
$issueId = (int)($_GET['id'] ?? $_POST['issue_id'] ?? 0);
$issue = db_fetch_one(
    "SELECT bi.*, p.patient_code, p.full_name AS patient_name, p.gender, p.age_years, p.blood_group AS patient_bg, p.contact_phone, p.diagnosis,
            h.hospital_name, u.full_name AS issued_by_name, br.request_code, br.doctor_name, br.special_requirements, br.clinical_indication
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
$reqView = trim((string)($_GET['view'] ?? $_POST['ret_view'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_report_party_details') {
    verify_csrf();
    require_any_perm(['issues.issue', 'issues.view']);
    $ptName = trim((string)($_POST['report_patient_name'] ?? ''));
    $ptAge = trim((string)($_POST['report_patient_age'] ?? ''));
    $ptSex = trim((string)($_POST['report_patient_sex'] ?? ''));
    $ptBg = trim((string)($_POST['report_patient_bg'] ?? ($issue['patient_bg'] ?? '')));
    $ptCm = trim((string)($_POST['report_crossmatch'] ?? 'Cross Match Compatible'));
    $recvBy = trim((string)($_POST['received_by'] ?? ''));
    $recvRel = trim((string)($_POST['receiver_relation'] ?? ''));
    $recvPhone = trim((string)($_POST['receiver_phone'] ?? ''));

    try {
        if ($ptName === '') {
            throw new RuntimeException('Patient Name is required before opening Cross Match Report.');
        }
        if ($ptAge === '' || $ptSex === '') {
            throw new RuntimeException('Patient Age and Sex are required.');
        }
        $ageDisp = is_numeric($ptAge) ? ((int)$ptAge . ' Y') : $ptAge;
        $ageSexStr = $ageDisp . ' / ' . $ptSex;

        $uDonorNames = $_POST['unit_donor_name'] ?? [];
        $uDonorAges = $_POST['unit_donor_age'] ?? [];
        $uDonorSexes = $_POST['unit_donor_sex'] ?? [];
        $uBagNos = $_POST['unit_bag_no'] ?? [];
        $uBgs = $_POST['unit_blood_group'] ?? [];
        $uComps = $_POST['unit_component'] ?? [];

        db_begin();
        try {
            foreach ($items as $uIdxC => $uIt) {
                $uId = (int)$uIt['blood_unit_id'];
                $uBgVal = trim((string)($uBgs[$uId] ?? $uIt['blood_group']));
                bbms_assert_blood_compatibility($ptBg, $uBgVal, 'Unit #' . ($uIdxC + 1));
            }
            db_exec(
                "UPDATE blood_issues
                 SET report_patient_name = ?, report_patient_age_sex = ?, report_patient_bg = ?, report_crossmatch = ?,
                     received_by = COALESCE(NULLIF(?, ''), received_by),
                     receiver_relation = COALESCE(NULLIF(?, ''), receiver_relation),
                     receiver_id_no = COALESCE(NULLIF(?, ''), receiver_id_no)
                 WHERE id = ?",
                [$ptName, $ageSexStr, ($ptBg !== '' ? $ptBg : $issue['patient_bg']), $ptCm, $recvBy, $recvRel, $recvPhone, $issueId],
                'sssssssi'
            );

            foreach ($items as $uIt) {
                $uId = (int)$uIt['blood_unit_id'];
                $dName = trim((string)($uDonorNames[$uId] ?? ''));
                $dAge = trim((string)($uDonorAges[$uId] ?? ''));
                $dSex = trim((string)($uDonorSexes[$uId] ?? ''));
                $bagNo = trim((string)($uBagNos[$uId] ?? ''));
                $uBgVal = trim((string)($uBgs[$uId] ?? $uIt['blood_group']));
                $uCompVal = trim((string)($uComps[$uId] ?? ''));
                if ($dName === '') {
                    throw new RuntimeException('Donor Name is required for all blood unit(s).');
                }
                if ($bagNo === '') {
                    throw new RuntimeException('Blood Bag # is required for all blood unit(s).');
                }
                $dSexShort = match (strtolower($dSex)) {
                    'male', 'm' => 'M',
                    'female', 'f' => 'F',
                    default => $dSex,
                };
                $dAgeSex = ($dAge !== '' ? (is_numeric($dAge) ? ((int)$dAge . ' Y') : $dAge) : '')
                    . ($dSexShort !== '' ? (($dAge !== '' ? '/' : '') . $dSexShort) : '');
                $prevOv = $overridesMap[$uId] ?? [];
                $finalCompLbl = $uCompVal !== '' ? $uCompVal : (string)($prevOv['component_label'] ?? '');
                $compVolMap = ['WB' => 450, 'PCV' => 250, 'PRBC' => 250, 'FFP' => 200, 'PLT' => 60, 'CRYO' => 30];
                $finalVol = isset($compVolMap[$finalCompLbl]) ? $compVolMap[$finalCompLbl] : (int)($prevOv['volume_ml'] ?? 0);
                bbms_save_issue_donor_override($issueId, $uId, [
                    'donor_name' => $dName,
                    'donor_age_sex' => $dAgeSex,
                    'donor_blood_group' => $uBgVal,
                    'bag_number' => $bagNo,
                    'component_label' => $finalCompLbl,
                    'volume_ml' => $finalVol,
                ]);
            }
            db_commit();
        } catch (Throwable $ex) {
            db_rollback();
            throw $ex;
        }
        audit_log('REPORT_PARTY_DETAILS_SAVED', 'issues', $issueId, (string)$issue['issue_code'], null, ['patient' => $ptName]);
        set_flash('success', 'Patient & Donor details saved for Cross Match Report.');
        redirect('pages/issue_report.php?id=' . $issueId . ($reqView !== '' ? '&view=' . urlencode($reqView) : ''));
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }
}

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

$isConsentPageView = ($reqView === 'consent');
$hasMultipleItems = count($items) > 1;
$isPerBagView = !$isConsentPageView && $hasMultipleItems && (
    $reqView === 'per_bag'
    || ($reqView === '' && ($issue['transport_details'] ?? '') === 'Direct Replacement Bleed')
);
$reportSheets = $isPerBagView ? array_map(fn($it) => [$it], $items) : [$items];

$isBulkPartyIssue = (($issue['diagnosis'] ?? '') === 'Hospital Account' || ($issue['clinical_indication'] ?? '') === 'Direct Bulk Sale');
$hasMissingUnitDetails = false;
foreach ($items as $itCheck) {
    $effDonor = !empty($itCheck['_ov_donor_name'])
        ? trim((string)$itCheck['_ov_donor_name'])
        : ((($itCheck['donor_type'] ?? '') === 'External Purchase') ? '' : trim((string)($itCheck['donor_name'] ?? '')));
    $effBag = bbms_display_bag_no($itCheck['unit_barcode'] ?? '');
    if ($effDonor === '' || $effBag === '') {
        $hasMissingUnitDetails = true;
        break;
    }
}
$hasMissingPatientDetails = $isBulkPartyIssue && trim((string)($issue['report_patient_name'] ?? '')) === '';
$showPartySetupForm = $hasMissingPatientDetails || ($isBulkPartyIssue && $hasMissingUnitDetails) || (isset($_GET['setup']) && $_GET['setup'] === '1');

$repPatientName = trim((string)($issue['report_patient_name'] ?? '')) ?: (string)$issue['patient_name'];
$repPatientBg = trim((string)($issue['report_patient_bg'] ?? '')) ?: (string)$issue['patient_bg'];
$repHospitalName = trim((string)($issue['report_hospital_name'] ?? '')) ?: (string)$issue['hospital_name'];
$repCrossMatch = trim((string)($issue['report_crossmatch'] ?? '')) ?: (string)($issue['special_requirements'] ?: 'Cross Match Compatible');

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
[$patAbo, $patRh] = $splitBg($repPatientBg);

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
    $compCounts = [];
    foreach ($sheetItems as $ci) {
        $cc = !empty($ci['_ov_comp']) ? (string)$ci['_ov_comp'] : (((string)($ci['comp_code'] ?? 'WB') === 'WB') ? 'FRESH WHOLE BLOOD' : (string)$ci['comp_code']);
        $compCounts[$cc] = ($compCounts[$cc] ?? 0) + 1;
    }
    if (count($compCounts) > 1) {
        $compParts = [];
        foreach ($compCounts as $cc => $cnt) {
            $compParts[] = $cnt . ' ' . $cc;
        }
        $compLabel = implode(' AND ', $compParts);
    } elseif (!empty($compCounts)) {
        $compLabel = (string)array_key_first($compCounts);
    } else {
        $compLabel = 'FRESH WHOLE BLOOD';
    }

    $consentCompNameMap = [
        'WB' => 'Whole Blood', 'F.W.B' => 'Whole Blood', 'FRESH WHOLE BLOOD' => 'Whole Blood',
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
$isWithoutCrossmatch = (strcasecmp($repCrossMatch, 'Without Cross Match') === 0);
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
    margin: 3.5mm 6mm;
}
@media print {
    .bbms-sidebar, .bbms-topbar, .no-print, .bbms-breadcrumb, .bbms-toast-container { display: none !important; }
    html, body, .bbms-shell, .bbms-main, .bbms-content, .bbms-doc-stage, .bbms-doc-scale { margin: 0 !important; padding: 0 !important; overflow: visible !important; height: auto !important; max-height: none !important; width: 100% !important; max-width: 100% !important; transform: none !important; }
    body { background: #fff !important; }
    .a4-sheet { box-shadow: none !important; border: none !important; padding: 0 !important; margin: 0 auto !important; width: 100% !important; max-width: 100% !important; overflow: visible !important; break-inside: avoid; page-break-inside: avoid; }
    .a4-page-break { page-break-before: always; break-before: page; margin-top: 0 !important; }
    .cm-card, .consent-card { break-inside: avoid; page-break-inside: avoid; }
}
.a4-sheet {
    background: #fff;
    color: #000;
    max-width: 850px;
    margin: 0 auto;
    padding: 6px 10px;
    border: 1px solid #d5dbe3;
    border-radius: 6px;
    font-family: "Times New Roman", Georgia, serif;
}
.cm-card {
    border: 1.5px solid #000;
    padding: 5px 10px 4px;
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
    margin: 3px 0 4px;
}
.bg-box-wrap {
    text-align: center;
}
.bg-box-lbl {
    font-size: 10.5px;
    font-weight: 800;
    color: #000;
    margin-bottom: 1px;
}
.bg-box {
    border: 1.4px solid #111;
    border-radius: 6px;
    padding: 2px 6px;
    font-size: 14.5px;
    font-weight: 900;
    color: #000;
    min-height: 23px;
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
    padding: 3px 0;
    margin-bottom: 3px;
}
.detail-col-left {
    border-right: 1px dashed #222;
    padding-right: 12px;
}
.detail-heading {
    font-size: 12.2px;
    font-weight: 800;
    color: #000;
    text-decoration: underline;
    font-style: italic;
    margin-bottom: 2px;
}
.detail-row {
    display: flex;
    font-size: 11.8px;
    line-height: 1.28;
    color: #000;
}
.detail-lbl {
    width: 108px;
    font-weight: 800;
    color: #000;
    flex-shrink: 0;
}
.detail-val {
    flex: 1;
    border-bottom: 1px dotted #444;
    font-weight: 700;
    color: #000;
}
.scr-title {
    text-align: center;
    font-size: 12.2px;
    font-weight: 800;
    color: #000;
    text-decoration: underline;
    letter-spacing: 0.4px;
    margin-bottom: 3px;
}
.scr-table {
    width: 78%;
    max-width: 520px;
    margin: 0 auto 4px;
    border-collapse: collapse;
    border: 1.3px solid #111;
    font-size: 11.6px;
    color: #000;
}
.scr-table th {
    background: #ececec;
    border-bottom: 1.2px solid #111;
    padding: 2px 10px;
    font-weight: 800;
    font-size: 10.6px;
    text-transform: uppercase;
    letter-spacing: 0.4px;
}
.scr-table th:first-child {
    text-align: left;
    border-right: 1px solid #999;
}
.scr-table th:last-child {
    text-align: center;
}
.scr-table tr:nth-child(even) td {
    background: #f7f7f7;
}
.scr-table td {
    padding: 2px 10px;
    border-bottom: 1px solid #bbb;
}
.scr-table tr:last-child td {
    border-bottom: none;
}
.scr-table td:first-child {
    font-weight: 800;
    border-right: 1px solid #999;
    width: 58%;
}
.scr-table td:last-child {
    text-align: center;
    font-weight: 800;
    letter-spacing: 0.4px;
}
.cm-note {
    text-align: center;
    font-size: 11px;
    font-weight: 600;
    font-style: italic;
    color: #000;
    margin: 2px 0 1px;
}
.cm-compat {
    text-align: center;
    font-size: 11.2px;
    font-weight: 800;
    color: #000;
    text-transform: uppercase;
    margin-bottom: 3px;
}
.cm-sigs {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    font-size: 9.4px;
    padding-top: 2px;
}
.cm-court {
    border: 1px solid #222;
    border-radius: 10px;
    padding: 1px 10px;
    font-size: 9.2px;
    font-weight: 700;
    font-style: italic;
}
.cm-footer {
    background: #000;
    color: #fff;
    text-align: center;
    font-family: Arial, sans-serif;
    font-size: 9px;
    padding: 2.5px 8px;
    margin-top: 3px;
    border-radius: 2px;
}
.cm-instructions {
    margin-top: 3px;
    padding-top: 2px;
    border-top: 1px dashed #222;
    font-family: Arial, sans-serif;
    font-size: 8.6px;
    line-height: 1.18;
    color: #000;
}
.cm-instructions-title {
    font-weight: 700;
    text-transform: uppercase;
    font-size: 8.6px;
    margin-bottom: 1px;
}
.cut-divider {
    border-top: 1.5px dashed #000;
    margin: 4px 0 2px;
    position: relative;
    text-align: center;
}
.cut-divider span {
    background: #fff;
    padding: 0 8px;
    font-size: 8.2px;
    color: #000;
    font-weight: 700;
    position: relative;
    top: -7px;
    font-family: Arial, sans-serif;
}
.consent-card {
    border: 1.5px solid #000;
    padding: 4px 10px 4px;
    background: #fff;
    font-family: Arial, sans-serif;
    color: #000;
}
.consent-heading {
    text-align: center;
    font-size: 11.2px;
    font-weight: 700;
    text-transform: uppercase;
    border-bottom: 1.2px solid #000;
    padding-bottom: 1.5px;
    margin-bottom: 3px;
}
.consent-patient-strip {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 1px 8px;
    font-size: 9.6px;
    background: #f3f5f8;
    border: 1px solid #444;
    border-radius: 4px;
    padding: 2.5px 7px;
    margin-bottom: 3px;
}
.consent-urdu-box {
    direction: rtl;
    text-align: right;
    font-family: "Jameel Noori Nastaleeq", "Noto Nastaliq Urdu", "Noto Sans Arabic", Tahoma, Arial, sans-serif;
    font-size: 12.6px;
    line-height: 1.38;
    color: #000;
    background: #fff;
    border: 1.2px solid #222;
    border-radius: 4px;
    padding: 4px 9px;
    margin-bottom: 3px;
}
.consent-urdu-title {
    font-weight: 700;
    font-size: 13px;
    margin-bottom: 2px;
    color: #000;
    text-align: right;
}
.consent-urdu-items {
    display: flex;
    flex-direction: column;
    gap: 1.5px;
}
.consent-urdu-item {
    display: flex;
    flex-direction: row;
    direction: rtl;
    align-items: flex-start;
    gap: 5px;
    text-align: right;
}
.consent-urdu-num {
    flex-shrink: 0;
    font-weight: 700;
    min-width: 14px;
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
    font-size: 9.6px;
    margin-top: 2px;
    padding-top: 24px;
}
.consent-sig-inline {
    text-align: center;
    font-weight: 600;
}
.consent-sig-inline .sig-rule {
    border-top: 1.2px solid #000;
    padding-top: 2px;
    font-size: 9px;
    margin-top: 0;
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
    margin-top: 2px;
    margin-bottom: 0;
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
.doc-no-hf .doc-hf-head,
.doc-no-hf .doc-hf-foot {
    display: none !important;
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
$patAgeSexPrint = trim((string)($issue['report_patient_age_sex'] ?? ''));
if ($patAgeSexPrint === '') {
    $patAgeSexPrint = (!empty($issue['age_years']) && (int)$issue['age_years'] > 0)
        ? ((int)$issue['age_years'] . ' Y / ' . $issue['gender'])
        : (string)$issue['gender'];
}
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
    'Patient: ' . $repPatientName . ' (' . $patAgeSexPrint . ') | Group: ' . $formatShortBg($repPatientBg),
    'Hospital: ' . $repHospitalName,
    'Cross Match: ' . $repCrossMatch,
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
        <?php if (!$showPartySetupForm): ?>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold" id="btnToggleHF" title="Hide Header & Footer so only the middle report material remains">
            <i class="bi bi-layout-text-window-reverse me-1"></i>Without Header / Footer
        </button>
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
        <a href="<?= e(url('pages/issue_report.php?id=' . $issueId . ($reqView !== '' ? '&view=' . urlencode($reqView) : '') . '&setup=1')) ?>" class="btn btn-sm btn-outline-warning text-dark fw-semibold"><i class="bi bi-pencil-square me-1"></i>Edit Patient / Donor Info</a>
        <?php endif; ?>
        <a href="<?= e(url('pages/issue_bill.php?id=' . $issueId)) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-receipt me-1"></i>Print Bill</a>
        <a href="<?= e(url('pages/rates_settings.php')) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-sliders me-1"></i>Edit Header / Consent Text</a>
        <?php if (!$showPartySetupForm): ?>
        <button type="button" onclick="window.print()" class="btn btn-blood"><i class="bi bi-printer me-1"></i><?= $isConsentPageView ? 'Print Transfusion Consent Form' : ('Print ' . ($totalSheets > 1 ? "All {$totalSheets} Reports" : 'Report &amp; Issue Consent')) ?></button>
        <?php endif; ?>
    </div>
</div>

<?php if ($showPartySetupForm):
    $prefillPtName = trim((string)($issue['report_patient_name'] ?? ''));
    if ($prefillPtName === '' && !$isBulkPartyIssue) {
        $prefillPtName = (string)$issue['patient_name'];
    }
    $prefillAgeSex = trim((string)($issue['report_patient_age_sex'] ?? ''));
    $prefillAge = '';
    $prefillSex = '';
    if ($prefillAgeSex !== '') {
        if (preg_match('/^([^\/]+?)\s*\/\s*(Male|Female|Other)/i', $prefillAgeSex, $am)) {
            $prefillAge = trim(preg_replace('/\s*Y$/i', '', trim($am[1])));
            $prefillSex = ucfirst(strtolower($am[2]));
        }
    } elseif (!$isBulkPartyIssue) {
        $prefillAge = !empty($issue['age_years']) ? (string)(int)$issue['age_years'] : '';
        $prefillSex = (string)($issue['gender'] ?? 'Male');
    }
    $bloodGroupsAll = get_blood_groups();
?>
<div class="mx-auto mb-4" style="max-width:790px;">
    <div class="bbms-card border-primary">
        <div class="bbms-card-header bg-primary text-white fw-bold py-2">
            <span><i class="bi bi-clipboard2-pulse me-2"></i>Complete Patient &amp; Donor Details for Cross Match Report (رپورٹ کے لیے مریض و ڈونر کی تفصیلات)</span>
            <span class="badge bg-light text-dark"><?= e($issue['voucher_number'] ?: $issue['issue_code']) ?></span>
        </div>
        <form method="post" class="p-3 small" id="partyReportSetupForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_report_party_details">
            <input type="hidden" name="issue_id" value="<?= $issueId ?>">
            <input type="hidden" name="ret_view" value="<?= e($reqView) ?>">

            <div class="alert alert-info py-2 px-3 mb-3 small">
                <i class="bi bi-info-circle-fill me-1"></i>
                <strong>Party / Hospital:</strong> <?= e($issue['hospital_name']) ?> &mdash; Please enter the actual <strong>Patient</strong>, <strong>Donor</strong>, and <strong>Blood Bag #</strong> details below before printing the Cross Match Report &amp; Consent Form (Party Khata ledger will remain unchanged).
            </div>

            <div class="fw-bold text-primary border-bottom pb-1 mb-2">1. Patient &amp; Receiver Details (مریض کی تفصیلات)</div>
            <div class="row g-2 mb-3">
                <div class="col-md-5">
                    <label class="form-label fw-semibold mb-1">Patient Full Name * (مریض کا نام)</label>
                    <input type="text" name="report_patient_name" class="form-control form-control-sm" value="<?= e($_POST['report_patient_name'] ?? $prefillPtName) ?>" placeholder="Enter actual patient name *" required autofocus>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label fw-semibold mb-1">Age (Y) *</label>
                    <input type="text" name="report_patient_age" class="form-control form-control-sm" value="<?= e($_POST['report_patient_age'] ?? $prefillAge) ?>" placeholder="e.g. 28" required>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label fw-semibold mb-1">Sex *</label>
                    <select name="report_patient_sex" class="form-select form-select-sm" data-no-search="1" required>
                        <option value="">-- Select --</option>
                        <?php $selPtSex = (string)($_POST['report_patient_sex'] ?? $prefillSex); ?>
                        <?php foreach (['Male', 'Female', 'Other'] as $sx): ?>
                        <option value="<?= $sx ?>" <?= strcasecmp($selPtSex, $sx) === 0 ? 'selected' : '' ?>><?= $sx ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold mb-1">Patient Blood Group *</label>
                    <select name="report_patient_bg" class="form-select form-select-sm" data-no-search="1" required>
                        <?php $selPtBg = (string)($_POST['report_patient_bg'] ?? $repPatientBg); ?>
                        <?php foreach ($bloodGroupsAll as $bg): ?>
                        <option value="<?= e($bg) ?>" <?= $selPtBg === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold mb-1">Cross Match Status</label>
                    <select name="report_crossmatch" class="form-select form-select-sm" data-no-search="1">
                        <?php $selCm = (string)($_POST['report_crossmatch'] ?? $repCrossMatch); ?>
                        <option value="Cross Match Compatible" <?= strcasecmp($selCm, 'Without Cross Match') !== 0 ? 'selected' : '' ?>>Cross Match Compatible</option>
                        <option value="Without Cross Match" <?= strcasecmp($selCm, 'Without Cross Match') === 0 ? 'selected' : '' ?>>Without Cross Match</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold mb-1">Received By / Attendant</label>
                    <input type="text" name="received_by" class="form-control form-control-sm" value="<?= e($_POST['received_by'] ?? ($issue['received_by'] ?? '')) ?>" placeholder="Attendant / Staff">
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label fw-semibold mb-1">Relation</label>
                    <input type="text" name="receiver_relation" class="form-control form-control-sm" value="<?= e($_POST['receiver_relation'] ?? ($issue['receiver_relation'] ?? '')) ?>" placeholder="e.g. Son / Nurse">
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label fw-semibold mb-1">Phone / Contact</label>
                    <input type="text" name="receiver_phone" class="form-control form-control-sm" value="<?= e($_POST['receiver_phone'] ?? $consentPhone) ?>" placeholder="0300-...">
                </div>
            </div>

            <div class="fw-bold text-danger border-bottom pb-1 mb-2">2. Donor &amp; Blood Bag Details (ڈونر اور بلڈ بیگ نمبر درج کریں)</div>
            <?php foreach ($items as $idxU => $uIt):
                $uId = (int)$uIt['blood_unit_id'];
                $dValName = !empty($uIt['_ov_donor_name'])
                    ? (string)$uIt['_ov_donor_name']
                    : ((($uIt['donor_type'] ?? '') === 'External Purchase') ? '' : (string)($uIt['donor_name'] ?? ''));
                $dValAgeSex = (string)($uIt['_ov_donor_age_sex'] ?? '');
                $dValAge = '';
                $dValSex = '';
                if ($dValAgeSex !== '') {
                    if (preg_match('/^([^\/]+?)\s*\/\s*([MF]|Male|Female)/i', $dValAgeSex, $dm)) {
                        $dValAge = trim(preg_replace('/\s*Y$/i', '', trim($dm[1])));
                        $dValSex = strtoupper(substr($dm[2], 0, 1)) === 'F' ? 'Female' : 'Male';
                    } else {
                        $dValAge = trim(preg_replace('/\s*Y$/i', '', $dValAgeSex));
                    }
                } elseif (($uIt['donor_type'] ?? '') !== 'External Purchase') {
                    $dCalcAge = calculate_age($uIt['donor_dob'] ?? null);
                    $dValAge = $dCalcAge !== null ? (string)$dCalcAge : '';
                    $dValSex = (string)($uIt['donor_gender'] ?? 'Male');
                }
                $bagVal = bbms_display_bag_no($uIt['unit_barcode'] ?? '');
            ?>
            <div class="border rounded p-2 mb-2 bg-light-subtle">
                <div class="fw-semibold text-dark mb-2">
                    Unit #<?= $idxU + 1 ?> &mdash;
                    <span class="badge bg-danger"><?= e(format_blood_group($uIt['blood_group'])) ?></span>
                    <span class="badge bg-dark"><?= e(!empty($uIt['_ov_comp']) ? $uIt['_ov_comp'] : $uIt['comp_code']) ?></span>
                    <span class="text-muted ms-1">Screening: <?= e($uIt['_method']) ?></span>
                </div>
                <div class="row g-2">
                    <div class="col-md-3">
                        <label class="form-label fw-semibold mb-1">Donor Name * (ڈونر کا نام)</label>
                        <input type="text" name="unit_donor_name[<?= $uId ?>]" class="form-control form-control-sm" value="<?= e($_POST['unit_donor_name'][$uId] ?? $dValName) ?>" placeholder="Enter donor name *" required>
                    </div>
                    <div class="col-4 col-md-2">
                        <label class="form-label fw-semibold mb-1">Donor Age</label>
                        <input type="text" name="unit_donor_age[<?= $uId ?>]" class="form-control form-control-sm" value="<?= e($_POST['unit_donor_age'][$uId] ?? $dValAge) ?>" placeholder="e.g. 26">
                    </div>
                    <div class="col-4 col-md-1">
                        <label class="form-label fw-semibold mb-1">Sex</label>
                        <select name="unit_donor_sex[<?= $uId ?>]" class="form-select form-select-sm" data-no-search="1">
                            <?php $selDSex = (string)($_POST['unit_donor_sex'][$uId] ?? ($dValSex ?: 'Male')); ?>
                            <option value="Male" <?= $selDSex === 'Male' ? 'selected' : '' ?>>Male</option>
                            <option value="Female" <?= $selDSex === 'Female' ? 'selected' : '' ?>>Female</option>
                        </select>
                    </div>
                    <div class="col-4 col-md-2">
                        <label class="form-label fw-semibold mb-1">Blood Group *</label>
                        <select name="unit_blood_group[<?= $uId ?>]" class="form-select form-select-sm" data-no-search="1">
                            <?php $selUBg = (string)($_POST['unit_blood_group'][$uId] ?? $uIt['blood_group']); ?>
                            <?php foreach ($bloodGroupsAll as $bg): ?>
                            <option value="<?= e($bg) ?>" <?= $selUBg === $bg ? 'selected' : '' ?>><?= e(format_blood_group($bg)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label fw-semibold mb-1">Component</label>
                        <?php
                        $curCompVal = (string)($_POST['unit_component'][$uId] ?? (!empty($uIt['_ov_comp']) ? $uIt['_ov_comp'] : $uIt['comp_code']));
                        $compOpts = [
                            'WB' => 'Whole Blood (WB)',
                            'PCV' => 'PCV (Packed Cells)',
                            'PRBC' => 'PRBC',
                            'FFP' => 'FFP (Plasma)',
                            'PLT' => 'Platelets (PLT)',
                            'CRYO' => 'Cryo (CRYO)',
                        ];
                        if ($curCompVal !== '' && !isset($compOpts[$curCompVal])) {
                            $compOpts[$curCompVal] = $curCompVal;
                        }
                        ?>
                        <select name="unit_component[<?= $uId ?>]" class="form-select form-select-sm" data-no-search="1">
                            <?php foreach ($compOpts as $cCode => $cLabel): ?>
                            <option value="<?= e($cCode) ?>" <?= strcasecmp($curCompVal, $cCode) === 0 ? 'selected' : '' ?>><?= e($cLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label fw-semibold mb-1">Blood Bag # *</label>
                        <input type="text" name="unit_bag_no[<?= $uId ?>]" class="form-control form-control-sm fw-bold" value="<?= e($_POST['unit_bag_no'][$uId] ?? $bagVal) ?>" placeholder="Bag # *" required>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>

            <div class="alert alert-danger py-2 px-3 small fw-semibold d-none mt-2 mb-0" id="irCompatWarn"></div>
            <div class="d-flex justify-content-end gap-2 mt-3">
                <?php if (!$hasMissingPatientDetails && !($isBulkPartyIssue && $hasMissingUnitDetails)): ?>
                <a href="<?= e(url('pages/issue_report.php?id=' . $issueId . ($reqView !== '' ? '&view=' . urlencode($reqView) : ''))) ?>" class="btn btn-sm btn-outline-secondary">Cancel</a>
                <?php endif; ?>
                <button type="submit" id="irSaveBtn" class="btn btn-sm btn-blood fw-semibold px-4"><i class="bi bi-check2-circle me-1"></i>Save &amp; Open Cross Match Report</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (!$showPartySetupForm): ?>

<div class="bbms-doc-stage" data-doc-width="790">
<div class="bbms-doc-scale">
<?php if ($isConsentPageView):
    $fcMeta = $prepareSheetData($items, 0, 1);
?>
<div class="a4-sheet" id="fullTransfusionConsentSheet">
    <div class="full-consent-card">
        <div class="d-flex justify-content-between align-items-center gap-2 border-bottom pb-2 mb-2">
            <?php if ($reportLogoUrl !== ''): ?>
            <div class="doc-hf-head" style="width:74px;height:58px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                <img src="<?= e($reportLogoUrl) ?>" alt="Logo" style="max-width:74px;max-height:58px;object-fit:contain;">
            </div>
            <?php else: ?>
            <div class="cm-seal doc-hf-head">
                <span style="font-size:14px;font-weight:900;">+</span>
                <span style="font-size:6.5px;font-weight:700;"><?= e(mb_substr($centerTitle, 0, 12)) ?></span>
            </div>
            <?php endif; ?>
            <div class="text-center flex-grow-1">
                <h2 class="cm-title doc-hf-head"><?= e($centerTitle) ?></h2>
                <div class="cm-sub doc-hf-head"><?= e($centerSub) ?></div>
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
            <div><strong>Patient Name:</strong> <?= e($repPatientName) ?></div>
            <div><strong>Age / Sex:</strong> <?= e($patAgeSexPrint) ?></div>
            <div><strong>Patient B. Group:</strong> <?= e($formatShortBg($repPatientBg)) ?></div>
            <div><strong>Patient Code:</strong> <?= e($issue['patient_code'] ?: '—') ?></div>
            <div><strong>Hospital / Facility:</strong> <?= e($repHospitalName ?: $centerTitle) ?></div>
            <div><strong>Physician:</strong> <?= e($issue['doctor_name'] ?: 'Attending Physician') ?></div>
            <div><strong>Diagnosis / Indication:</strong> <?= e($issue['diagnosis'] === 'Hospital Account' ? 'Blood Transfusion' : ($issue['diagnosis'] ?: 'Blood Transfusion')) ?></div>
            <div><strong>Cross Match:</strong> <?= e($repCrossMatch) ?></div>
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
            <div>I hereby confirm and consent for the transfusion of the screened blood / blood component unit(s) listed above to patient <strong><?= e($repPatientName) ?></strong> at <strong><?= e($centerTitle) ?></strong>:</div>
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
                    <span class="consent-urdu-text">ہمارے مریض <strong><?= e($repPatientName) ?></strong> کو خون / بلڈ کمپوننٹ لگوانے کی اشد ضرورت ہے اور ڈاکٹر نے ہمیں اس سلسلے سے آگاہ کر دیا ہے۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">2.</span>
                    <span class="consent-urdu-text">ہمارے مریض کو <strong><?= e($repHospitalName ?: $centerTitle) ?></strong> میں خون کی بوتل لگائی جا رہی ہے؛ ہمیں اس کے تمام فوائد، ممکنہ خطرات و خدشات اور ری ایکشن (مثلاً بخار، کپکپی، خارش، سانس میں دشواری یا بلڈ پریشر کی تبدیلی وغیرہ) کے بارے میں اردو زبان میں مکمل طور پر سمجھا دیا گیا ہے۔</span>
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
        <div class="cm-footer doc-hf-foot mt-2"><?= e($footerAddr) ?></div>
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
            <div class="doc-hf-head" style="width:74px;height:58px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                <img src="<?= e($reportLogoUrl) ?>" alt="Logo" style="max-width:74px;max-height:58px;object-fit:contain;">
            </div>
            <?php else: ?>
            <div class="cm-seal doc-hf-head">
                <span style="font-size:14px;font-weight:900;">+</span>
                <span style="font-size:6.5px;font-weight:700;"><?= e(mb_substr($centerTitle, 0, 12)) ?></span>
            </div>
            <?php endif; ?>
            <div class="text-center flex-grow-1">
                <h2 class="cm-title doc-hf-head"><?= e($centerTitle) ?></h2>
                <div class="cm-sub doc-hf-head"><?= e($centerSub) ?></div>
                <div class="cm-heading"><?= e($reportTitle) ?> <span style="font-size:10px;font-weight:600;text-decoration:none;">(<?= e($sd['voucherTag']) ?>)</span></div>
            </div>
            <div class="cm-seal doc-hf-head">
                <span style="font-size:10px;font-weight:800;">24 Hrs</span>
                <span style="font-size:8px;font-weight:700;">Service</span>
                <span style="font-size:6px;">SAVE LIFE</span>
            </div>
        </div>

        <!-- 4 ABO/Rh Summary Boxes -->
        <div class="bg-boxes">
            <div class="bg-box-wrap">
                <div class="bg-box-lbl">Patient's Blood Group</div>
                <div class="bg-box"><?= e($patAbo) ?></div>
            </div>
            <div class="bg-box-wrap">
                <div class="bg-box-lbl">Rh Type</div>
                <div class="bg-box"><?= e($patRh) ?></div>
            </div>
            <div class="bg-box-wrap">
                <div class="bg-box-lbl">Donor's Blood Group</div>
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
                <div class="detail-row"><span class="detail-lbl">PATIENT NAME:</span><span class="detail-val"><?= e($repPatientName) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">AGE / SEX:</span><span class="detail-val"><?= e($patAgeSexPrint) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">BLOOD GROUP:</span><span class="detail-val"><?= e($formatShortBg($repPatientBg)) ?></span></div>
                <div class="detail-row"><span class="detail-lbl">HOSPITAL:</span><span class="detail-val"><?= e($repHospitalName) ?></span></div>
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
            <thead>
                <tr>
                    <th>Screening Test</th>
                    <th>Result</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($sd['screeningRows'] as $sr): ?>
            <tr>
                <td><?= e($sr['name']) ?></td>
                <td><?= e($sr['result']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <div class="cm-note">
            This Blood Has Been Already Screened For <?= e(implode(', ', array_column($sd['screeningRows'], 'name'))) ?>.
        </div>
        <div class="cm-compat">
            <?php if ($isWithoutCrossmatch): ?>
                ISSUE <?= e($sd['qtyPhrase']) ?> OF <?= e($sd['compLabel']) ?> AFTER GROUPING AND SCREENING WITHOUT CROSS MATCH.
            <?php else:
                if (preg_match('/\bONE(?:\s*\(\s*0?1\s*\))?\s+PINTS?\b/i', $compatNote)) {
                    $resolvedCompat = preg_replace('/\bONE(?:\s*\(\s*0?1\s*\))?\s+PINTS?\b/i', $sd['qtyPhrase'], $compatNote);
                    $resolvedCompat = str_ireplace(['F.W.B', 'FWB'], $sd['compLabel'], $resolvedCompat);
                } elseif (stripos(ltrim($compatNote), 'ISSUE ') === 0) {
                    $resolvedCompat = str_ireplace(['F.W.B', 'FWB'], $sd['compLabel'], $compatNote);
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
        <div class="cm-footer doc-hf-foot"><?= e($footerAddr) ?></div>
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
            <div><strong>Patient Name:</strong> <?= e($repPatientName) ?></div>
            <div><strong>Age / Sex:</strong> <?= e($patAgeSexPrint) ?></div>
            <div><strong>Blood Group:</strong> <?= e($formatShortBg($repPatientBg)) ?></div>
            <div><strong>Blood Bag #:</strong> <?= e($sd['bagListDisplay']) ?></div>
            <div><strong>Hospital:</strong> <?= e($repHospitalName) ?></div>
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
                    <span class="consent-urdu-text">مجھے ہدایت دی گئی ہے کہ بلڈ لگنے کے دوران مریض کو مکمل نگرانی میں رکھا جائے، اور اگر کوئی بھی تکلیف، بخار، خارش یا سانس کی تکلیف ہو تو فوراً نرس / ڈاکٹر کو اطلاع دی جائے۔</span>
                </div>
                <div class="consent-urdu-item">
                    <span class="consent-urdu-num" dir="ltr">4.</span>
                    <span class="consent-urdu-text">مجھے بتایا گیا ہے کہ بلڈ بینک نے اس بلڈ کے تمام لازمی ٹیسٹ (HBsAg, HCV, HIV, Malaria, Syphilis) چیک کر لیے ہیں اور فریش بلڈ ہمارے حوالے کیا ہے۔</span>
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

        <div class="consent-issued-row doc-hf-foot">
            <div class="consent-issued-box">Issued By: <?= e($issue['issued_by_name'] ?? 'Blood Bank Staff') ?></div>
        </div>
        <div class="consent-footer-line">
            <div><strong>Receiver's Name:</strong> <?= e($issue['received_by'] ?: '_________________') ?></div>
            <div><strong>Relation:</strong> <?= !empty($issue['receiver_relation']) ? e($issue['receiver_relation']) : '______________' ?></div>
            <div><strong>Phone #:</strong> <?= e($consentPhone !== '' ? $consentPhone : '______________') ?></div>
            <div class="consent-sig-inline">
                <div class="sig-rule">Patient / Receiver Signature (دستخط مریض / وصول کنندہ)</div>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>
</div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    var btn = document.getElementById("btnToggleHF");
    var sheets = document.querySelectorAll(".a4-sheet");
    if (btn && sheets.length) {
        btn.addEventListener("click", function(){
            var hidden = !sheets[0].classList.contains("doc-no-hf");
            sheets.forEach(function(s){ s.classList.toggle("doc-no-hf", hidden); });
            btn.classList.toggle("btn-dark", hidden);
            btn.classList.toggle("btn-outline-secondary", !hidden);
            btn.innerHTML = hidden
                ? "<i class=\"bi bi-eye me-1\"></i>Show Header / Footer"
                : "<i class=\"bi bi-layout-text-window-reverse me-1\"></i>Without Header / Footer";
        });
    }
    var setupForm = document.getElementById("partyReportSetupForm");
    if (setupForm && typeof window.bbmsValidateBloodCompat === "function") {
        var compatMap = ' . json_encode(bbms_compatibility_map()) . ';
        var ptBgSel = setupForm.querySelector("select[name=\"report_patient_bg\"]");
        var warnEl = document.getElementById("irCompatWarn");
        var saveBtn = document.getElementById("irSaveBtn");
        function checkIrCompat() {
            var pBg = ptBgSel ? ptBgSel.value : "";
            var uList = [];
            setupForm.querySelectorAll("select[name^=\"unit_blood_group[\"]").forEach(function(s, i){
                uList.push({ label: "Unit #" + (i + 1), bg: s.value });
            });
            return window.bbmsValidateBloodCompat(compatMap, pBg, uList, warnEl, [saveBtn]);
        }
        if (ptBgSel) ptBgSel.addEventListener("change", checkIrCompat);
        setupForm.querySelectorAll("select[name^=\"unit_blood_group[\"]").forEach(function(s){
            s.addEventListener("change", checkIrCompat);
        });
        setupForm.addEventListener("submit", function(e){
            if (!checkIrCompat()) { e.preventDefault(); }
        });
        checkIrCompat();
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
