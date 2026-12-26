/* 文章列表（art_list.html）：单条删除、批量操作浮条 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var jconfirm = $("#confirm");
    var jbatch = $("#batch_submit");
    var jbatchAction = $("#batch_action");
    var jartlist = $('#artlist');
    var jcheckall = $('.checkall');
    function artRowCheckboxes() {
        return jartlist.find('input[name="delete"]');
    }
    function selectedArtIds() {
        return artRowCheckboxes().filter(function () { return this.checked; }).map(function () { return $(this).val(); }).get();
    }
    function sendArtBatchRequest(ids, action) {
        $.xpost(xn.url('art-batch', '', true), {ids: ids.join(','), batch_action: action, safe_token: boot.safe_token}, function (code, message) {
            if (code == 0) {
                if (window.showToast) window.showToast(message || '批量操作成功', 'success');
                window.setTimeout(function () { window.location.reload(); }, 650);
            } else {
                $.alert(message);
            }
        });
    }
    function executeArtBatch(action) {
        var ids = selectedArtIds();
        if (ids.length < 1) { window.showToast(boot.msg_none_selected, 'warning'); return; }
        if (action == 'delete') {
            window.nnConfirm({
                title: '确认批量删除文章？',
                message: '已勾选 ' + ids.length + ' 篇文章，' + boot.msg_delete_confirm,
                tone: 'danger',
                confirmText: '删除所选 (' + ids.length + ')'
            }, function () {
                sendArtBatchRequest(ids, action);
            });
            return;
        }
        sendArtBatchRequest(ids, action);
    }
    jconfirm.on('click', function () { executeArtBatch('delete'); });
    jbatch.on('click', function () {
        var action = jbatchAction.val();
        if (!action) { window.showToast('请选择批量操作', 'warning'); return; }
        executeArtBatch(action);
    });
    $('body').on('click', 'a.del-one', function (e) {
        e.preventDefault();
        var aid = $(this).data('aid'), jtr = $(this).parents('tr');
        window.nnConfirm({
            title: '确认删除文章？',
            message: boot.msg_delete_confirm,
            tone: 'danger',
            confirmText: '确认删除'
        }, function () {
            $.xpost(xn.url('art-del', '', true), {aid: aid, safe_token: boot.safe_token}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast('已移入回收站', 'success');
                    jtr.fadeOut(160, function () {
                        jtr.remove();
                        syncBatchBar();
                        if (jartlist.find('tr').length === 0) window.location.reload();
                    });
                } else { $.alert(message); }
            });
        });
        return false;
    });

    /* 批量浮条联动（v6.3） */
    function syncBatchBar() {
        var ids = selectedArtIds();
        var jrows = artRowCheckboxes();
        var total = jrows.length;
        $('#batchCount').text(ids.length);
        $('#batchBar').toggleClass('show', ids.length > 0);
        jcheckall.prop('disabled', total === 0);
        jcheckall.prop('checked', total > 0 && ids.length === total);
        jcheckall.prop('indeterminate', ids.length > 0 && ids.length < total);
    }
    jartlist.on('change', 'input[name="delete"]', syncBatchBar);
    jcheckall.on('change', function () {
        if (this.disabled) return;
        artRowCheckboxes().prop('checked', this.checked);
        syncBatchBar();
    });
    $('#batch_cancel').on('click', function () {
        artRowCheckboxes().prop('checked', false);
        jcheckall.prop('checked', false).prop('indeterminate', false);
        syncBatchBar();
    });
    syncBatchBar();
})(jQuery);
