/* 数据库升级（set_upgrade.html）：成功后按服务端给的站内地址跳转 */
(function ($) {
    var jform = $('#form');
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message, res) {
            jsubmit.button('reset');
            if (code == 0) {
                $.alert(message);
                var navUrl = (res && res.jump_url && window.nnSafeNav) ? window.nnSafeNav(String(res.jump_url)) : '';
                if (navUrl) { setTimeout(function () { window.location.href = navUrl; }, 2500); }
            }
            else { $.alert(message || '升级失败'); }
        });
        return false;
    });
})(jQuery);
