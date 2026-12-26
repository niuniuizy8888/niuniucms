/* 云端模板（tmpl_cloud.html）：下载、安装、卸载 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var body = $('body');
    body.on('click', '.install, .uninstall, .down', function (e) {
        e.preventDefault();
        var jthis = $(this);
        var href = jthis.attr('data-href');
        if (!href || jthis.data('busy')) return false;
        var isDown = jthis.hasClass('down');
        var isUninstall = jthis.hasClass('uninstall');
        var token = isDown ? boot.safe_token_down : boot.safe_token;
        var runAction = function () {
            var origHtml = jthis.html();
            jthis.data('busy', 1).addClass('disabled').text(isDown ? '下载校验中...' : (isUninstall ? '卸载中...' : '安装中...'));
            $.xpost(href, {safe_token: token}, function (code, message) {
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
                message: '卸载将移除该模板的安装启用状态（已下载目录保留）。',
                tone: 'warning',
                confirmText: '确认卸载'
            }, runAction);
        } else {
            runAction();
        }
        return false;
    });
})(jQuery);
