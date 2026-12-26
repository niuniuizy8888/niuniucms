/* 用户列表（user_list.html）：搜索、删除 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var jkeyword = $('#user_keyword');
    jkeyword.on('keydown', function (e) {
        if (e.keyCode == 13) {
            e.preventDefault();
            var kw = jkeyword.val();
            if (kw) window.location = xn.url('user-list', {keyword: encodeURIComponent(kw)}, true);
            else window.location = xn.url('user-list', '', true);
        }
    });
    $('#userlist').on('click', '.delete-user', function () {
        var $btn = $(this), uid = $btn.data('uid'), $tr = $btn.closest('tr');
        if (uid == 1) { window.showToast(boot.msg_admin_protected, 'warning'); return; }
        window.nnConfirm({
            title: '确认删除该用户？',
            message: boot.msg_delete_confirm,
            tone: 'danger',
            confirmText: '确认删除'
        }, function () {
            $.xpost(xn.url('user-delete', '', true), {uid: uid, safe_token: boot.safe_token}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast('用户已删除', 'success');
                    $tr.fadeOut(160, function () {
                        $tr.remove();
                        if ($('#userlist tr').length === 0) window.location.reload();
                    });
                } else {
                    $.alert(message);
                }
            });
        });
    });
    $('#user_search').on('click', function (e) {
        e.preventDefault();
        var kw = jkeyword.val();
        if (kw) {
            window.location = xn.url('user-list', {keyword: encodeURIComponent(kw)}, true);
        } else {
            window.location = xn.url('user-list', '', true);
        }
    });
})(jQuery);
