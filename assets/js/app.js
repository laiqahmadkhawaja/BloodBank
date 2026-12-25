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

    // Global Search-Inside-Select Enhancer (replaces external [data-filter-select] & enhances searchable selects)
    const externalFilterMap = {};
    document.querySelectorAll('[data-filter-select]').forEach(function (input) {
        const selectId = input.getAttribute('data-filter-select');
        if (selectId) {
            externalFilterMap[selectId] = input;
        }
    });

    function shouldEnhanceSelect(sel) {
        if (!sel || sel.multiple || sel.dataset.noSearch === '1' || sel.dataset.sselectWired === '1') {
            return false;
        }
        if (sel.closest('.bbms-sselect') || sel.closest('.bbms-toast-container')) {
            return false;
        }
        if (sel.closest('table, .table-responsive') && sel.dataset.searchable !== '1') {
            return false;
        }
        if (sel.id && externalFilterMap[sel.id]) {
            return true;
        }
        if (sel.dataset.searchable === '1') {
            return true;
        }
        const name = (sel.getAttribute('name') || '').toLowerCase();
        if (/(donor_id|patient_id|hospital_id|existing_patient_id|blood_unit_id|parent_unit_id|request_id|issue_item_id|equipment_id|user_id|party)/.test(name)) {
            return true;
        }
        return sel.options.length > 12;
    }

    window.bbmsEnhanceSelect = function (sel, searchPlaceholder) {
        if (!sel || sel.dataset.sselectWired === '1') return;
        sel.dataset.sselectWired = '1';

        const extInput = (sel.id && externalFilterMap[sel.id]) ? externalFilterMap[sel.id] : null;
        let ph = searchPlaceholder || (extInput ? extInput.getAttribute('placeholder') : '') || 'Type to search...';
        if (extInput) {
            extInput.classList.add('d-none');
        }

        const wrap = document.createElement('div');
        wrap.className = 'bbms-sselect';
        if (sel.style.width) {
            wrap.style.width = sel.style.width;
        }

        const btn = document.createElement('button');
        btn.type = 'button';
        const isSm = sel.classList.contains('form-select-sm');
        const isLg = sel.classList.contains('form-select-lg');
        btn.className = 'form-select bbms-sselect-btn' + (isSm ? ' form-select-sm' : '') + (isLg ? ' form-select-lg' : '');
        const btnText = document.createElement('span');
        btnText.className = 'bbms-sselect-btn-text';
        btn.appendChild(btnText);

        const menu = document.createElement('div');
        menu.className = 'bbms-sselect-menu';

        const searchWrap = document.createElement('div');
        searchWrap.className = 'bbms-sselect-search-wrap';
        const searchInp = document.createElement('input');
        searchInp.type = 'search';
        searchInp.className = 'form-control form-control-sm';
        searchInp.placeholder = ph;
        searchInp.autocomplete = 'off';
        const countBadge = document.createElement('span');
        countBadge.className = 'bbms-sselect-count';
        searchWrap.appendChild(searchInp);
        searchWrap.appendChild(countBadge);

        const listEl = document.createElement('div');
        listEl.className = 'bbms-sselect-list';
        menu.appendChild(searchWrap);
        menu.appendChild(listEl);

        sel.parentNode.insertBefore(wrap, sel);
        wrap.appendChild(btn);
        wrap.appendChild(menu);
        wrap.appendChild(sel);
        sel.classList.add('bbms-sselect-native');
        sel.tabIndex = -1;

        let hlIndex = -1;

        function syncLabel() {
            const opt = sel.options[sel.selectedIndex];
            const txt = opt ? opt.text : '-- Select --';
            btnText.textContent = txt;
            btnText.classList.toggle('text-muted', !opt || opt.value === '');
        }

        function buildOptions(query) {
            const q = (query || '').trim().toLowerCase();
            listEl.innerHTML = '';
            hlIndex = -1;
            let currentGroup = null;
            let matchedCount = 0;

            Array.from(sel.options).forEach(function (opt) {
                const optText = opt.text || '';
                const isPlaceholder = (opt.value === '');
                if (q !== '' && isPlaceholder) {
                    return;
                }
                if (q !== '' && optText.toLowerCase().indexOf(q) === -1) {
                    return;
                }
                const parentGroup = (opt.parentElement && opt.parentElement.tagName === 'OPTGROUP')
                    ? (opt.parentElement.getAttribute('label') || '') : '';
                if (parentGroup && parentGroup !== currentGroup) {
                    currentGroup = parentGroup;
                    const grpEl = document.createElement('div');
                    grpEl.className = 'bbms-sselect-group';
                    grpEl.textContent = parentGroup;
                    listEl.appendChild(grpEl);
                }

                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'bbms-sselect-item' + (opt.value === sel.value ? ' active' : '') + (isPlaceholder ? ' text-muted' : '');
                item.textContent = optText;
                item.dataset.value = opt.value;
                if (opt.disabled) {
                    item.disabled = true;
                    item.classList.add('text-muted');
                }
                item.addEventListener('click', function () {
                    if (opt.disabled) return;
                    sel.value = opt.value;
                    syncLabel();
                    closeMenu();
                    const prevActive = document.activeElement;
                    sel.dispatchEvent(new Event('change', { bubbles: true }));
                    if (wrap.offsetParent !== null && (document.activeElement === prevActive || document.activeElement === document.body || wrap.contains(document.activeElement))) {
                        btn.focus();
                    }
                });
                listEl.appendChild(item);
                if (!isPlaceholder) matchedCount++;
            });

            if (listEl.children.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'bbms-sselect-empty';
                empty.textContent = 'No matching records found';
                listEl.appendChild(empty);
            }
            countBadge.textContent = q ? (matchedCount + ' found') : (matchedCount + ' items');
        }

        function positionMenu() {
            const rect = btn.getBoundingClientRect();
            const vv = window.visualViewport;
            const vpTop = vv ? vv.offsetTop : 0;
            const vpLeft = vv ? vv.offsetLeft : 0;
            const vpH = vv ? vv.height : window.innerHeight;
            const vpW = vv ? vv.width : window.innerWidth;
            const spaceBelow = (vpTop + vpH) - rect.bottom - 8;
            const spaceAbove = rect.top - vpTop - 8;
            const openUp = (spaceBelow < 180 && spaceAbove > spaceBelow);
            wrap.classList.toggle('open-up', openUp);

            const menuW = Math.min(Math.max(rect.width, 220), vpW - 16);
            const left = Math.max(vpLeft + 8, Math.min(rect.left, vpLeft + vpW - menuW - 8));
            menu.style.width = menuW + 'px';
            menu.style.left = left + 'px';
            menu.style.right = 'auto';
            const availH = Math.max(110, Math.min(240, (openUp ? spaceAbove : spaceBelow) - 52));
            listEl.style.maxHeight = availH + 'px';
            if (openUp) {
                menu.style.top = 'auto';
                menu.style.bottom = (window.innerHeight - rect.top + 2) + 'px';
            } else {
                menu.style.bottom = 'auto';
                menu.style.top = (rect.bottom + 2) + 'px';
            }
        }
        wrap._bbmsReposition = positionMenu;
        wrap._bbmsIsTriggerInView = function () {
            const rect = btn.getBoundingClientRect();
            const vv = window.visualViewport;
            const vpTop = vv ? vv.offsetTop : 0;
            const vpH = vv ? vv.height : window.innerHeight;
            return rect.bottom > vpTop && rect.top < (vpTop + vpH);
        };

        function openMenu(initialChar) {
            document.querySelectorAll('.bbms-sselect.open').forEach(function (other) {
                if (other !== wrap) other.classList.remove('open', 'open-up');
            });
            positionMenu();
            wrap.classList.add('open');
            searchInp.value = initialChar || '';
            buildOptions(searchInp.value);
            try {
                searchInp.focus({ preventScroll: true });
            } catch (_) {
                searchInp.focus();
            }
            if (initialChar) {
                searchInp.setSelectionRange(searchInp.value.length, searchInp.value.length);
            }
        }

        function closeMenu() {
            wrap.classList.remove('open', 'open-up');
            hlIndex = -1;
        }

        btn.addEventListener('click', function () {
            if (wrap.classList.contains('open')) {
                closeMenu();
            } else {
                openMenu('');
            }
        });

        btn.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                openMenu('');
            } else if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
                e.preventDefault();
                openMenu(e.key);
            }
        });

        searchInp.addEventListener('input', function () {
            buildOptions(searchInp.value);
        });

        searchInp.addEventListener('keydown', function (e) {
            const items = Array.from(listEl.querySelectorAll('.bbms-sselect-item:not(:disabled)'));
            if (e.key === 'Escape') {
                e.preventDefault();
                closeMenu();
                btn.focus();
            } else if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (items.length === 0) return;
                hlIndex = (hlIndex + 1) % items.length;
                items.forEach((it, i) => it.classList.toggle('highlighted', i === hlIndex));
                items[hlIndex].scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (items.length === 0) return;
                hlIndex = (hlIndex <= 0) ? items.length - 1 : hlIndex - 1;
                items.forEach((it, i) => it.classList.toggle('highlighted', i === hlIndex));
                items[hlIndex].scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter') {
                e.preventDefault();
                const target = (hlIndex >= 0 && items[hlIndex]) ? items[hlIndex] : items.find(i => i.dataset.value !== '') || items[0];
                if (target) target.click();
            }
        });

        sel.addEventListener('change', syncLabel);
        sel.addEventListener('bbms:sync', syncLabel);
        sel.addEventListener('invalid', function () {
            btn.classList.add('is-invalid');
            openMenu('');
        });
        const obs = new MutationObserver(function () {
            syncLabel();
            if (wrap.classList.contains('open')) {
                buildOptions(searchInp.value);
            }
        });
        obs.observe(sel, { childList: true, subtree: true });

        syncLabel();
    };

    window.initSearchableSelects = function (root) {
        (root || document).querySelectorAll('select').forEach(function (sel) {
            if (shouldEnhanceSelect(sel)) {
                window.bbmsEnhanceSelect(sel);
            }
        });
    };

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.bbms-sselect')) {
            document.querySelectorAll('.bbms-sselect.open').forEach(function (w) {
                w.classList.remove('open', 'open-up');
            });
        }
    });
    function repositionOpenSelects(isViewportChange) {
        document.querySelectorAll('.bbms-sselect.open').forEach(function (w) {
            const activeInside = document.activeElement && w.contains(document.activeElement);
            if (!isViewportChange && !activeInside && typeof w._bbmsIsTriggerInView === 'function' && !w._bbmsIsTriggerInView()) {
                w.classList.remove('open', 'open-up');
                return;
            }
            if (typeof w._bbmsReposition === 'function') {
                w._bbmsReposition();
            }
        });
    }
    window.addEventListener('scroll', function (e) {
        if (e.target && e.target.closest && e.target.closest('.bbms-sselect-menu')) return;
        repositionOpenSelects(false);
    }, true);
    window.addEventListener('resize', function () {
        repositionOpenSelects(true);
    });
    if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', function () {
            repositionOpenSelects(true);
        });
        window.visualViewport.addEventListener('scroll', function () {
            repositionOpenSelects(true);
        });
    }

    window.initSearchableSelects(document);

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
                wrap.className = 'input-group input-group-sm flex-nowrap pk-date-wrap';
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

    // Global DataTable-like Click-to-Sort Columns (auto-applies across all data tables + explicit data-sortable="1")
    function cleanSortThText(th) {
        if (!th) return '';
        return th.textContent.replace(/[▲▼⇅]+/g, '').replace(/\s+/g, ' ').trim().toLowerCase();
    }

    function hashSortStr(str) {
        let h = 5381;
        for (let i = 0; i < str.length; i++) {
            h = ((h << 5) + h) ^ str.charCodeAt(i);
        }
        return (h >>> 0).toString(36);
    }

    function getSortStorageKey(tbl, tblIdx, hdrSig) {
        const pathKey = (window.location && window.location.pathname) ? window.location.pathname : 'default';
        const tblKey = tbl.id ? tbl.id : ('idx_' + tblIdx);
        return 'bbms_tbl_sort:' + pathKey + ':' + tblKey + ':' + hashSortStr(hdrSig || '');
    }

    function readSavedTableSort(storageKey) {
        try {
            const raw = window.localStorage ? window.localStorage.getItem(storageKey) : null;
            if (!raw) return null;
            const parsed = JSON.parse(raw);
            if (!parsed || typeof parsed.col !== 'number' || (parsed.dir !== 'asc' && parsed.dir !== 'desc')) {
                return null;
            }
            return parsed;
        } catch (_) {
            return null;
        }
    }

    function writeSavedTableSort(storageKey, colIdx, dir, colLabel) {
        try {
            if (window.localStorage) {
                window.localStorage.setItem(storageKey, JSON.stringify({
                    col: colIdx,
                    dir: dir,
                    label: colLabel || ''
                }));
            }
        } catch (_) {}
    }

    window.initSortableTables = function (root) {
        (root || document).querySelectorAll('table.table, table[data-sortable="1"]').forEach(function (tbl, tblIdx) {
            if (tbl.dataset.sortWired === '1') return;
            if (tbl.getAttribute('data-no-sort') === '1') return;
            if (tbl.closest('[data-no-sort="1"], .bill-sheet, .a4-sheet, .cert-sheet')) return;

            const thead = tbl.tHead;
            const tbody = tbl.tBodies && tbl.tBodies[0];
            if (!thead || !tbody) return;
            const explicitOptIn = tbl.getAttribute('data-sortable') === '1';
            if (!explicitOptIn && thead.rows.length > 1) return;
            const hdrRow = thead.rows[thead.rows.length - 1];
            if (!hdrRow || hdrRow.cells.length < 2) return;
            if (!explicitOptIn && Array.from(hdrRow.cells).some(function (c) { return c.colSpan > 1 || c.rowSpan > 1; })) return;
            if (!explicitOptIn) {
                const hasGridInputs = Array.from(
                    tbody.querySelectorAll('input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]), select, textarea')
                ).some(function (el) {
                    return !el.closest('td form, th form');
                });
                if (hasGridInputs) return;
            }

            tbl.dataset.sortWired = '1';

            const ths = Array.from(hdrRow.cells);
            const initCol = tbl.hasAttribute('data-init-sort-col') ? parseInt(tbl.getAttribute('data-init-sort-col'), 10) : -1;
            const initDir = tbl.getAttribute('data-init-sort-dir') === 'desc' ? 'desc' : 'asc';
            const skipLabels = { pick: 1, action: 1, actions: 1, print: 1, remove: 1, view: 1 };
            const hdrSig = ths.map(cleanSortThText).filter(function (t) { return t !== ''; }).join('|');
            const storageKey = getSortStorageKey(tbl, tblIdx, hdrSig);
            const rowNumCols = ths.reduce(function (acc, th, i) {
                if (th.getAttribute('data-row-num') === '1') acc.push(i);
                return acc;
            }, []);

            function isSortableTh(th) {
                if (!th) return false;
                if (th.getAttribute('data-no-sort') === '1') return false;
                if (th.querySelector('input, select, button')) return false;
                const hdrTxt = cleanSortThText(th);
                if (th.getAttribute('data-sort-col') !== '1' && (hdrTxt === '' || skipLabels[hdrTxt])) return false;
                return true;
            }

            function resolveSavedCol(saved) {
                if (!saved) return -1;
                if (saved.label) {
                    for (let i = 0; i < ths.length; i++) {
                        if (cleanSortThText(ths[i]) === saved.label && isSortableTh(ths[i])) {
                            return i;
                        }
                    }
                }
                if (saved.col >= 0 && saved.col < ths.length && isSortableTh(ths[saved.col])) {
                    return saved.col;
                }
                return -1;
            }

            const savedSort = readSavedTableSort(storageKey);
            const resolvedSavedCol = resolveSavedCol(savedSort);
            const hasValidSavedSort = resolvedSavedCol >= 0;
            const activeInitCol = hasValidSavedSort ? resolvedSavedCol : initCol;
            const activeInitDir = hasValidSavedSort ? savedSort.dir : initDir;

            function parsePkOrIsoDate(raw) {
                const mIso = raw.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{1,2}):(\d{2})(?::(\d{2}))?)?(?:\s|$)/);
                if (mIso) {
                    return Date.UTC(
                        parseInt(mIso[1], 10),
                        parseInt(mIso[2], 10) - 1,
                        parseInt(mIso[3], 10),
                        parseInt(mIso[4] || '0', 10),
                        parseInt(mIso[5] || '0', 10),
                        parseInt(mIso[6] || '0', 10)
                    );
                }
                const mPk = raw.match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(AM|PM)?)?(?:\s|$)/i);
                if (mPk) {
                    let y = parseInt(mPk[3], 10);
                    if (y < 100) y += 2000;
                    const mo = parseInt(mPk[2], 10);
                    const dy = parseInt(mPk[1], 10);
                    if (mo >= 1 && mo <= 12 && dy >= 1 && dy <= 31) {
                        let hh = parseInt(mPk[4] || '0', 10);
                        const mm = parseInt(mPk[5] || '0', 10);
                        const ss = parseInt(mPk[6] || '0', 10);
                        const ap = (mPk[7] || '').toUpperCase();
                        if (ap === 'PM' && hh < 12) hh += 12;
                        if (ap === 'AM' && hh === 12) hh = 0;
                        return Date.UTC(y, mo - 1, dy, hh, mm, ss);
                    }
                }
                const mTime = raw.match(/^(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(AM|PM)?$/i);
                if (mTime) {
                    let hh = parseInt(mTime[1], 10);
                    const mm = parseInt(mTime[2], 10);
                    const ss = parseInt(mTime[3] || '0', 10);
                    const ap = (mTime[4] || '').toUpperCase();
                    if (ap === 'PM' && hh < 12) hh += 12;
                    if (ap === 'AM' && hh === 12) hh = 0;
                    return (hh * 3600) + (mm * 60) + ss;
                }
                return NaN;
            }

            function extractVal(td) {
                if (!td) return { empty: true, num: NaN, str: '' };
                const raw = (td.hasAttribute('data-sort-val')
                    ? td.getAttribute('data-sort-val')
                    : td.textContent).replace(/\s+/g, ' ').trim();
                if (!raw || raw === '—' || raw === '-') {
                    return { empty: true, num: NaN, str: '' };
                }
                const cleaned = raw.replace(/,/g, '').trim();
                if (/^[+-]?\d+(?:\.\d+)?$/.test(cleaned)) {
                    return { empty: false, num: parseFloat(cleaned), str: raw.toLowerCase() };
                }
                const dtNum = parsePkOrIsoDate(raw);
                if (!isNaN(dtNum)) {
                    return { empty: false, num: dtNum, str: raw.toLowerCase() };
                }
                const moneyMatch = cleaned.match(/^(?:PKR|Rs\.?|USD|\$)?\s*([+-]?\d+(?:\.\d+)?)(?:\s|$)/i);
                if (moneyMatch) {
                    return { empty: false, num: parseFloat(moneyMatch[1]), str: raw.toLowerCase() };
                }
                return { empty: false, num: NaN, str: raw.toLowerCase() };
            }

            function isFixedRow(r) {
                if (r.getAttribute('data-sort-fixed') === '1') return true;
                return Array.from(r.cells).some(function (c) { return c.colSpan > 1; });
            }

            Array.from(tbody.rows).forEach(function (r, i) {
                if (typeof r._bbmsOrigIdx === 'undefined') r._bbmsOrigIdx = i;
            });

            function renumberVisibleRows() {
                if (!rowNumCols.length) return;
                let visNo = 1;
                Array.from(tbody.rows).forEach(function (r) {
                    if (isFixedRow(r) || r.style.display === 'none') return;
                    const no = visNo++;
                    rowNumCols.forEach(function (ci) {
                        if (r.cells[ci]) r.cells[ci].textContent = no;
                    });
                });
            }

            function sortByColumn(colIdx, dir, persist) {
                const allRows = Array.from(tbody.rows);
                const fixedRows = allRows.filter(isFixedRow);
                const dataRows = allRows.filter(function (r) { return !isFixedRow(r); });

                dataRows.sort(function (a, b) {
                    const va = extractVal(a.cells[colIdx]);
                    const vb = extractVal(b.cells[colIdx]);
                    if (va.empty !== vb.empty) {
                        return va.empty ? 1 : -1;
                    }
                    let cmp = 0;
                    if (!isNaN(va.num) && !isNaN(vb.num)) {
                        cmp = va.num - vb.num;
                    } else {
                        cmp = va.str.localeCompare(vb.str, undefined, { numeric: true, sensitivity: 'base' });
                    }
                    if (cmp === 0) {
                        return (a._bbmsOrigIdx || 0) - (b._bbmsOrigIdx || 0);
                    }
                    return dir === 'desc' ? -cmp : cmp;
                });

                dataRows.forEach(function (r) { tbody.appendChild(r); });
                fixedRows.forEach(function (r) { tbody.appendChild(r); });
                renumberVisibleRows();

                ths.forEach(function (th, i) {
                    const icon = th.querySelector('.bbms-sort-icon');
                    th.classList.remove('sort-asc', 'sort-desc');
                    if (icon) {
                        if (i === colIdx) {
                            th.classList.add(dir === 'desc' ? 'sort-desc' : 'sort-asc');
                            th.dataset.sortDir = dir;
                            icon.textContent = dir === 'desc' ? '▼' : '▲';
                        } else {
                            delete th.dataset.sortDir;
                            icon.textContent = '⇅';
                        }
                    }
                });

                if (persist) {
                    writeSavedTableSort(storageKey, colIdx, dir, cleanSortThText(ths[colIdx]));
                }
            }

            ths.forEach(function (th, idx) {
                if (!isSortableTh(th)) return;

                th.classList.add('bbms-th-sort');
                th.setAttribute('role', 'button');
                th.setAttribute('tabindex', '0');
                if (!th.title) th.title = 'Click to sort column';
                const icon = document.createElement('span');
                icon.className = 'bbms-sort-icon';
                if (idx === activeInitCol) {
                    th.classList.add(activeInitDir === 'desc' ? 'sort-desc' : 'sort-asc');
                    th.dataset.sortDir = activeInitDir;
                    icon.textContent = activeInitDir === 'desc' ? '▼' : '▲';
                } else {
                    icon.textContent = '⇅';
                }
                th.appendChild(icon);

                function trigger(e) {
                    if (e && e.target && e.target.closest('a, button, input, select')) return;
                    const nextDir = th.dataset.sortDir === 'asc' ? 'desc' : 'asc';
                    sortByColumn(idx, nextDir, true);
                }
                th.addEventListener('click', trigger);
                th.addEventListener('keydown', function (e) {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        trigger(e);
                    }
                });
            });

            tbl._bbmsApplySavedSort = function () {
                const latest = readSavedTableSort(storageKey);
                const latestCol = resolveSavedCol(latest);
                if (latestCol >= 0) {
                    sortByColumn(latestCol, latest.dir, false);
                } else if (initCol >= 0 && initCol < ths.length && isSortableTh(ths[initCol])) {
                    sortByColumn(initCol, initDir, false);
                } else {
                    renumberVisibleRows();
                }
            };

            if (activeInitCol >= 0 && activeInitCol < ths.length && isSortableTh(ths[activeInitCol])) {
                sortByColumn(activeInitCol, activeInitDir, false);
            } else {
                renumberVisibleRows();
            }
        });
    };
    window.initSortableTables(document);
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted) return;
        document.querySelectorAll('table[data-sort-wired="1"]').forEach(function (tbl) {
            if (typeof tbl._bbmsApplySavedSort === 'function') {
                tbl._bbmsApplySavedSort();
            }
        });
    });

    // Mobile-Fit Document Stage Scaling (keeps full A4 Report / Bill visible on narrow phones without right-edge clipping)
    function fitDocStages() {
        document.querySelectorAll('.bbms-doc-stage').forEach(function (stage) {
            const scaleEl = stage.querySelector('.bbms-doc-scale');
            if (!scaleEl) return;
            const targetW = parseInt(stage.getAttribute('data-doc-width') || '790', 10);
            scaleEl.style.transform = '';
            scaleEl.style.width = '';
            stage.style.height = '';
            stage.style.overflowX = '';

            const availW = stage.clientWidth;
            if (availW > 0 && availW < targetW) {
                const ratio = availW / targetW;
                scaleEl.style.width = targetW + 'px';
                scaleEl.style.transform = 'scale(' + ratio.toFixed(4) + ')';
                stage.style.height = Math.ceil(scaleEl.scrollHeight * ratio + 6) + 'px';
                stage.style.overflowX = 'hidden';
            }
        });
    }
    window.bbmsFitDocStages = fitDocStages;
    fitDocStages();
    window.addEventListener('resize', fitDocStages);
    window.addEventListener('load', fitDocStages);
    window.addEventListener('beforeprint', function () {
        document.querySelectorAll('.bbms-doc-stage').forEach(function (stage) {
            const scaleEl = stage.querySelector('.bbms-doc-scale');
            stage.style.height = '';
            stage.style.overflowX = '';
            if (scaleEl) {
                scaleEl.style.width = '';
                scaleEl.style.transform = '';
            }
        });
    });
    window.addEventListener('afterprint', fitDocStages);

    // Real A4 PDF Generator & Mobile/Desktop Share / WhatsApp Helpers (Bills, Reports, Shift & Lab Sheets)
    function collectDocumentCss() {
        const parts = [];
        Array.from(document.styleSheets || []).forEach(function (sheet) {
            try {
                const rules = sheet.cssRules || sheet.rules;
                if (!rules) return;
                Array.from(rules).forEach(function (r) { parts.push(r.cssText); });
            } catch (_) {
                // Skip cross-origin stylesheets
            }
        });
        return parts.join('\n');
    }

    function inlineImages(container) {
        container.querySelectorAll('img').forEach(function (img) {
            if (!img.complete || img.naturalWidth === 0) return;
            try {
                const c = document.createElement('canvas');
                c.width = img.naturalWidth;
                c.height = img.naturalHeight;
                c.getContext('2d').drawImage(img, 0, 0);
                img.src = c.toDataURL('image/png');
            } catch (_) {
                // Keep original URL fallback if tainted
            }
        });
    }

    function setBtnBusy(btn, busy, busyLabel) {
        if (!btn) return;
        if (busy) {
            if (!btn.dataset.origHtml) btn.dataset.origHtml = btn.innerHTML;
            btn.classList.add('disabled');
            if (btn.tagName === 'BUTTON') btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>' + (busyLabel || 'Preparing PDF...');
        } else {
            btn.classList.remove('disabled');
            if (btn.tagName === 'BUTTON') btn.disabled = false;
            if (btn.dataset.origHtml) btn.innerHTML = btn.dataset.origHtml;
        }
    }

    function triggerBlobDownload(blob, filename) {
        const urlObj = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = urlObj;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(urlObj); }, 2500);
    }

    function copyTextQuiet(text) {
        if (!text) return;
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).catch(function () {});
            return;
        }
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.cssText = 'position:fixed;left:-9999px;';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (_) {}
        ta.remove();
    }

    function sanitizeCloneForPdf(rootEl) {
        inlineImages(rootEl);
        rootEl.querySelectorAll('.no-print, .bbms-no-print, .bbms-sort-icon').forEach(function (el) {
            el.style.display = 'none';
        });
        rootEl.querySelectorAll('.d-none.d-print-block').forEach(function (el) {
            el.classList.remove('d-none');
            el.style.display = 'block';
        });
        rootEl.querySelectorAll('.d-none.d-print-flex').forEach(function (el) {
            el.classList.remove('d-none');
            el.style.display = 'flex';
        });
        rootEl.querySelectorAll('.bbms-scroll-table').forEach(function (el) {
            el.style.maxHeight = 'none';
            el.style.overflow = 'visible';
        });
        rootEl.querySelectorAll('.table-responsive').forEach(function (el) {
            el.style.overflow = 'visible';
        });
    }

    function addSlicedCanvasToPdf(pdf, srcCanvas, pageW, pageH, marginMm, startFreshPage) {
        const contentW = pageW - marginMm * 2;
        const maxContentH = pageH - marginMm * 2;
        const pxPerMm = srcCanvas.width / contentW;
        const pageSlicePx = Math.floor(maxContentH * pxPerMm);

        if (srcCanvas.height <= pageSlicePx + 4) {
            if (startFreshPage) pdf.addPage();
            const imgH = (srcCanvas.height / srcCanvas.width) * contentW;
            pdf.addImage(srcCanvas.toDataURL('image/png'), 'PNG', marginMm, marginMm, contentW, imgH, undefined, 'FAST');
            return;
        }

        // If a single sheet only slightly exceeds 1 page height (e.g. 9-15 rows), fit cleanly on 1 A4 page
        if (srcCanvas.height <= pageSlicePx * 1.45) {
            if (startFreshPage) pdf.addPage();
            const drawH = maxContentH;
            const drawW = (srcCanvas.width / srcCanvas.height) * drawH;
            const offsetX = marginMm + Math.max(0, (contentW - drawW) / 2);
            pdf.addImage(srcCanvas.toDataURL('image/png'), 'PNG', offsetX, marginMm, drawW, drawH, undefined, 'FAST');
            return;
        }

        let offsetY = 0;
        let pageNum = 0;
        while (offsetY < srcCanvas.height) {
            if (startFreshPage || pageNum > 0) pdf.addPage();
            const sliceH = Math.min(pageSlicePx, srcCanvas.height - offsetY);
            const sliceCanvas = document.createElement('canvas');
            sliceCanvas.width = srcCanvas.width;
            sliceCanvas.height = sliceH;
            sliceCanvas.getContext('2d').drawImage(srcCanvas, 0, offsetY, srcCanvas.width, sliceH, 0, 0, srcCanvas.width, sliceH);
            const sliceMmH = (sliceH / srcCanvas.width) * contentW;
            pdf.addImage(sliceCanvas.toDataURL('image/png'), 'PNG', marginMm, marginMm, contentW, sliceMmH, undefined, 'FAST');
            offsetY += sliceH;
            pageNum++;
        }
    }

    async function generateDocumentPdf(btn) {
        const selector = btn.getAttribute('data-doc-selector') || '.a4-sheet, .bill-sheet';
        const rawName = btn.getAttribute('data-doc-filename') || 'document.pdf';
        const pdfFilename = rawName.replace(/\.html?$/i, '') + (/\.[a-z0-9]+$/i.test(rawName.replace(/\.html?$/i, '')) ? '' : '.pdf');
        const orientation = (btn.getAttribute('data-doc-orientation') === 'landscape') ? 'landscape' : 'portrait';
        const isLandscape = orientation === 'landscape';
        const nodes = Array.from(document.querySelectorAll(selector));
        if (!nodes.length) {
            throw new Error('Document content not found');
        }

        if (typeof window.html2canvas !== 'function' || !window.jspdf || !window.jspdf.jsPDF) {
            // Fallback only if local PDF vendor libraries are missing
            const wrap = document.createElement('div');
            nodes.forEach(function (n) { wrap.appendChild(n.cloneNode(true)); });
            sanitizeCloneForPdf(wrap);
            const htmlDoc = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                + '<title>' + pdfFilename + '</title>'
                + '<style>' + collectDocumentCss() + '\nhtml,body{overflow-x:auto!important;background:#fff;padding:12px;margin:0;}\n.a4-sheet,.bill-sheet{max-width:790px;width:790px;margin:0 auto;}</style>'
                + '</head><body>' + wrap.innerHTML + '</body></html>';
            return {
                blob: new Blob([htmlDoc], { type: 'text/html;charset=utf-8' }),
                filename: pdfFilename.replace(/\.pdf$/i, '.html'),
                isPdf: false
            };
        }

        const renderW = isLandscape ? 1120 : 794;
        const winW = isLandscape ? 1180 : 840;
        const perNodePage = (btn.getAttribute('data-doc-per-page') === '1')
            || nodes.every(function (n) { return n.classList.contains('a4-sheet'); });

        const stage = document.createElement('div');
        stage.style.cssText = 'position:fixed;left:-100000px;top:0;width:' + renderW + 'px;background:#ffffff;color:#111;z-index:-1;padding:0;margin:0;';
        document.body.appendChild(stage);

        try {
            if (document.fonts && document.fonts.ready) {
                try { await document.fonts.ready; } catch (_) {}
            }

            const { jsPDF } = window.jspdf;
            const pdf = new jsPDF({ orientation: isLandscape ? 'l' : 'p', unit: 'mm', format: 'a4', compress: true });
            const pageW = pdf.internal.pageSize.getWidth();
            const pageH = pdf.internal.pageSize.getHeight();
            const marginMm = isLandscape ? 7 : 8;
            const contentW = pageW - marginMm * 2;
            const maxContentH = pageH - marginMm * 2;

            if (perNodePage) {
                for (let idx = 0; idx < nodes.length; idx++) {
                    stage.innerHTML = '';
                    const wrap = document.createElement('div');
                    wrap.style.cssText = 'width:' + renderW + 'px;background:#ffffff;padding:4px 6px;margin:0;';
                    const clone = nodes[idx].cloneNode(true);
                    clone.style.maxWidth = '100%';
                    clone.style.width = '100%';
                    clone.style.margin = '0';
                    clone.style.boxShadow = 'none';
                    wrap.appendChild(clone);
                    sanitizeCloneForPdf(wrap);
                    stage.appendChild(wrap);

                    const canvas = await window.html2canvas(wrap, {
                        scale: 2,
                        useCORS: true,
                        backgroundColor: '#ffffff',
                        width: renderW,
                        windowWidth: winW,
                        logging: false
                    });

                    if (idx > 0) pdf.addPage();
                    let drawW = contentW;
                    let drawH = (canvas.height / canvas.width) * drawW;
                    if (drawH > maxContentH) {
                        const shrink = maxContentH / drawH;
                        drawH = maxContentH;
                        drawW = drawW * shrink;
                    }
                    const offsetX = marginMm + (contentW - drawW) / 2;
                    pdf.addImage(canvas.toDataURL('image/png'), 'PNG', offsetX, marginMm, drawW, drawH, undefined, 'FAST');
                }
            } else {
                const wrap = document.createElement('div');
                wrap.className = 'bbms-pdf-capture ' + (isLandscape ? 'bbms-pdf-landscape' : 'bbms-pdf-portrait');
                wrap.style.cssText = 'width:' + renderW + 'px;background:#ffffff;padding:8px 10px;margin:0;';
                nodes.forEach(function (n, idx) {
                    const clone = n.cloneNode(true);
                    clone.style.maxWidth = '100%';
                    clone.style.width = '100%';
                    clone.style.margin = idx > 0 ? '10px 0 0 0' : '0';
                    clone.style.boxShadow = 'none';
                    wrap.appendChild(clone);
                });
                sanitizeCloneForPdf(wrap);
                stage.appendChild(wrap);

                const canvas = await window.html2canvas(wrap, {
                    scale: 2,
                    useCORS: true,
                    backgroundColor: '#ffffff',
                    width: renderW,
                    windowWidth: winW,
                    logging: false
                });
                addSlicedCanvasToPdf(pdf, canvas, pageW, pageH, marginMm, false);
            }

            return {
                blob: pdf.output('blob'),
                filename: pdfFilename,
                isPdf: true
            };
        } finally {
            stage.remove();
        }
    }

    /**
     * Try native Web Share API with files on mobile devices.
     * Returns 'shared' on success, 'aborted' if user cancelled, or 'fallback' if unsupported/failed (e.g. desktop Edge UWP dialog bug).
     */
    async function tryNativeShareFile(file, title, text) {
        const isMobileDevice = /Android|iPhone|iPad|iPod|Mobi/i.test(navigator.userAgent || '');
        if (!isMobileDevice) {
            return 'fallback';
        }
        if (!navigator.share || !navigator.canShare || !navigator.canShare({ files: [file] })) {
            return 'fallback';
        }
        try {
            await navigator.share({ files: [file], title: title, text: text });
            return 'shared';
        } catch (err) {
            return (err && err.name === 'AbortError') ? 'aborted' : 'fallback';
        }
    }

    document.addEventListener('click', async function (e) {
        const dlBtn = e.target.closest('[data-doc-download]');
        if (dlBtn) {
            e.preventDefault();
            setBtnBusy(dlBtn, true, 'Generating PDF...');
            try {
                const res = await generateDocumentPdf(dlBtn);
                triggerBlobDownload(res.blob, res.filename);
                if (window.bbmsToast) window.bbmsToast('success', 'Downloaded ' + res.filename);
            } catch (err) {
                if (window.bbmsToast) window.bbmsToast('danger', 'Could not generate PDF: ' + (err && err.message ? err.message : 'error'));
            } finally {
                setBtnBusy(dlBtn, false);
            }
            return;
        }

        const waBtn = e.target.closest('[data-doc-whatsapp]');
        if (waBtn) {
            e.preventDefault();
            const title = waBtn.getAttribute('data-share-title') || document.title;
            const text = waBtn.getAttribute('data-share-text') || '';
            const waUrl = waBtn.getAttribute('data-wa-url') || '';
            setBtnBusy(waBtn, true, 'Preparing PDF...');
            try {
                const res = await generateDocumentPdf(waBtn);
                const file = new File([res.blob], res.filename, { type: res.isPdf ? 'application/pdf' : 'text/html' });
                const shareStatus = await tryNativeShareFile(file, title, text);
                if (shareStatus === 'shared' || shareStatus === 'aborted') {
                    return;
                }
                // Desktop / fallback: download PDF & open WhatsApp so staff can drop/attach the PDF directly
                triggerBlobDownload(res.blob, res.filename);
                copyTextQuiet(text);
                if (waUrl) window.open(waUrl, '_blank', 'noopener');
                if (window.bbmsToast) {
                    window.bbmsToast('success', 'PDF downloaded (' + res.filename + '). Attach it in WhatsApp!');
                }
            } catch (err) {
                if (waUrl) window.open(waUrl, '_blank', 'noopener');
                if (window.bbmsToast) window.bbmsToast('warning', 'Opened WhatsApp text fallback (' + (err && err.message ? err.message : 'PDF error') + ')');
            } finally {
                setBtnBusy(waBtn, false);
            }
            return;
        }

        const shareBtn = e.target.closest('[data-doc-share]');
        if (shareBtn) {
            e.preventDefault();
            const title = shareBtn.getAttribute('data-share-title') || document.title;
            const text = shareBtn.getAttribute('data-share-text') || '';
            const hasDocSelector = !!shareBtn.getAttribute('data-doc-selector');
            if (hasDocSelector) {
                setBtnBusy(shareBtn, true, 'Preparing PDF...');
                try {
                    const res = await generateDocumentPdf(shareBtn);
                    const file = new File([res.blob], res.filename, { type: res.isPdf ? 'application/pdf' : 'text/html' });
                    const shareStatus = await tryNativeShareFile(file, title, text);
                    if (shareStatus === 'shared' || shareStatus === 'aborted') {
                        return;
                    }
                    triggerBlobDownload(res.blob, res.filename);
                    copyTextQuiet(text);
                    if (window.bbmsToast) {
                        window.bbmsToast('success', 'Downloaded ' + res.filename + ' and copied summary — attach/drop to share!');
                    }
                    return;
                } catch (err) {
                    if (window.bbmsToast) window.bbmsToast('warning', 'PDF fallback: ' + (err && err.message ? err.message : 'error'));
                } finally {
                    setBtnBusy(shareBtn, false);
                }
            }
            const isMobileDevice = /Android|iPhone|iPad|iPod|Mobi/i.test(navigator.userAgent || '');
            if (isMobileDevice && navigator.share) {
                navigator.share({ title: title, text: text }).catch(function () {});
                return;
            }
            copyTextQuiet(text);
            if (window.bbmsToast) window.bbmsToast('success', 'Summary copied to clipboard — ready to share!');
        }
    });

    // Global safety confirmation for all payment collection / settlement forms
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (!form || form.tagName !== 'FORM' || form.getAttribute('onsubmit')) return;
        const actionEl = form.querySelector('input[name="action"]');
        if (!actionEl) return;
        const act = String(actionEl.value || '');
        const guarded = {
            collect_khata_lumpsum: 'Collect / Receive Payment',
            collect_due_invoice: 'Collect Due Payment',
            settle_supplier_expense: 'Pay / Settle Supplier Due',
            record_payment: 'Record Payment',
            mark_lab_due_collected: 'Collect Lab Due',
            mark_lab_expense_paid: 'Mark Lab Expense Paid',
            mark_share_paid: 'Mark Ref Share Paid',
            mark_dr_share_paid: 'Mark Doctor Share Paid',
            mark_issue_share_paid: 'Mark Share Paid',
            record_owner_cash_sheet: 'Save Owner Received Cash'
        };
        if (!guarded[act]) return;

        const amtEl = form.querySelector('input[name="pay_amount"], input[name="amount"]');
        const methodEl = form.querySelector('select[name="payment_method"], input[name="payment_method"]');
        const keyEl = form.querySelector('input[name="party_key"], input[name="return_party"]');
        const lines = [guarded[act] + '?'];
        if (keyEl && keyEl.value && !/^\d+$/.test(keyEl.value)) {
            lines.push('Party: ' + keyEl.value);
        }
        if (amtEl && amtEl.value) {
            lines.push('Amount: PKR ' + amtEl.value);
        }
        if (methodEl && methodEl.value) {
            lines.push('Method: ' + methodEl.value);
        }
        lines.push('Please confirm before proceeding.');
        if (!window.confirm(lines.join('\n'))) {
            e.preventDefault();
            e.stopPropagation();
        }
    }, true);

    window.bbmsValidateBloodCompat = function (compatMap, patientBg, items, warnEl, submitBtns) {
        function fmtBg(bg) {
            const s = String(bg || '').trim().toUpperCase();
            if (!s || s === 'FFP') return s;
            return s.endsWith('-') ? s.slice(0, -1) + ' -ve' : (s.endsWith('+') ? s.slice(0, -1) + ' +ve' : s);
        }
        const pBg = String(patientBg || '').trim().toUpperCase();
        if (!pBg || pBg === 'FFP' || !compatMap || !compatMap[pBg]) {
            if (warnEl) {
                warnEl.classList.add('d-none');
                warnEl.textContent = '';
            }
            if (submitBtns && submitBtns.forEach) {
                submitBtns.forEach(function (b) { if (b) b.disabled = false; });
            }
            return true;
        }
        const allowed = (compatMap[pBg] || [pBg]).map(function (x) { return String(x).toUpperCase(); });
        const bad = [];
        (items || []).forEach(function (it) {
            const dBg = String((it && it.bg) || '').trim().toUpperCase();
            if (!dBg || dBg === 'FFP') return;
            if (allowed.indexOf(dBg) === -1) {
                bad.push((it.label || 'Unit') + ' (' + fmtBg(dBg) + ')');
            }
        });
        if (bad.length > 0) {
            const msg = 'Incompatible Blood Group! Patient (' + fmtBg(pBg) + ') cannot receive: ' + bad.join(', ')
                + '. Compatible donor groups: ' + allowed.map(fmtBg).join(', ') + '.';
            if (warnEl) {
                warnEl.textContent = msg;
                warnEl.classList.remove('d-none');
            }
            if (submitBtns && submitBtns.forEach) {
                submitBtns.forEach(function (b) { if (b) b.disabled = true; });
            }
            return false;
        }
        if (warnEl) {
            warnEl.classList.add('d-none');
            warnEl.textContent = '';
        }
        if (submitBtns && submitBtns.forEach) {
            submitBtns.forEach(function (b) { if (b) b.disabled = false; });
        }
        return true;
    };
})();
