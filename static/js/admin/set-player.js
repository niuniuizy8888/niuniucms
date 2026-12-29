/* 播放器设置（set_player.html）：拖拽排序、置顶/上下移、数字校验、保存与删除 */
(function ($) {
    'use strict';

    var bootEl = document.getElementById('nnPageBoot');
    var boot = bootEl ? JSON.parse(bootEl.textContent) : {};
    var saveToken = boot.safe_token_save || '';
    var tbody = document.getElementById('playerSortBody');
    var tableEl = tbody ? tbody.closest('table') : null;
    var dirtyBadge = document.getElementById('playerDirtyBadge');
    var btnPreview = document.getElementById('btnPreviewOrder');
    var btnNormalize = document.getElementById('btnNormalizeRank');
    var btnReset = document.getElementById('btnResetOrder');
    var countBadge = document.getElementById('playerCountBadge');
    var addRankInput = document.querySelector('#formp input[name="player_rank"]');
    var liveRegion = document.getElementById('nnLivePolite');
    var supportsMoveBefore = typeof Element !== 'undefined' && 'moveBefore' in Element.prototype;
    var reduceMotionQuery = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
    var announceTimer = null;
    var saving = false;

    function prefersReducedMotion() {
        return !!(reduceMotionQuery && reduceMotionQuery.matches);
    }

    function getRows() {
        if (!tbody) return [];
        return Array.prototype.slice.call(tbody.querySelectorAll('tr.nn-player-row'));
    }

    function getRankInput(row) {
        return row ? row.querySelector('input[name="rank"]') : null;
    }

    function getRowCode(row) {
        return row ? (row.getAttribute('data-from') || '') : '';
    }

    function getRowName(row) {
        return row ? (row.getAttribute('data-name') || getRowCode(row)) : '';
    }

    function parseValidRank(raw) {
        var s = String(raw == null ? '' : raw).trim();
        if (!/^\d+$/.test(s)) return null;
        var n = parseInt(s, 10);
        if (!isFinite(n) || n < 0 || n > 999999) return null;
        return n;
    }

    function computeNextRank() {
        var rows = getRows();
        if (!rows.length) return 100;
        var max = 0;
        for (var i = 0; i < rows.length; i++) {
            var inp = getRankInput(rows[i]);
            var n = parseValidRank(inp ? inp.value : '');
            var sv = n === null ? 1000 : n;
            if (sv <= 999900 && sv > max) max = sv;
        }
        return Math.min(999999, (Math.floor(max / 10) + 1) * 10);
    }

    function syncAddModalNextRank(serverNextRank) {
        if (!addRankInput) return;
        var next = (typeof serverNextRank === 'number' && isFinite(serverNextRank) && serverNextRank >= 0 && serverNextRank <= 999999)
            ? serverNextRank
            : computeNextRank();
        addRankInput.value = String(next);
    }

    function announce(text) {
        if (!liveRegion || !text) return;
        clearTimeout(announceTimer);
        liveRegion.textContent = '';
        announceTimer = setTimeout(function () {
            liveRegion.textContent = text;
        }, 80);
    }

    function moveNode(parent, node, refNode) {
        if (!parent || !node) return;
        if (supportsMoveBefore) {
            try {
                parent.moveBefore(node, refNode || null);
                return;
            } catch (err) {
                // 降级为标准 DOM 移动
            }
        }
        if (refNode) {
            refNode.before(node);
        } else {
            parent.append(node);
        }
    }

    function reorderRows(orderedRows, useTransition, onAfterMove) {
        if (!tbody || !orderedRows || !orderedRows.length) {
            if (typeof onAfterMove === 'function') onAfterMove();
            return;
        }
        var apply = function () {
            for (var i = 0; i < orderedRows.length; i++) {
                moveNode(tbody, orderedRows[i], null);
            }
            if (typeof onAfterMove === 'function') onAfterMove();
        };
        if (useTransition && !prefersReducedMotion() && orderedRows.length <= 150) {
            var vt = null;
            tbody.classList.add('is-vt-sorting');
            try {
                if (typeof tbody.startViewTransition === 'function') {
                    vt = tbody.startViewTransition(apply);
                } else if (typeof document.startViewTransition === 'function') {
                    vt = document.startViewTransition(apply);
                }
            } catch (err) {
                vt = null;
            }
            if (vt) {
                if (vt.finished && typeof vt.finished.finally === 'function') {
                    vt.finished.finally(function () {
                        tbody.classList.remove('is-vt-sorting');
                    });
                } else {
                    tbody.classList.remove('is-vt-sorting');
                }
                return;
            }
            tbody.classList.remove('is-vt-sorting');
        }
        apply();
    }

    function captureRects(rows) {
        var map = new Map();
        for (var i = 0; i < rows.length; i++) {
            map.set(rows[i], rows[i].getBoundingClientRect());
        }
        return map;
    }

    function finishRowAnimations(rows) {
        for (var i = 0; i < rows.length; i++) {
            if (typeof rows[i].getAnimations === 'function') {
                rows[i].getAnimations().forEach(function (anim) { anim.finish(); });
            }
        }
    }

    function flipAnimate(rows, beforeRects, opts) {
        if (prefersReducedMotion() || !rows.length || typeof rows[0].animate !== 'function') return;
        var movedRow = opts && opts.movedRow;
        var movedStartRect = opts && opts.movedStartRect;
        var scrollDy = (opts && opts.scrollDy) || 0;
        for (var i = 0; i < rows.length; i++) {
            var row = rows[i];
            var fromRect = (row === movedRow && movedStartRect) ? movedStartRect : beforeRects.get(row);
            if (!fromRect) continue;
            var toRect = row.getBoundingClientRect();
            var dx = fromRect.left - toRect.left;
            var dy = fromRect.top - toRect.top + (row === movedRow ? 0 : scrollDy);
            if (Math.abs(dx) < 0.5 && Math.abs(dy) < 0.5) continue;
            row.animate(
                [
                    { translate: dx + 'px ' + dy + 'px' },
                    { translate: '0px 0px' }
                ],
                {
                    duration: row === movedRow ? 220 : 180,
                    easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)'
                }
            );
        }
    }

    function snapshotSavedState() {
        return getRows().map(function (row) {
            var input = getRankInput(row);
            return {
                from: getRowCode(row),
                rank: input ? String(input.getAttribute('data-old-rank') || input.value) : '1000'
            };
        });
    }

    var savedSnapshot = snapshotSavedState();

    function isDirty() {
        var rows = getRows();
        if (rows.length !== savedSnapshot.length) return true;
        for (var i = 0; i < rows.length; i++) {
            var input = getRankInput(rows[i]);
            var curRank = input ? String(input.value).trim() : '';
            if (getRowCode(rows[i]) !== savedSnapshot[i].from || curRank !== String(savedSnapshot[i].rank)) {
                return true;
            }
        }
        return false;
    }

    function syncRowUI() {
        var rows = getRows();
        var total = rows.length;
        if (countBadge) {
            countBadge.textContent = '共 ' + total + ' 个';
        }
        for (var i = 0; i < total; i++) {
            var row = rows[i];
            var posEl = row.querySelector('.nn-player-pos');
            if (posEl) {
                posEl.textContent = String(i + 1);
                posEl.classList.toggle('is-first', i === 0);
            }
            var firstTag = row.querySelector('.nn-player-first-tag');
            if (firstTag) {
                firstTag.hidden = (i !== 0);
            }
            var btnTop = row.querySelector('[data-move="top"]');
            var btnUp = row.querySelector('[data-move="up"]');
            var btnDown = row.querySelector('[data-move="down"]');
            if (btnTop) btnTop.disabled = saving || (i === 0);
            if (btnUp) btnUp.disabled = saving || (i === 0);
            if (btnDown) btnDown.disabled = saving || (i === total - 1);
        }
        var dirty = isDirty();
        if (dirtyBadge) dirtyBadge.hidden = !dirty;
        if (btnReset) btnReset.hidden = !dirty;
    }

    function setSavingState(isSaving) {
        saving = isSaving;
        $('button.rank').prop('disabled', isSaving);
        if (btnPreview) btnPreview.disabled = isSaving;
        if (btnNormalize) btnNormalize.disabled = isSaving;
        if (btnReset) btnReset.disabled = isSaving;
        if (tableEl) tableEl.classList.toggle('is-saving', isSaving);
        var rows = getRows();
        for (var i = 0; i < rows.length; i++) {
            var inp = getRankInput(rows[i]);
            if (inp) inp.disabled = isSaving;
            var handle = rows[i].querySelector('.nn-drag-handle');
            if (handle) handle.disabled = isSaving;
        }
        syncRowUI();
    }

    function assignSequentialRanks() {
        var rows = getRows();
        for (var i = 0; i < rows.length; i++) {
            var input = getRankInput(rows[i]);
            if (input) {
                input.value = String((i + 1) * 10);
                input.classList.remove('is-invalid');
                input.removeAttribute('aria-invalid');
            }
        }
    }

    function validateAllInputs(focusFirstInvalid) {
        var rows = getRows();
        var firstBad = null;
        for (var i = 0; i < rows.length; i++) {
            var input = getRankInput(rows[i]);
            if (!input) continue;
            var ok = parseValidRank(input.value) !== null;
            input.classList.toggle('is-invalid', !ok);
            if (ok) {
                input.removeAttribute('aria-invalid');
            } else {
                input.setAttribute('aria-invalid', 'true');
                if (!firstBad) firstBad = input;
            }
        }
        if (firstBad && focusFirstInvalid) {
            firstBad.focus();
            firstBad.select();
        }
        return !firstBad;
    }

    function computeSortedRowsByMap(rankByCode) {
        var rows = getRows();
        var indexed = rows.map(function (row, idx) {
            var raw = rankByCode ? rankByCode[getRowCode(row)] : (getRankInput(row) ? getRankInput(row).value : '');
            var n = parseValidRank(raw);
            return { row: row, rank: n === null ? 1000 : n, idx: idx };
        });
        indexed.sort(function (a, b) {
            return a.rank !== b.rank ? (a.rank - b.rank) : (a.idx - b.idx);
        });
        return indexed.map(function (item) { return item.row; });
    }

    /* ---------- 按钮移动（置顶 / 上移 / 下移） ---------- */
    if (tbody) {
        tbody.addEventListener('click', function (e) {
            if (saving) return;
            var btn = e.target.closest('.nn-move-btn');
            if (!btn || btn.disabled) return;
            var row = btn.closest('tr.nn-player-row');
            if (!row) return;
            var rows = getRows();
            var idx = rows.indexOf(row);
            if (idx < 0) return;

            var dir = btn.getAttribute('data-move');
            var refNode = null;
            var targetIdx = idx;
            if (dir === 'top') {
                if (idx === 0) return;
                refNode = rows[0];
                targetIdx = 0;
            } else if (dir === 'up') {
                if (idx === 0) return;
                refNode = rows[idx - 1];
                targetIdx = idx - 1;
            } else if (dir === 'down') {
                if (idx >= rows.length - 1) return;
                refNode = rows[idx + 2] || null;
                targetIdx = idx + 1;
            } else {
                return;
            }

            finishRowAnimations(rows);
            var beforeRects = captureRects(rows);
            var beforeScrollY = window.scrollY;
            moveNode(tbody, row, refNode);
            row.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            var scrollDy = window.scrollY - beforeScrollY;
            assignSequentialRanks();
            syncRowUI();

            // 边界按钮禁用后把焦点平稳转移到同行可用方向按钮
            var focusTarget = btn;
            if (btn.disabled) {
                focusTarget = (dir === 'down')
                    ? (row.querySelector('[data-move="up"]') || row.querySelector('.nn-drag-handle'))
                    : (row.querySelector('[data-move="down"]') || row.querySelector('.nn-drag-handle'));
            }
            if (focusTarget && typeof focusTarget.focus === 'function') {
                focusTarget.focus({ preventScroll: true });
            }

            flipAnimate(getRows(), beforeRects, { scrollDy: scrollDy });
            announce('已将「' + getRowName(row) + '」移至第 ' + (targetIdx + 1) + ' 位，序号已整理，请点击保存排序');
        });

        /* ---------- 手动数字输入监听 ---------- */
        tbody.addEventListener('input', function (e) {
            if (saving) return;
            var input = e.target.closest('input[name="rank"]');
            if (!input) return;
            var ok = parseValidRank(input.value) !== null;
            input.classList.toggle('is-invalid', !ok);
            if (ok) {
                input.removeAttribute('aria-invalid');
            } else {
                input.setAttribute('aria-invalid', 'true');
            }
            syncRowUI();
        });

        tbody.addEventListener('keydown', function (e) {
            if (saving) return;
            if (e.key === 'Enter' && e.target.matches('input[name="rank"]')) {
                e.preventDefault();
                if (btnPreview) btnPreview.click();
            }
        });

        tbody.addEventListener('focusin', function (e) {
            if (dragState) return;
            var target = e.target;
            if (!target || typeof target.matches !== 'function' || !target.matches(':focus-visible')) return;
            var row = target.closest('tr.nn-player-row');
            if (!row) return;
            if (typeof row.getAnimations === 'function' && row.getAnimations().length > 0) return;
            row.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        });
    }

    /* ---------- 指针拖拽排序（Modern Web Guidance: 专用手柄 + 指针捕获 + 落点标记 + moveBefore + FLIP） ---------- */
    var dragState = null;

    function clearDropMarker() {
        if (!tbody) return;
        tbody.removeAttribute('data-drop');
        tbody.style.removeProperty('--drop-x');
        tbody.style.removeProperty('--drop-y');
        tbody.style.removeProperty('--drop-w');
        tbody.style.removeProperty('--drop-h');
    }

    function updateDropSpot(clientY) {
        if (!dragState || !tbody) return;
        var rows = getRows();
        var dragged = dragState.row;
        var siblings = rows.filter(function (r) { return r !== dragged; });
        var tbodyRect = tbody.getBoundingClientRect();
        var clampedY = Math.max(tbodyRect.top, Math.min(tbodyRect.bottom, clientY));

        var refNode = null;
        for (var i = 0; i < siblings.length; i++) {
            var rect = siblings[i].getBoundingClientRect();
            var mid = rect.top + rect.height / 2;
            if (clampedY < mid) {
                refNode = siblings[i];
                break;
            }
        }
        dragState.refNode = refNode;

        // 落点就在当前原槽位时不显示落点线
        var nextSib = dragged.nextElementSibling;
        if (refNode === nextSib) {
            clearDropMarker();
            return;
        }

        var markerY;
        if (refNode) {
            var nextRect = refNode.getBoundingClientRect();
            var prevEl = refNode.previousElementSibling;
            if (prevEl === dragged) prevEl = prevEl.previousElementSibling;
            if (prevEl && prevEl.matches('tr.nn-player-row')) {
                markerY = (prevEl.getBoundingClientRect().bottom + nextRect.top) / 2;
            } else {
                markerY = nextRect.top;
            }
        } else if (siblings.length > 0) {
            markerY = siblings[siblings.length - 1].getBoundingClientRect().bottom;
        } else {
            clearDropMarker();
            return;
        }

        tbody.setAttribute('data-drop', '');
        tbody.style.setProperty('--drop-x', Math.round(tbodyRect.left) + 'px');
        tbody.style.setProperty('--drop-y', Math.round(markerY) + 'px');
        tbody.style.setProperty('--drop-w', Math.round(tbodyRect.width) + 'px');
        tbody.style.setProperty('--drop-h', '2px');
    }

    function autoScrollLoop(ts) {
        if (!dragState) return;
        var dt = dragState.lastFrameTs ? Math.min(64, ts - dragState.lastFrameTs) : 16;
        dragState.lastFrameTs = ts;

        var headerEl = document.querySelector('.app-header');
        var topBound = headerEl ? headerEl.getBoundingClientRect().bottom : 0;
        var bottomBound = window.innerHeight;
        var zone = Math.min(72, Math.max(36, dragState.rowHeight));
        var speed = 0;

        if (dragState.lastClientY < topBound + zone) {
            var ratioUp = Math.min(2, (topBound + zone - dragState.lastClientY) / zone);
            speed = -ratioUp * 0.55 * dt;
        } else if (dragState.lastClientY > bottomBound - zone) {
            var ratioDown = Math.min(2, (dragState.lastClientY - (bottomBound - zone)) / zone);
            speed = ratioDown * 0.55 * dt;
        }

        if (speed !== 0) {
            // 显式走 instant 滚动（配合 html.nn-player-dragging 关闭全局 smooth），确保每帧立即同步落点线
            try {
                window.scrollBy({ top: speed, left: 0, behavior: 'instant' });
            } catch (err) {
                window.scrollBy(0, speed);
            }
            var dy = (dragState.lastClientY - dragState.startClientY) + (window.scrollY - dragState.startScrollY);
            dragState.row.style.translate = '0px ' + dy + 'px';
            updateDropSpot(dragState.lastClientY);
        }
        dragState.rafId = requestAnimationFrame(autoScrollLoop);
    }

    function endDrag(commit, cancelledByEsc) {
        if (!dragState) return;
        var state = dragState;
        dragState = null;

        if (state.rafId) cancelAnimationFrame(state.rafId);
        document.documentElement.classList.remove('nn-player-dragging');
        clearDropMarker();

        try {
            if (state.handle.hasPointerCapture && state.handle.hasPointerCapture(state.pointerId)) {
                state.handle.releasePointerCapture(state.pointerId);
            }
        } catch (err) {
            // 忽略已释放的指针捕获
        }

        var row = state.row;
        var releasedRect = row.getBoundingClientRect();
        var moved = commit && state.refNode !== row.nextElementSibling;
        var rows = getRows();
        var beforeRects = captureRects(rows);

        row.classList.remove('is-dragging');
        row.style.removeProperty('translate');

        if (moved) {
            finishRowAnimations(rows);
            var beforeScrollY = window.scrollY;
            moveNode(tbody, row, state.refNode);
            row.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            var scrollDy = window.scrollY - beforeScrollY;
            assignSequentialRanks();
            syncRowUI();
            var newRows = getRows();
            var newPos = newRows.indexOf(row) + 1;
            flipAnimate(newRows, beforeRects, { movedRow: row, movedStartRect: releasedRect, scrollDy: scrollDy });
            announce('已将「' + getRowName(row) + '」拖至第 ' + newPos + ' 位，序号已整理，请点击保存排序');
        } else {
            if (cancelledByEsc) {
                row.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                announce('已取消「' + getRowName(row) + '」的拖拽排序');
            }
            flipAnimate([row], beforeRects, { movedRow: row, movedStartRect: releasedRect });
        }

        if (state.handle && typeof state.handle.focus === 'function') {
            state.handle.focus({ preventScroll: true });
        }
    }

    if (tbody) {
        tbody.addEventListener('pointerdown', function (e) {
            if (saving) return;
            var handle = e.target.closest('.nn-drag-handle');
            if (!handle || handle.disabled || e.button !== 0 || dragState) return;
            var row = handle.closest('tr.nn-player-row');
            if (!row || getRows().length < 2) return;

            e.preventDefault();
            finishRowAnimations([row]);
            if (handle.setPointerCapture) {
                try { handle.setPointerCapture(e.pointerId); } catch (err) {}
            }

            dragState = {
                pointerId: e.pointerId,
                handle: handle,
                row: row,
                rowHeight: row.getBoundingClientRect().height || 48,
                startClientY: e.clientY,
                lastClientY: e.clientY,
                startScrollY: window.scrollY,
                refNode: row.nextElementSibling,
                rafId: 0,
                lastFrameTs: 0
            };

            document.documentElement.classList.add('nn-player-dragging');
            row.classList.add('is-dragging');
            row.style.translate = '0px 0px';
            updateDropSpot(e.clientY);
            dragState.rafId = requestAnimationFrame(autoScrollLoop);
        });

        document.addEventListener('pointermove', function (e) {
            if (!dragState || e.pointerId !== dragState.pointerId) return;
            dragState.lastClientY = e.clientY;
            var dy = (e.clientY - dragState.startClientY) + (window.scrollY - dragState.startScrollY);
            dragState.row.style.translate = '0px ' + dy + 'px';
            updateDropSpot(e.clientY);
        });

        document.addEventListener('pointerup', function (e) {
            if (!dragState || e.pointerId !== dragState.pointerId) return;
            endDrag(true, false);
        });

        document.addEventListener('pointercancel', function (e) {
            if (!dragState || e.pointerId !== dragState.pointerId) return;
            endDrag(false, false);
        });

        tbody.addEventListener('lostpointercapture', function (e) {
            if (!dragState || e.pointerId !== dragState.pointerId) return;
            endDrag(false, false);
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && dragState) {
                e.preventDefault();
                endDrag(false, true);
            }
        });
    }

    /* ---------- 顶部快捷工具：按序号预览 / 整理序号 / 还原 ---------- */
    if (btnPreview) {
        btnPreview.addEventListener('click', function () {
            if (saving) return;
            if (!validateAllInputs(true)) {
                if (window.showToast) window.showToast('请先修正标红的排序值（0～999999 的整数）', 'warning');
                return;
            }
            var ordered = computeSortedRowsByMap(null);
            reorderRows(ordered, true, function () {
                syncRowUI();
                announce('已按排序值从小到大预览排列，共 ' + ordered.length + ' 项');
            });
            if (window.showToast) window.showToast('已按排序值从小到大预览排列', 'info', 1600);
        });
    }

    if (btnNormalize) {
        btnNormalize.addEventListener('click', function () {
            if (saving) return;
            if (!validateAllInputs(true)) {
                if (window.showToast) window.showToast('请先修正标红的排序值（0～999999 的整数）', 'warning');
                return;
            }
            var ordered = computeSortedRowsByMap(null);
            reorderRows(ordered, true, function () {
                assignSequentialRanks();
                syncRowUI();
                announce('已整理为 10 递增序号，共 ' + ordered.length + ' 项，请点击保存排序');
            });
            if (window.showToast) window.showToast('已整理为 10、20、30…，请点击「保存排序」生效', 'info', 2200);
        });
    }

    if (btnReset) {
        btnReset.addEventListener('click', function () {
            if (saving) return;
            var rowsByCode = {};
            getRows().forEach(function (row) { rowsByCode[getRowCode(row)] = row; });
            var snapByCode = {};
            var restored = [];
            for (var i = 0; i < savedSnapshot.length; i++) {
                var snap = savedSnapshot[i];
                var r = rowsByCode[snap.from];
                if (!r) continue;
                snapByCode[snap.from] = snap;
                restored.push(r);
            }
            reorderRows(restored, true, function () {
                for (var j = 0; j < restored.length; j++) {
                    var row = restored[j];
                    var s = snapByCode[getRowCode(row)];
                    var input = getRankInput(row);
                    if (input && s) {
                        input.value = s.rank;
                        input.classList.remove('is-invalid');
                        input.removeAttribute('aria-invalid');
                    }
                }
                syncRowUI();
                announce('已还原为上次保存的播放器排序');
            });
            if (window.showToast) window.showToast('已还原上次保存的排序', 'info', 1600);
        });
    }

    /* ---------- 删除与保存排序 ---------- */
    var body = $('body');
    body.on('click', 'a.delete', function (e) {
        e.preventDefault();
        if (saving) return false;
        var $el = $(this), href = $el.data('href'), $tr = $el.closest('tr');
        var name = $tr.attr('data-name') || '该播放器';
        window.nnConfirm({
            title: '确认删除播放器「' + name + '」？',
            message: '删除后绑定该播放源编码的视频可能无法正常解析播放，确定删除吗？',
            tone: 'danger',
            confirmText: '确认删除'
        }, function () {
            $.xpost(href, { type: 0, safe_token: saveToken }, function (code, message, res) {
                if (res && res.safe_token_save) {
                    saveToken = String(res.safe_token_save);
                }
                if (code == 0) {
                    var delCode = $tr.attr('data-from') || '';
                    if (window.showToast) window.showToast('播放器已删除', 'success');
                    $tr.fadeOut(160, function () {
                        $tr.remove();
                        savedSnapshot = savedSnapshot.filter(function (item) { return item.from !== delCode; });
                        if (getRows().length === 0) {
                            window.location.reload();
                        } else {
                            syncAddModalNextRank(res && typeof res.next_rank === 'number' ? res.next_rank : null);
                            syncRowUI();
                        }
                    });
                } else {
                    $.alert(message);
                }
            });
        });
        return false;
    });

    body.on('click', 'button.rank', function () {
        if (saving) return;
        if (!validateAllInputs(true)) {
            if (window.showToast) {
                window.showToast('排序值必须为 0～999999 的整数，请修正标红项后再保存', 'warning');
            } else {
                $.alert('排序值必须为 0～999999 的整数');
            }
            return;
        }
        var rows = getRows();
        if (!rows.length) return;

        var rankarr = [];
        var submittedByCode = {};
        for (var i = 0; i < rows.length; i++) {
            var input = getRankInput(rows[i]);
            var id = getRowCode(rows[i]);
            var oldrank = parseInt(input.getAttribute('data-old-rank'), 10);
            var rank = parseValidRank(input.value);
            rankarr.push({ id: id, oldrank: isNaN(oldrank) ? 0 : oldrank, rank: rank });
            submittedByCode[id] = String(rank);
        }

        setSavingState(true);

        $.xpost(xn.url('set-player', '', true), { type: 2, data: rankarr, safe_token: saveToken }, function (code, message, res) {
            if (res && res.safe_token_save) {
                saveToken = String(res.safe_token_save);
            }
            if (code == 0) {
                // 按服务端权威顺序（或本次提交值升序兜底）原地重排 DOM，所有状态更新放进 View Transition 回调内原子落位
                var orderedRows;
                if (res && Array.isArray(res.order) && res.order.length) {
                    var rowMap = {};
                    getRows().forEach(function (r) { rowMap[getRowCode(r)] = r; });
                    orderedRows = [];
                    res.order.forEach(function (k) {
                        var sk = String(k);
                        if (rowMap[sk]) {
                            orderedRows.push(rowMap[sk]);
                            delete rowMap[sk];
                        }
                    });
                    Object.keys(rowMap).forEach(function (k) { orderedRows.push(rowMap[k]); });
                } else {
                    orderedRows = computeSortedRowsByMap(submittedByCode);
                }

                var editHiddens = document.querySelectorAll('input[name="player_edit"]');
                reorderRows(orderedRows, true, function () {
                    for (var i = 0; i < orderedRows.length; i++) {
                        var r = orderedRows[i];
                        var rCode = getRowCode(r);
                        var inp = getRankInput(r);
                        var committed = Object.prototype.hasOwnProperty.call(submittedByCode, rCode)
                            ? submittedByCode[rCode]
                            : (inp ? String(parseValidRank(inp.value)) : '1000');
                        if (inp) {
                            inp.value = committed;
                            inp.setAttribute('data-old-rank', committed);
                            inp.classList.remove('is-invalid');
                            inp.removeAttribute('aria-invalid');
                        }
                        // 同步更新对应编辑弹窗里的排序值，避免不刷新点「编辑」看到旧数字
                        for (var j = 0; j < editHiddens.length; j++) {
                            if (editHiddens[j].value === rCode && editHiddens[j].form) {
                                var modalRank = editHiddens[j].form.querySelector('input[name="player_rank"]');
                                if (modalRank) modalRank.value = committed;
                            }
                        }
                    }
                    syncAddModalNextRank(res && typeof res.next_rank === 'number' ? res.next_rank : null);
                    savedSnapshot = snapshotSavedState();
                    setSavingState(false);
                    announce('播放器排序已保存，前台线路已同步按新顺序展示');
                });

                if (window.showToast) {
                    window.showToast('排序已保存，前台播放线路已同步生效', 'success', 2600);
                } else {
                    $.alert(message);
                }
            } else {
                setSavingState(false);
                $.alert(message);
            }
        });
    });

    syncRowUI();
})(jQuery);
