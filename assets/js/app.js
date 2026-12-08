/**
 * Blood Bank Management System - Core Client Scripts
 * Pure Vanilla JS + Bootstrap 5 (No Modals, AJAX + CSRF + Barcode SVG + Double-Submit Guard)
 */
(function () {
    'use strict';

    // Sidebar Mobile Drawer Toggle
    const sidebar = document.getElementById('bbmsSidebar');
    const backdrop = document.getElementById('bbmsSidebarBackdrop');
    const toggleBtn = document.getElementById('bbmsSidebarToggle');

    function closeSidebar() {
        if (sidebar) sidebar.classList.remove('show');
        if (backdrop) backdrop.classList.remove('show');
    }

    if (toggleBtn && sidebar) {
        toggleBtn.addEventListener('click', function () {
            sidebar.classList.toggle('show');
            if (backdrop) backdrop.classList.toggle('show');
        });
    }
    if (backdrop) {
        backdrop.addEventListener('click', closeSidebar);
    }

    // Auto-init & auto-hide Bootstrap toasts
    document.querySelectorAll('.bbms-toast').forEach(function (el) {
        if (window.bootstrap && bootstrap.Toast) {
            const toast = new bootstrap.Toast(el, { delay: 5000 });
            toast.show();
        }
    });

    // Global Toast Helper (No Modals)
    window.bbmsToast = function (type, message) {
        let container = document.getElementById('bbmsToastContainer');
        if (!container) {
            container = document.createElement('div');
            container.id = 'bbmsToastContainer';
            container.className = 'bbms-toast-container';
            document.body.appendChild(container);
        }
        const bgClass = {
            success: 'text-bg-success',
            danger: 'text-bg-danger',
            warning: 'text-bg-warning',
            info: 'text-bg-info'
        }[type] || 'text-bg-primary';

        const toastEl = document.createElement('div');
        toastEl.className = 'toast align-items-center ' + bgClass + ' border-0 mb-2';
        toastEl.setAttribute('role', 'alert');
        toastEl.innerHTML =
            '<div class="d-flex"><div class="toast-body"></div>' +
            '<button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div>';
        toastEl.querySelector('.toast-body').textContent = message;
        container.appendChild(toastEl);
        if (window.bootstrap && bootstrap.Toast) {
            const t = new bootstrap.Toast(toastEl, { delay: 5000 });
            t.show();
            toastEl.addEventListener('hidden.bs.toast', function () {
                toastEl.remove();
            });
        }
    };

    // Double-submit prevention (preserves clicked submit button name/value before disabling)
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (!form || form.dataset.noDoubleGuard === '1') return;
        if (form.method && form.method.toLowerCase() === 'post') {
            if (form.dataset.submitting === '1') {
                e.preventDefault();
                return;
            }
            form.dataset.submitting = '1';

            const oldMirror = form.querySelector('input[data-submitter-mirror="1"]');
            if (oldMirror) oldMirror.remove();
            if (e.submitter && e.submitter.name) {
                const mirror = document.createElement('input');
                mirror.type = 'hidden';
                mirror.name = e.submitter.name;
                mirror.value = e.submitter.value || '';
                mirror.dataset.submitterMirror = '1';
                form.appendChild(mirror);
            }

            const btns = form.querySelectorAll('button[type="submit"], input[type="submit"]');
            setTimeout(function () {
                btns.forEach(function (btn) {
                    btn.disabled = true;
                    if (btn.tagName === 'BUTTON' && !btn.dataset.origHtml) {
                        btn.dataset.origHtml = btn.innerHTML;
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Processing...';
                    }
                });
            }, 0);
        }
    });

    // AJAX helper with CSRF token
    window.bbmsFetch = async function (url, options) {
        const opts = Object.assign({ method: 'GET', headers: {} }, options || {});
        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        if (csrfMeta) {
            opts.headers['X-CSRF-Token'] = csrfMeta.getAttribute('content');
        }
        opts.headers['X-Requested-With'] = 'XMLHttpRequest';
        const resp = await fetch(url, opts);
        const text = await resp.text();
        try {
            return JSON.parse(text);
        } catch (err) {
            return { ok: false, error: 'Unexpected server response.' };
        }
    };

    // Searchable dropdown filter helper (data-filter-select="targetSelectId")
    document.querySelectorAll('[data-filter-select]').forEach(function (input) {
        const selectId = input.getAttribute('data-filter-select');
        const selectEl = document.getElementById(selectId);
        if (!selectEl) return;
        const origOptions = Array.from(selectEl.options).map(function (o) {
            const parentGroup = (o.parentElement && o.parentElement.tagName === 'OPTGROUP')
                ? o.parentElement.getAttribute('label') : '';
            return { node: o.cloneNode(true), value: o.value, text: o.text, group: parentGroup };
        });
        input.addEventListener('input', function () {
            const q = input.value.trim().toLowerCase();
            const currentVal = selectEl.value;
            selectEl.innerHTML = '';
            const groupMap = {};
            origOptions.forEach(function (item) {
                if (item.value === '' || item.text.toLowerCase().indexOf(q) !== -1) {
                    const o = item.node.cloneNode(true);
                    o.selected = (item.value === currentVal);
                    if (item.group) {
                        if (!groupMap[item.group]) {
                            const og = document.createElement('optgroup');
                            og.label = item.group;
                            groupMap[item.group] = og;
                            selectEl.appendChild(og);
                        }
                        groupMap[item.group].appendChild(o);
                    } else {
                        selectEl.appendChild(o);
                    }
                }
            });
        });
    });

    // Lightweight Code 128B Barcode SVG Renderer (Zero external dependencies)
    const CODE128_PATTERNS = [
        '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
        '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
        '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
        '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
        '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
        '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
        '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
        '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
        '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
        '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
        '114131','311141','411131','211412','211214','211232','2331112'
    ];

    window.renderCode128SVG = function (container, text, heightPx) {
        if (!container || !text) return;
        const h = heightPx || 44;
        const codes = [104]; // Start B
        let checksum = 104;
        for (let i = 0; i < text.length; i++) {
            const c = text.charCodeAt(i);
            const val = (c >= 32 && c <= 126) ? (c - 32) : 0;
            codes.push(val);
            checksum += val * (i + 1);
        }
        codes.push(checksum % 103);
        codes.push(106); // Stop

        let bars = [];
        let x = 0;
        codes.forEach(function (code) {
            const pat = CODE128_PATTERNS[code] || CODE128_PATTERNS[0];
            for (let j = 0; j < pat.length; j++) {
                const w = parseInt(pat[j], 10);
                if (j % 2 === 0) {
                    bars.push('<rect x="' + x + '" y="0" width="' + w + '" height="' + h + '" fill="#0f172a"/>');
                }
                x += w;
            }
        });

        container.innerHTML =
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + x + ' ' + (h + 14) + '" style="max-width:100%;height:' + (h + 14) + 'px;">' +
            bars.join('') +
            '<text x="' + (x / 2) + '" y="' + (h + 11) + '" font-family="monospace" font-size="10" text-anchor="middle" fill="#0f172a">' +
            text.replace(/[<>&]/g, '') + '</text></svg>';
    };

    document.querySelectorAll('[data-barcode]').forEach(function (el) {
        window.renderCode128SVG(el, el.getAttribute('data-barcode'), parseInt(el.getAttribute('data-barcode-height') || '42', 10));
    });

    window.renderQrSVG = function (container, text, sizePx) {
        if (!container || !text || typeof window.qrcode !== 'function') return;
        const qr = window.qrcode(0, 'M');
        qr.addData(text);
        qr.make();
        container.innerHTML = qr.createSvgTag({ cellSize: sizePx || 3, margin: 2 });
    };

    document.querySelectorAll('[data-qrcode]').forEach(function (el) {
        window.renderQrSVG(el, el.getAttribute('data-qrcode'), parseInt(el.getAttribute('data-qr-cell') || '3', 10));
    });

    // Pakistani DD/MM/YYYY Date Input Enhancer (never flips to US MM/DD/YYYY)
    window.initPkDates = function (root) {
        (root || document).querySelectorAll('input[data-pk-date="1"]').forEach(function (inp) {
            if (inp.dataset.pkWired === '1') return;
            inp.dataset.pkWired = '1';
            inp.setAttribute('placeholder', 'dd/mm/yyyy');

            const mIso = (inp.value || '').trim().match(/^(\d{4})-(\d{2})-(\d{2})$/);
            if (mIso) {
                inp.value = mIso[3] + '/' + mIso[2] + '/' + mIso[1];
            }

            let wrap = inp.closest('.pk-date-wrap');
            let btn, picker;
            if (!wrap) {
                wrap = document.createElement('div');
                wrap.className = 'input-group input-group-sm pk-date-wrap';
                inp.parentNode.insertBefore(wrap, inp);
                wrap.appendChild(inp);

                picker = document.createElement('input');
                picker.type = 'date';
                picker.tabIndex = -1;
                picker.style.cssText = 'position:absolute;opacity:0;width:0;height:0;pointer-events:none;';
                btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-outline-secondary';
                btn.title = 'Pick Date';
                btn.innerHTML = '<i class="bi bi-calendar3"></i>';
                wrap.appendChild(btn);
                wrap.appendChild(picker);
            } else {
                btn = wrap.querySelector('button');
                picker = wrap.querySelector('input[type="date"]');
            }

            function toIso(dmy) {
                const m = (dmy || '').trim().match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/);
                if (!m) return '';
                let y = parseInt(m[3], 10);
                if (y < 100) y += 2000;
                return y + '-' + String(m[2]).padStart(2, '0') + '-' + String(m[1]).padStart(2, '0');
            }

            if (btn && picker) {
                btn.addEventListener('click', function () {
                    const iso = toIso(inp.value);
                    if (iso) picker.value = iso;
                    if (picker.showPicker) {
                        picker.showPicker();
                    } else {
                        picker.click();
                    }
                });
                picker.addEventListener('change', function () {
                    const m = (picker.value || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
                    if (m) {
                        inp.value = m[3] + '/' + m[2] + '/' + m[1];
                        inp.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                });
            }
            inp.addEventListener('blur', function () {
                const m = (inp.value || '').trim().match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/);
                if (m) {
                    let y = parseInt(m[3], 10);
                    if (y < 100) y += 2000;
                    inp.value = String(m[1]).padStart(2, '0') + '/' + String(m[2]).padStart(2, '0') + '/' + y;
                }
            });
        });
    };
    window.initPkDates(document);
})();
