/* 有没有新版本：后台首页（index.html）和系统升级页（set_upgrade.html）共用。
 * 页面先按上次的检查结果显示；结果过期时在这里异步查一次，不拖慢打开页面。
 * 商店给的内容只用 text() 写进页面，不当 HTML 解析 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnUpgradeBoot').textContent);

    /* data-upgrade="字段名" 的元素显示检查结果里的对应字段；data-upgrade-new 的元素只在有新版本时出现 */
    function show(view) {
        $('[data-upgrade]').each(function () {
            var value = view[this.getAttribute('data-upgrade')];
            if (value !== undefined) $(this).text(value);
        });
        $('[data-upgrade-new]').toggleClass('d-none', view.state !== 'available');
    }

    /* force=true 时不看上次的结果，一定问一次商店。done(false) 表示没有查成：网络不通、登录已过期等 */
    window.nnUpgradeCheck = function (force, done) {
        $.ajax({ url: boot.check_url + (force ? '&force=1' : ''), dataType: 'json', cache: false, timeout: 40000 }).done(function (res) {
            var ok = !!res && res.code === 0 && !!res.update;
            if (ok) {
                show(res.update);
                $(document).trigger('nn:upgrade-checked', [res]);
            }
            if (done) done(ok);
        }).fail(function () {
            if (done) done(false);
        });
    };

    if (boot.stale) window.nnUpgradeCheck(false);
})(jQuery);
