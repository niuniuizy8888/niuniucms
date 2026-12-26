/*!
 * message.js — 提示页脚本（core/html/message.htm 与 core/install/html/message.html 共用，不依赖其他库）
 * 「返回上一页」按钮，以及提示后的定时跳转；参数来自 #nnMessageBoot 的 JSON：{url, back, delay, fallback}
 */
(function () {
    'use strict';

    /* 只放行本站地址：返回可用的完整地址，否则返回空串。
       浏览器解析地址时会丢掉控制字符并把反斜杠当斜杠，所以先归一化再判断协议和 // 开头。 */
    function safeLocal(raw) {
        if (typeof raw !== 'string') return '';
        var probe = raw.replace(/[\u0000-\u0020\u007f]+/g, '').replace(/\\/g, '/');
        if (probe === '' || probe.indexOf('//') === 0) return '';
        if (/^[a-z][a-z0-9+.\-]*:/i.test(probe) && !/^https?:\/\//i.test(probe)) return '';
        try {
            var target = new URL(raw, window.location.href);
            return target.origin === window.location.origin ? target.href : '';
        } catch (e) {
            return '';
        }
    }

    var cfg = {};
    var boot = document.getElementById('nnMessageBoot');
    if (boot) {
        try { cfg = JSON.parse(boot.textContent) || {}; } catch (e) { cfg = {}; }
    }
    var fallback = safeLocal(cfg.fallback) || '/';

    function goBack(url) {
        if (window.history.length > 1) window.history.back();
        else window.location.assign(url);
    }

    document.addEventListener('click', function (e) {
        var el = e.target && e.target.closest ? e.target.closest('[data-action="history-back"]') : null;
        if (!el) return;
        e.preventDefault();
        var own = el.getAttribute('data-fallback') || el.getAttribute('href') || '';
        /* href="#" 只是占位，不算退路 */
        goBack((own.charAt(0) === '#' ? '' : safeLocal(own)) || fallback);
    });

    var delayMs = Math.max(0, Number(cfg.delay) || 0) * 1000;
    if (cfg.back === true) {
        setTimeout(function () { goBack(fallback); }, delayMs);
    } else {
        var target = safeLocal(cfg.url);
        if (target) setTimeout(function () { window.location.assign(target); }, delayMs);
    }
})();
