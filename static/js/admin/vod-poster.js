/* 海报资源（vod_poster.html）：单条与批量删除 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var jvodlist = $('#vodlist');
    var jcheckall = $('.checkall');
    function rowCheckboxes() {
        return jvodlist.find('input[name="delete"]');
    }
    /* 全选框跟随各行：没有行时禁用，全部勾上时选中，只勾了一部分时显示半选 */
    function syncCheckall() {
        var jrows = rowCheckboxes();
        var total = jrows.length;
        var checked = jrows.filter(function () { return this.checked; }).length;
        jcheckall.prop('disabled', total === 0);
        jcheckall.prop('checked', total > 0 && checked === total);
        jcheckall.prop('indeterminate', checked > 0 && checked < total);
    }
    jcheckall.on('change', function () {
        if (this.disabled) return;
        rowCheckboxes().prop('checked', this.checked);
        syncCheckall();
    });
    jvodlist.on('change', 'input[name="delete"]', syncCheckall);
    syncCheckall();
    /* 单条删除：与 vod_list.html 同口径（POST + admin_vod_batch 令牌）。
       历史写法是 GET 链接且不带令牌，而后端 del 路由要求 POST，点击恒回「请求方式错误」。 */
    var posterSafeToken = boot.safe_token;
    $('body').on('click', 'a.del-one', function (e) {
        e.preventDefault();
        var vid = $(this).data('vid'), jtr = $(this).parents('tr');
        window.nnConfirm({
            title: '确认删除该视频？',
            message: '删除后视频将移入回收站，可在回收站中恢复。',
            tone: 'danger',
            confirmText: '确认删除'
        }, function () {
            $.xpost(xn.url('vod-del', '', true), {vid: vid, safe_token: posterSafeToken}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast('已移入回收站', 'success');
                    jtr.fadeOut(160, function () {
                        jtr.remove();
                        syncCheckall();
                        if ($('#vodlist tr').length === 0) window.location.reload();
                    });
                } else {
                    $.alert(message);
                }
            });
        });
        return false;
    });
    var jconfirm = $("#confirm");
    jconfirm.on('click', function () {
        var jchecked = rowCheckboxes().filter(function () { return this.checked; });
        if (jchecked.length < 1) { window.showToast("请选择要删除的视频", 'warning'); return; }
        var vids = jchecked.map(function () { return $(this).parents('tr').attr('vid') || $(this).val(); }).get().filter(Boolean);
        if (vids.length < 1) return;
        window.nnConfirm({
            title: '确认批量删除视频？',
            message: '已勾选 ' + vids.length + ' 部视频，删除后将统一移入回收站。',
            tone: 'danger',
            confirmText: '删除所选 (' + vids.length + ')'
        }, function () {
            jconfirm.prop('disabled', true);
            $.xpost(xn.url('vod-del', '', true), {vid: vids.join(','), safe_token: posterSafeToken}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast('已批量删除 ' + vids.length + ' 部视频', 'success');
                    setTimeout(function () { window.location.reload(); }, 600);
                } else {
                    jconfirm.prop('disabled', false);
                    $.alert(message);
                }
            });
        });
    });
})(jQuery);
