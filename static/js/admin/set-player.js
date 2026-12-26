/* 播放器设置（set_player.html）：删除、保存排序 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var body = $('body');
    var saveToken = boot.safe_token_save;
    body.on('click', 'a.delete', function (e) {
        e.preventDefault();
        var $el = $(this), href = $el.data('href'), $tr = $el.closest('tr');
        window.nnConfirm({
            title: '确认删除该播放器？',
            message: '删除后绑定该播放源编码的视频可能无法正常解析播放，确定删除吗？',
            tone: 'danger',
            confirmText: '确认删除'
        }, function () {
            $.xpost(href, {type:0, safe_token: saveToken}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast('播放器已删除', 'success');
                    $tr.fadeOut(160, function () {
                        $tr.remove();
                        if ($('table.table tbody tr').length === 0) window.location.reload();
                    });
                }
                else { $.alert(message); }
            });
        });
        return false;
    });
    body.on('click', 'button.rank', function () {
        var rankarr = new Array();
        $('input[name="rank"]').each(function () {
            var id = $(this).attr('id');
            var oldrank = parseInt($(this).attr('rank'), 10);
            var rank = parseInt($(this).val(), 10);
            rankarr.push({id:id,oldrank:oldrank,rank:rank});
        });
        $.xpost(xn.url('set-player','', true), {type:2, data:rankarr, safe_token: saveToken}, function (code, message) {
            if (code == 0) {
                $.alert(message);
                setTimeout(function () { window.location.reload(); }, 1000);
            } else { $.alert(message); }
        });
    });
})(jQuery);
