/* 分类列表（cate_list.html）：添加、排序、删除、清空分类 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var cateCount = boot.cate_total;
    var vodCount  = boot.vod_total;
    var artCount  = boot.art_total;
    var safeToken = boot.safe_token;

    function emptyTableHtml() {
        return '<tr id="cateEmptyRow"><td colspan="7"><div class="empty-state">' +
            '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>' +
            '<h4>暂无栏目分类</h4>' +
            '<p class="text-muted mb-3">您可以手动添加分类，或一键导入标准影视/文章栏目结构</p>' +
            '<div class="d-flex justify-content-center gap-2">' +
            '<button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#cate-post">+ 添加分类</button>' +
            '<button type="button" class="btn btn-secondary btn-sm" data-setup-kind="template" data-setup-key="v">导入影视分类</button>' +
            '</div></div></td></tr>';
    }

    function updateCateCountUI(nextCount) {
        cateCount = Math.max(0, nextCount);
        $('#cateTotalBadge').text('共 ' + cateCount + ' 项');
        $('#ccImpactCate').text(cateCount);
        var btnClear = document.getElementById('btnOpenCateClear');
        if (btnClear) {
            btnClear.disabled = (cateCount === 0);
            btnClear.title = cateCount === 0 ? '当前暂无分类可清空' : '';
        }
        if (cateCount === 0) {
            $('#cateTableBody').html(emptyTableHtml());
            $('#cateRankFooter').hide();
            $('#cateCreateParent').html('<option value="0" selected>顶级分类</option>');
        }
    }

    /* 1. 添加分类（AJAX 无刷新提交） */
    var jformCreate = $('#formp');
    jformCreate.on('submit', function () {
        var jbtn = $('#submitp');
        jformCreate.find('.is-invalid').removeClass('is-invalid');
        jbtn.button('loading');
        $.xpost(jformCreate.attr('action'), jformCreate.serialize(), function (code, message) {
            if (code == 0) {
                var modalEl = document.getElementById('cate-post');
                if (modalEl && window.bootstrap && bootstrap.Modal) {
                    var inst = bootstrap.Modal.getInstance(modalEl);
                    if (inst) inst.hide();
                }
                if (window.showToast) window.showToast('分类创建成功', 'success', 1800);
                setTimeout(function () { window.location.reload(); }, 450);
            } else {
                jbtn.button('reset');
                if (typeof code === 'string' && jformCreate.find('[name="' + code + '"]').length) {
                    jformCreate.find('[name="' + code + '"]').fieldAlert(message);
                } else {
                    $.alert(message);
                }
            }
        });
        return false;
    });

    /* 2. 保存排序 */
    var jform = $('#form');
    jform.on('submit', function () {
        var jsubmit = $('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message) {
            if (code == 0) {
                if (window.showToast) window.showToast(message || '排序已保存', 'success', 1800);
                setTimeout(function () { window.location.reload(); }, 500);
            } else {
                jsubmit.button('reset');
                $.alert(message);
            }
        });
        return false;
    });

    /* 3. 单条删除（带轻量确认模态框 + Toast 提示） */
    $('#cateTableBody').on('click', 'a.delete', function (e) {
        e.preventDefault();
        var jthis = $(this);
        var href = jthis.data('href');
        var jtr = jthis.closest('tr');
        var cateName = jtr.attr('data-cate-name') || '该分类';
        $.modal('warning', '删除分类确认', '确定要删除分类「' + cateName + '」吗？若该分类下仍有视频或子分类将无法直接删除。', {
            confirmText: '确认删除',
            onConfirm: function () {
                $.xpost(href, { safe_token: safeToken }, function (code, message) {
                    if (code == 0) {
                        jtr.fadeOut(160, function () {
                            jtr.remove();
                            updateCateCountUI(cateCount - 1);
                        });
                        if (window.showToast) window.showToast('已删除分类「' + cateName + '」', 'success', 2200);
                    } else {
                        $.alert(message);
                    }
                });
            }
        });
        return false;
    });

    /* 4. 清空全部分类（原生 <dialog> 二次确认 + 原地回执，不跳离当前页面） */
    var clearDlg = document.getElementById('cateClearDialog');
    var doneDlg  = document.getElementById('cateClearDoneDialog');
    var clearInput = document.getElementById('cateClearInput');
    var clearHint  = document.getElementById('cateClearHint');
    var btnConfirmClear = document.getElementById('btnConfirmCateClear');
    var btnOpenClear = document.getElementById('btnOpenCateClear');

    $(document).on('click', '[data-dialog-close]', function () {
        var targetId = $(this).attr('data-dialog-close');
        var dlg = document.getElementById(targetId);
        if (dlg && typeof dlg.close === 'function') dlg.close();
    });

    [clearDlg, doneDlg].forEach(function (dlg) {
        if (!dlg) return;
        dlg.addEventListener('close', function () { dlg.returnValue = ''; });
    });

    if (clearInput && btnConfirmClear) {
        clearInput.addEventListener('input', function () {
            var matched = clearInput.value.replace(/\s+/g, '') === '清空';
            btnConfirmClear.disabled = !matched;
            if (matched) clearHint.textContent = '';
        });
    }

    if (btnOpenClear && clearDlg) {
        btnOpenClear.addEventListener('click', function () {
            if (cateCount <= 0) {
                if (window.showToast) window.showToast('当前暂无分类，无需清空', 'info');
                return;
            }
            clearInput.value = '';
            clearHint.textContent = '';
            btnConfirmClear.disabled = true;
            $(btnConfirmClear).button('reset');
            $('#ccImpactCate').text(cateCount);
            $('#ccImpactVod').text(vodCount);
            $('#ccImpactArt').text(artCount);
            if (typeof clearDlg.showModal === 'function') {
                clearDlg.showModal();
            }
        });
    }

    $('#cateClearForm').on('submit', function (e) {
        e.preventDefault();
        if (!clearInput || clearInput.value.replace(/\s+/g, '') !== '清空') {
            if (clearHint) clearHint.textContent = '请准确输入「清空」两个字后再执行';
            if (clearInput) clearInput.focus();
            return false;
        }
        var postUrl = btnOpenClear ? btnOpenClear.getAttribute('data-clear-url') : '';
        var delTok  = btnOpenClear ? btnOpenClear.getAttribute('data-clear-token') : '';
        var jbtn = $(btnConfirmClear);
        jbtn.button('loading');

        $.xpost(postUrl, { safe_token: delTok, force: 1 }, function (code, message, res) {
            jbtn.button('reset');
            if (code == 0) {
                if (clearDlg && clearDlg.open) clearDlg.close();
                var clearedNum = (res && typeof res.cleared === 'number') ? res.cleared : cateCount;
                var backupFile = (res && res.backup) ? String(res.backup) : '';
                updateCateCountUI(0);
                $('#ccDoneSummary').text(
                    clearedNum > 0
                        ? ('已成功清空 ' + clearedNum + ' 个分类，采集绑定与前台页面缓存已同步刷新。')
                        : (message || '当前分类表已为空。')
                );
                var backupSec = document.getElementById('ccBackupSection');
                if (backupFile) {
                    if (backupSec) backupSec.hidden = false;
                    $('#ccBackupPath').text(backupFile);
                } else if (backupSec) {
                    backupSec.hidden = true;
                }
                if (doneDlg && typeof doneDlg.showModal === 'function') {
                    doneDlg.showModal();
                } else if (window.showToast) {
                    window.showToast(message || '分类已清空', 'success', 3500);
                }
            } else {
                clearHint.textContent = String(message || '清空失败，请刷新页面后重试');
            }
        });
        return false;
    });

    $('#btnCopyBackupPath').on('click', function () {
        var btn = this;
        var text = $('#ccBackupPath').text();
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () {
                btn.textContent = '已复制';
                setTimeout(function () { btn.textContent = '复制路径'; }, 1600);
            }).catch(function () {});
        }
    });

    $('#btnDoneAddCate').on('click', function () {
        if (doneDlg && doneDlg.open) doneDlg.close();
        var modalEl = document.getElementById('cate-post');
        if (modalEl && window.bootstrap && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    });

    $('#btnDoneImportCate').on('click', function () {
        if (doneDlg && doneDlg.open) doneDlg.close();
        var trigger = document.querySelector('[data-setup-kind="template"][data-setup-key="v"]');
        if (trigger) trigger.click();
    });
})(jQuery);
