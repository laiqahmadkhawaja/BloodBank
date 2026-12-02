<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('inventory.view');

$page_title = 'Barcode & QR Unit Scanner';
$page_subtitle = 'Scan blood bags, component bags, or enter barcode manually for instant verification and action';
$breadcrumbs = [['label' => 'Barcode Scanner']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="bbms-card p-4">
            <h2 class="h6 fw-bold mb-3">Scan or Enter Barcode</h2>
            <form id="barcodeLookupForm" data-no-double-guard="1" class="mb-3">
                <label class="form-label small fw-semibold">USB Scanner / Manual Entry</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-upc-scan"></i></span>
                    <input type="text" id="barcodeInput" class="form-control" autofocus placeholder="Scan or type BB-26-..." autocomplete="off">
                    <button type="submit" class="btn btn-blood">Lookup</button>
                </div>
                <div class="form-text small">Works with USB keyboard-wedge scanners, mobile camera, or manual typing.</div>
            </form>

            <div class="border-top pt-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="small fw-semibold">Camera Scanner (Mobile / Webcam)</span>
                    <button type="button" id="startCamBtn" class="btn btn-sm btn-outline-dark"><i class="bi bi-camera-video me-1"></i>Start Camera</button>
                </div>
                <video id="camPreview" class="w-100 rounded border bg-dark d-none" style="max-height:240px;" playsinline></video>
                <div id="camStatus" class="small text-muted"></div>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="bbms-card p-4" id="scanResultCard">
            <div class="text-center text-muted py-5">
                <i class="bi bi-qr-code-scan fs-1 d-block mb-2"></i>
                Scan a Blood Bag or Component Bag barcode to inspect status, permissions, and available actions.
            </div>
        </div>
    </div>
</div>

<?php
$extra_scripts = '<script>
(function(){
    const form = document.getElementById("barcodeLookupForm");
    const input = document.getElementById("barcodeInput");
    const card = document.getElementById("scanResultCard");
    const camBtn = document.getElementById("startCamBtn");
    const video = document.getElementById("camPreview");
    const camStatus = document.getElementById("camStatus");

    const perms = {
        lab: ' . (has_perm('laboratory.view') ? 'true' : 'false') . ',
        issue: ' . (has_perm('issues.issue') ? 'true' : 'false') . ',
        discard: ' . (has_perm('discards.create') ? 'true' : 'false') . ',
        ret: ' . (has_perm('returns.create') ? 'true' : 'false') . '
    };

    async function lookupCode(raw) {
        let code = (raw || "").trim();
        if (!code) return;
        // Support JSON QR payload
        if (code.startsWith("{")) {
            try {
                const parsed = JSON.parse(code);
                if (parsed.unit) code = parsed.unit;
            } catch(e) {}
        }
        card.innerHTML = "<div class=\'text-center py-4\'><div class=\'spinner-border text-danger\'></div></div>";
        const res = await bbmsFetch("' . e(url('ajax/search.php')) . '?type=unit_barcode&code=" + encodeURIComponent(code));
        if (!res.ok) {
            card.innerHTML = "<div class=\'alert alert-danger mb-0\'>" + (res.error || "Not found") + "</div>";
            return;
        }
        const u = res.unit;
        const bg = u.confirmed_blood_group || u.initial_blood_group;
        let actionsHtml = `<a href="' . e(url('pages/inventory.php')) . '?view=${u.id}" class="btn btn-sm btn-outline-primary">Full Traceability</a> `;
        actionsHtml += `<a href="' . e(url('pages/donations.php')) . '?print_label=${u.id}" class="btn btn-sm btn-outline-dark">Print Label</a> `;
        if (perms.lab) actionsHtml += `<a href="' . e(url('pages/laboratory.php')) . '?unit_id=${u.id}" class="btn btn-sm btn-outline-info">Lab Panel</a> `;
        if (perms.discard && u.inventory_status !== "Discarded" && u.inventory_status !== "Issued") {
            actionsHtml += `<a href="' . e(url('pages/discards.php')) . '?unit_id=${u.id}" class="btn btn-sm btn-outline-danger">Initiate Discard</a> `;
        }

        card.innerHTML = `
            <div class="d-flex justify-content-between align-items-start mb-3">
                <div>
                    <div class="small text-muted">Resolved Unit Barcode</div>
                    <h3 class="h5 fw-bold mb-0"><code>${u.barcode}</code></h3>
                </div>
                <span class="badge bg-danger fs-5">${bg}</span>
            </div>
            <div class="row g-2 small mb-3">
                <div class="col-6"><strong>Component:</strong> ${u.component_name} (${u.volume_ml} mL)</div>
                <div class="col-6"><strong>Inventory Status:</strong> <span class="badge bg-dark">${u.inventory_status}</span></div>
                <div class="col-6"><strong>Lab Testing:</strong> ${u.testing_status} (Group: ${u.group_status})</div>
                <div class="col-6"><strong>Expiry Date:</strong> ${u.expiry_date}</div>
                <div class="col-6"><strong>Donation #:</strong> ${u.donation_code}</div>
                <div class="col-6"><strong>Storage:</strong> ${u.location_name || "Unassigned"}</div>
            </div>
            <div class="d-flex flex-wrap gap-2 pt-2 border-top">${actionsHtml}</div>
        `;
    }

    form.addEventListener("submit", function(e){
        e.preventDefault();
        lookupCode(input.value);
    });

    camBtn.addEventListener("click", async function(){
        if (!("BarcodeDetector" in window)) {
            camStatus.textContent = "Browser BarcodeDetector API is not supported on this browser. Please use USB scanner or manual entry.";
            return;
        }
        try {
            const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "environment" } });
            video.srcObject = stream;
            video.classList.remove("d-none");
            await video.play();
            camStatus.textContent = "Camera active. Point at barcode or QR code...";
            const detector = new BarcodeDetector({ formats: ["code_128", "qr_code"] });
            const tick = async () => {
                if (video.paused || video.ended) return;
                const codes = await detector.detect(video);
                if (codes.length > 0) {
                    const val = codes[0].rawValue;
                    input.value = val;
                    lookupCode(val);
                    stream.getTracks().forEach(t => t.stop());
                    video.classList.add("d-none");
                    camStatus.textContent = "Scanned: " + val;
                    return;
                }
                requestAnimationFrame(tick);
            };
            requestAnimationFrame(tick);
        } catch(err) {
            camStatus.textContent = "Camera permission denied or unavailable.";
        }
    });
})();
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
