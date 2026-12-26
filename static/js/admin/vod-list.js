/* 视频列表（vod_list.html）：单条删除、批量操作浮条 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    $('.mod-button button').each(function () {
        var modal_url = $(this).attr('data-modal-url');
        if (url_rewrite_on < 2) $(this).attr('data-modal-url', '../' + modal_url);
    });

    var jconfirm = $("#confirm");
    var jbatch = $("#batch_submit");
    var jbatchAction = $("#batch_action");
    var jvodlist = $('#vodlist');
    var jcheckall = $('.checkall');
    function vodRowCheckboxes() {
        return jvodlist.find('input[name="delete"]');
    }
    function selectedVodIds() {
        return vodRowCheckboxes().filter(function () { return this.checked; }).map(function () { return $(this).val(); }).get();
    }
    function sendVodBatchRequest(ids, action) {
        $.xpost(xn.url('vod-batch', '', true), {ids: ids.join(','), batch_action: action, safe_token: boot.safe_token}, function (code, message) {
            if (code == 0) {
                if (window.showToast) window.showToast(message || '批量操作成功', 'success');
                window.setTimeout(function () { window.location.reload(); }, 650);
            } else {
                $.alert(message);
            }
        });
    }
    function executeVodBatch(action) {
        var ids = selectedVodIds();
        if (ids.length < 1) { window.showToast(boot.msg_none_selected, 'warning'); return; }
        if (action == 'delete') {
            window.nnConfirm({
                title: '确认批量删除视频？',
                message: '已勾选 ' + ids.length + ' 部视频，' + boot.msg_delete_confirm,
                tone: 'danger',
                confirmText: '删除所选 (' + ids.length + ')'
            }, function () {
                sendVodBatchRequest(ids, action);
            });
            return;
        }
        sendVodBatchRequest(ids, action);
    }
    jconfirm.on('click', function () { executeVodBatch('delete'); });
    jbatch.on('click', function () {
        var action = jbatchAction.val();
        if (!action) { window.showToast('请选择批量操作', 'warning'); return; }
        executeVodBatch(action);
    });
    $('body').on('click', 'a.del-one', function (e) {
        e.preventDefault();
        var vid = $(this).data('vid'), jtr = $(this).parents('tr');
        window.nnConfirm({
            title: '确认删除视频？',
            message: boot.msg_delete_confirm,
            tone: 'danger',
            confirmText: '确认删除'
        }, function () {
            $.xpost(xn.url('vod-del', '', true), {vid: vid, safe_token: boot.safe_token}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast('已移入回收站', 'success');
                    jtr.fadeOut(160, function () {
                        jtr.remove();
                        syncBatchBar();
                        if (jvodlist.find('tr').length === 0) window.location.reload();
                    });
                } else { $.alert(message); }
            });
        });
        return false;
    });

    /* 批量浮条联动（v6.3） */
    function syncBatchBar() {
        var ids = selectedVodIds();
        var jrows = vodRowCheckboxes();
        var total = jrows.length;
        $('#batchCount').text(ids.length);
        $('#batchBar').toggleClass('show', ids.length > 0);
        jcheckall.prop('disabled', total === 0);
        jcheckall.prop('checked', total > 0 && ids.length === total);
        jcheckall.prop('indeterminate', ids.length > 0 && ids.length < total);
    }
    jvodlist.on('change', 'input[name="delete"]', syncBatchBar);
    jcheckall.on('change', function () {
        if (this.disabled) return;
        vodRowCheckboxes().prop('checked', this.checked);
        syncBatchBar();
    });
    $('#batch_cancel').on('click', function () {
        vodRowCheckboxes().prop('checked', false);
        jcheckall.prop('checked', false).prop('indeterminate', false);
        syncBatchBar();
    });
    syncBatchBar();
})(jQuery);
