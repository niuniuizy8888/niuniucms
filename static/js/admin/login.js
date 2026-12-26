/* 后台登录页（index_login.html，不加载 foot.html / admin-common.js） */
(function ($) {
    var jform = $('#form');
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        // 单独从当前会话取令牌，避免 CDN 返回旧表单；只有取到令牌才提交账号密码。
        $.ajax({url: jform.attr('action'), method: 'POST', data: {refresh_login_token: '1'}, dataType: 'json', timeout: 15000})
            .done(function (data) {
                if (data && typeof data.safe_token === 'string' && data.safe_token) {
                    jform.find('[name=safe_token]').val(data.safe_token);
                    submitLogin(jsubmit);
                } else {
                    tokenRequestFailed(jsubmit);
                }
            }).fail(function () { tokenRequestFailed(jsubmit); });
        return false;
    });
    function tokenRequestFailed(jsubmit) {
        jsubmit.button('reset');
        $.alert('未能取得当前登录会话的校验令牌，请重试。使用 CDN 时，请让实际后台入口及其所有参数直接回源，并透传会话 Cookie。');
    }
    function safeLoginNav(url) {
        if (typeof url !== 'string') return '';
        var u = url.replace(/[\u0000-\u0020\u007f]+/g, '').replace(/\\/g, '/');
        if (u === '' || u.indexOf('//') === 0) return '';
        if (/^[a-z][a-z0-9+.\-]*:/i.test(u)) {
            if (!/^https?:/i.test(u)) return '';
            try {
                var q = new URL(u, window.location.href);
                if (q.origin !== window.location.origin) return '';
                return q.pathname + q.search + q.hash;
            } catch (e) { return ''; }
        }
        return u;
    }
    function submitLogin(jsubmit) {
        $.xpost(jform.attr('action'), jform.serializeObject(), function (code, message, res) {
            if (code == 0) {
                jsubmit.button(message);
                var navUrl = (res && res.jump_url) ? safeLoginNav(String(res.jump_url)) : '';
                if (navUrl) {
                    setTimeout(function () { window.location.href = navUrl; }, 1000);
                } else {
                    jsubmit.delay(1000).location(window.location.pathname);
                }
            }
            else { $.alert(message); jsubmit.button('reset'); }
        });
    }
})(jQuery);
