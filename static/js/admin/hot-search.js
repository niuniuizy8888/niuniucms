/* 搜索热词（hot_search.html）：删除单条、清空全部 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var body = $('body');
    var hotSafeToken = boot.safe_token;
    body.on('click', 'a.delete', function (e) {
        e.preventDefault();
        var $el = $(this), id = $el.attr('data-id'), $tr = $el.closest('tr');
        window.nnConfirm({
            title: '确认删除该热词？',
            message: '删除后该关键词的搜索统计记录将被移除。',
            tone: 'danger',
            confirmText: '确认删除'
        }, function () {
            $.xpost(xn.url('hot-search', '', true), {type:1, id:id, safe_token: hotSafeToken}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast('热词已删除', 'success');
                    $tr.fadeOut(160, function () {
                        $tr.remove();
                        if ($('table.table tbody tr').length === 0) window.location.reload();
                    });
                } else {
                    $.alert(message);
                }
            });
        });
        return false;
    });
    body.on('click', 'button.clear-all', function () {
        var $btn = $(this);
        if ($btn.prop('disabled')) return false;
        window.nnConfirm({
            title: '确认清空全部搜索热词？',
            message: '清空后全站热词统计将被重置且不可撤销。',
            tone: 'danger',
            confirmText: '确认清空'
        }, function () {
            $btn.prop('disabled', true);
            $.xpost(xn.url('hot-search', '', true), {type:2, safe_token: hotSafeToken}, function (code, message) {
                if (code == 0) {
                    $('table.table tbody').html('<tr><td colspan="5"><div class="empty-state">暂无数据</div></td></tr>');
                    $btn.removeClass('btn-outline-danger').addClass('btn-outline-secondary').attr('title', '当前暂无热词');
                    if (window.showToast) window.showToast('搜索热词已清空', 'success');
                } else {
                    $btn.prop('disabled', false);
                    $.alert(message);
                }
            });
        });
    });
})(jQuery);
