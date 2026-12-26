/*!
 * admin-common.js — 后台公共脚本（core/admin/html/foot.html 在 app.js 之后、各页面脚本之前加载）
 * 页面全局变量、Toast 通知、返回上一页、form.ajaxform 的 AJAX 提交
 */

/* 服务端给的页面参数（#nnAdminBoot 的 JSON）→ app.js 和页面脚本使用的全局变量 */
(function () {
    var el = document.getElementById('nnAdminBoot');
    if (!el) return;
    var boot;
    try { boot = JSON.parse(el.textContent); } catch (e) { return; }
    if (!boot) return;
    window.debug = window.DEBUG = boot.debug;
    window.cid = boot.cid;
    window.admin_route = boot.admin_route;
    window.admin_action = boot.admin_action;
    window.url_rewrite_on = boot.url_rewrite_on;
    window.url_access = true;
    window.admin_entry = boot.admin_entry;
    window.url_path = boot.url_path;
})();

/* Toast 通知辅助（遵循无障碍规范：模态对话框打开期间暂存队列，焦点停留在通知内时暂停自动关闭） */
(function(){
    var container = document.getElementById('toastContainer');
    var liveRegion = document.getElementById('nnLivePolite');
    if (!container) return;
    var pendingQueue = [];
    function hasOpenModal() {
        try { return !!document.querySelector('dialog:modal'); } catch (e) { return !!document.querySelector('dialog[open]'); }
    }
    function flushPending() {
        if (hasOpenModal() || pendingQueue.length === 0) return;
        var items = pendingQueue.splice(0, pendingQueue.length);
        items.forEach(function(item){ renderToast(item.message, item.type, item.duration); });
    }
    document.addEventListener('close', function(){ setTimeout(flushPending, 30); }, true);
    function renderToast(message, type, duration) {
        var icons = {success:'✓',error:'✕',warning:'!',info:'i'};
        type = (type && Object.prototype.hasOwnProperty.call(icons, type)) ? type : 'info'; duration = duration || 3500;
        var colors = {success:'var(--nn-success)',error:'var(--nn-danger)',warning:'var(--nn-warning)',info:'var(--nn-info)'};
        var text = String(message == null ? '' : message);
        var toast = document.createElement('div');
        toast.className = 'toast toast-' + type;
        toast.innerHTML = '<span class="toast-icon" aria-hidden="true" style="color:'+colors[type]+';font-weight:700;font-size:14px;">'+icons[type]+'</span><span class="toast-body"></span><button type="button" class="toast-close" aria-label="关闭通知">×</button>';
        toast.querySelector('.toast-body').textContent = text;
        container.appendChild(toast);
        if (liveRegion && text) {
            liveRegion.textContent = '';
            setTimeout(function(){ liveRegion.textContent = text; }, 20);
        }
        var close = toast.querySelector('.toast-close');
        var timer = null;
        function startTimer() {
            clearTimeout(timer);
            timer = setTimeout(function(){
                if (toast.contains(document.activeElement)) return;
                removeToast(toast);
            }, duration);
        }
        toast.addEventListener('focusin', function(){ clearTimeout(timer); });
        toast.addEventListener('focusout', function(){ startTimer(); });
        close.addEventListener('click', function(){ clearTimeout(timer); removeToast(toast); });
        startTimer();
    }
    window.showToast = function(message, type, duration) {
        if (hasOpenModal()) {
            pendingQueue.push({ message: message, type: type, duration: duration });
            return;
        }
        renderToast(message, type, duration);
    };
    function removeToast(el) {
        el.classList.add('toast-leaving');
        setTimeout(function(){ el.remove(); }, 250);
    }
})();

/* 「返回上一页」：带 data-action="history-back" 的链接/按钮；没有历史记录时去 data-fallback 或 href，
   两者都没有或只是 # 占位时回后台首页 */
document.addEventListener('click', function (e) {
    var el = e.target && e.target.closest ? e.target.closest('[data-action="history-back"]') : null;
    if (!el) return;
    e.preventDefault();
    if (window.history.length > 1) {
        window.history.back();
    } else {
        var rawFb = el.getAttribute('data-fallback') || el.getAttribute('href') || '';
        var fb = rawFb.charAt(0) === '#' ? '' : rawFb;
        var defaultFb = (typeof window.admin_entry === 'string' && window.admin_entry) ? ('/' + window.admin_entry) : '/';
        var safe = (typeof window.nnSafeNav === 'function' ? window.nnSafeNav(fb || defaultFb) : '') || '/';
        window.location.href = safe;
    }
});

/* 全局：带 class="ajaxform" 的表单改为 AJAX 提交 + 模态提示，不再跳转到独立消息页 */
(function(){
    function parseMsg(raw){
        if (typeof raw !== 'string') return { text: String(raw == null ? '' : raw), url: '' };
        var m = raw.match(/<a[^>]+href=["']([^"']+)["'][^>]*>([\s\S]*?)<\/a>/i);
        if (m) return { text: m[2].replace(/<[^>]*>/g, '').trim(), url: m[1] };
        var t = raw.replace(/<script[\s\S]*?<\/script>/gi, '').replace(/<[^>]*>/g, '').trim();
        return { text: t, url: '' };
    }
    /* 防开放重定向：消息里的链接只允许站内相对地址；绝对地址必须与当前站点同源，
       javascript:/data: 一律丢弃。服务端 jump() 已有外部链接确认页，这里是客户端侧兜底。 */
    function safeNav(url){
        if (typeof url !== 'string') return '';
        /* 归一化：浏览器解析 URL 时会丢弃 C0 控制字符/制表/换行，并把反斜杠当斜杠；
           所以 'java\tscript:' 与 '\\\\evil.com' 必须先归一化再判断（回归扫描发现的两个绕过）。 */
        var u = url.replace(/[\u0000-\u0020\u007f]+/g, '').replace(/\\/g, '/');
        if (u === '') return '';
        if (/^[a-z][a-z0-9+.\-]*:/i.test(u)) {
            if (!/^https?:/i.test(u)) return '';
            try {
                var q = new URL(u, location.href);
                if (q.origin !== location.origin) return '';
                return q.pathname + q.search + q.hash;
            } catch (e) { return ''; }
        }
        if (u.indexOf('//') === 0) return '';
        return u;
    }
    window.nnSafeNav = safeNav;
    function isFileForm(jf){
        return jf.find('input[type=file]').length > 0 || (jf.attr('enctype') || '').indexOf('multipart') !== -1;
    }
    function handleAjaxResponse(jf, jbtn, orig, code, message, res) {
        jbtn.prop('disabled', false);
        if (orig !== null) jbtn.text(orig);
        var pm = parseMsg(message);
        var type  = (code === 0 || code === '0') ? 'success' : ((typeof code === 'number' && code < 0) ? 'danger' : 'warning');
        var title = type === 'success' ? '操作成功' : (type === 'danger' ? '操作失败' : '操作提示');
        var rawUrl = (type === 'success') ? ((res && res.jump_url) ? String(res.jump_url) : pm.url) : '';
        if (type === 'success' && (rawUrl || jf.data('reload') || jf.data('remove-row')) && window.showToast) {
            window.showToast(pm.text || '操作成功', 'success', 2200);
        } else {
            var modal = $.modal(type, title, pm.text || (type === 'success' ? '操作成功' : '操作失败'), { confirmText: '我知道了', showCancel: false });
            if (type === 'success' && modal && modal.close) {
                setTimeout(function(){ modal.close(); }, 2000);
            }
        }
        if (type === 'success') {
            if (jf.data('remove-row')) {
                var jtr = jf.closest('tr');
                var jtbody = jtr.closest('tbody');
                jtr.fadeOut(180, function(){
                    jtr.remove();
                    if (jtbody.length && jtbody.find('tr').length === 0) {
                        location.reload();
                    }
                });
                return;
            }
            /* 这个串是服务端 jump(…, 'back') 的约定值，只用来比对，不会当地址打开 */
            if (rawUrl === 'javascript:history.back()') {
                setTimeout(function(){ history.back(); }, 800);
            } else {
                var nav = safeNav(rawUrl);
                if (nav) { setTimeout(function(){ location.href = nav; }, 800); }
                else if (jf.data('reload')) { setTimeout(function(){ location.reload(); }, 800); }
            }
        }
    }
    $(document).on('submit', 'form.ajaxform', function(e){
        var jf = $(this);
        var submitter = (e.originalEvent && e.originalEvent.submitter)
            ? $(e.originalEvent.submitter)
            : (jf.data('nnSubmitter') ? $(jf.data('nnSubmitter')) : jf.find('[type=submit], button:not([type=button])').first());
        jf.removeData('nnSubmitter');
        var confirmMsg = (submitter.length && submitter.attr('data-confirm')) || jf.attr('data-confirm');
        if (confirmMsg && !jf.data('nnConfirmed')) {
            e.preventDefault();
            var confirmTitle = (submitter.length && submitter.attr('data-confirm-title')) || jf.attr('data-confirm-title') || '确认执行此操作？';
            var confirmTone = (submitter.length && submitter.attr('data-confirm-tone')) || jf.attr('data-confirm-tone') || 'danger';
            var confirmBtn = (submitter.length && submitter.attr('data-confirm-btn')) || jf.attr('data-confirm-btn') || (confirmTone === 'danger' ? '确认执行' : '确定');
            window.nnConfirm({
                title: confirmTitle,
                message: confirmMsg,
                tone: confirmTone,
                confirmText: confirmBtn
            }, function () {
                jf.data('nnConfirmed', true);
                if (submitter.length) jf.data('nnSubmitter', submitter[0]);
                jf.trigger('submit');
            });
            return false;
        }
        jf.removeData('nnConfirmed');

        var act = jf.attr('action') || location.href;
        var jbtn = submitter.length ? submitter : jf.find('[type=submit]').first();
        var hasOnlyText = jbtn.length && jbtn.children().length === 0;
        var orig = hasOnlyText ? jbtn.text() : null;
        var loadingText = (jbtn.length && jbtn.data('loading-text')) || jf.data('loading');
        jbtn.prop('disabled', true);
        if (loadingText && hasOnlyText) jbtn.text(loadingText);

        if (isFileForm(jf) && typeof FormData !== 'undefined' && typeof fetch === 'function') {
            fetch(act, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(jf[0])
            }).then(function(r){ return r.text(); }).then(function(txt){
                var s = xn.json_decode(txt);
                if (!s || s.code === undefined) {
                    handleAjaxResponse(jf, jbtn, orig, -1, '响应格式异常，请刷新页面后重试', null);
                } else {
                    handleAjaxResponse(jf, jbtn, orig, s.code, s.message, s);
                }
            }).catch(function(err){
                handleAjaxResponse(jf, jbtn, orig, -1, (err && err.message) ? err.message : '网络请求失败，请重试', null);
            });
            return false;
        }
        if (isFileForm(jf)) return true;

        $.xpost(act, jf.serialize(), function(code, message, res){
            handleAjaxResponse(jf, jbtn, orig, code, message, res);
        });
        return false;
    });
})();
