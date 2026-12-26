/* 友情链接（link.html）：添加、删除、保存排序 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var body = $('body');
    body.on('click', 'button.create', function () {
        var name = $('input[name="name"]').val();
        var url = $('input[name="url"]').val();
        $.xpost(xn.url('link', '', true), {name:name,url:url,type:1,safe_token:boot.safe_token}, function (code, message) {
            if (code == 0) { window.location.reload(); }
            else { $.alert(message); }
        });
        return false;
    });
    body.on('click', 'a.delete', function (e) {
        e.preventDefault();
        var $el = $(this), href = $el.data('href'), $tr = $el.closest('tr');
        window.nnConfirm({
            title: '确认删除友情链接？',
            message: '删除后该友情链接将立即从前台移除。',
            tone: 'danger',
            confirmText: '确认删除'
        }, function () {
            $.xpost(href, {type:0,safe_token:boot.safe_token}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast('友链已删除', 'success');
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
            var id = parseInt($(this).attr('id'), 10);
            var oldrank = parseInt($(this).attr('rank'), 10);
            var rank = parseInt($(this).val(), 10);
            rankarr.push({id:id,oldrank:oldrank,rank:rank});
        });
        $.xpost(xn.url('link','', true), {type:2,data:rankarr,safe_token:boot.safe_token}, function (code, message) {
            if (code == 0) {
                $.alert(message);
                setTimeout(function () { window.location.reload(); }, 1000);
            } else { $.alert(message); }
        });
    });
})(jQuery);
