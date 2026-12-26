/* 用户组列表（user_group_list.html）：保存、编辑、增删行 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var maxgid = boot.maxgid;
    var jform = $("#form");
    jform.on('submit', function () {
        jform.reset();
        var jthis = $(this);
        var jsubmit = jthis.find('#submit');
        jsubmit.button('loading');
        var postdata = jform.serialize();
        $.xpost(jform.attr('action'), postdata, function (code, message) {
            if (code == 0) { $.alert(message); jsubmit.text(message).delay(1000).location(); }
            else { $.alert(message); jsubmit.button('reset'); }
        });
        return false;
    });
    $('.arrlist').on('click', 'a.row_edit', function (e) {
        e.preventDefault();
        var jtr = $(this).parents('tr');
        var rowid = jtr.attr('rowid');
        window.location = xn.url('user-group_update', {gid:rowid}, true);
    });
    $('.arrlist').on('click', 'a.row_delete', function (e) {
        e.preventDefault();
        $(this).parents('tr').remove();
        return false;
    });
    $('a.row_add').on('click', function (e) {
        e.preventDefault();
        var jclone = $('.arrlist tr').last().clone();
        jclone.insertAfter($('.arrlist tr').last());
        var jgid = jclone.find('input[name^="_gid"]');
        var jname = jclone.find('input[name^="name"]');
        var rowid = ++maxgid;
        jgid.val(rowid).prop('readonly', false).removeAttr('title');
        jgid.attr('name', '_gid[' + rowid + ']');
        jname.attr('name', 'name[' + rowid + ']');
        // 权限复选框随行改名并默认不勾选（此前克隆行沿用旧 gid 键名：勾选写错组/取消勾选会清空源组权限，上线前修复）
        jclone.find('input[type="checkbox"]').each(function () {
            var jcb = $(this);
            var m = jcb.attr('name').match(/^([a-z]+)\[/);
            if (m) jcb.attr('name', m[1] + '[' + rowid + ']');
            jcb.prop('checked', false);
        });
        jclone.attr('rowid', rowid);
        jname.val('');
        jclone.find('td').last().html('<a class="btn btn-sm btn-danger row_delete">删除</a>');
        return false;
    });
})(jQuery);
