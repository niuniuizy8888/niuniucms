/* 本地模板（tmpl_list.html）：安装、卸载 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var body = $('body');
    body.on('click', '.install, .uninstall, .down', function (e) {
        e.preventDefault();
        var jthis = $(this);
        var href = jthis.attr('data-href');
        if (!href || jthis.data('busy')) return false;
        var isUninstall = jthis.hasClass('uninstall');
        var runAction = function () {
            var origHtml = jthis.html();
            jthis.data('busy', 1).addClass('disabled').text(isUninstall ? '卸载中...' : '安装中...');
            $.xpost(href, {safe_token:boot.safe_token}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast(message || '操作成功', 'success');
                    setTimeout(function () { window.location.reload(); }, 650);
                } else {
                    jthis.removeData('busy').removeClass('disabled').html(origHtml);
                    $.alert(message);
                }
            });
        };
        if (isUninstall) {
            window.nnConfirm({
                title: '确认卸载该模板？',
                message: '卸载将移除该模板的安装启用状态（本地模板目录文件保留）。',
                tone: 'warning',
                confirmText: '确认卸载'
            }, runAction);
        } else {
            runAction();
        }
        return false;
    });
})(jQuery);
