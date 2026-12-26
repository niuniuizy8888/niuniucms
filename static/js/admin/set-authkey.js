/* 更换 auth_key（set_authkey.html） */
(function ($) {
    $('#authkeyForm').on('submit', function () {
        var jform = $(this);
        var word = $.trim(String(jform.find('[name="confirm_word"]').val() || ''));
        if (word !== '更换') {
            jform.find('[name="confirm_word"]').fieldAlert('请输入「更换」两个字确认').focus();
            return false;
        }
        var jsubmit = $('#authkeySubmit');
        var origText = jsubmit.text();
        jsubmit.prop('disabled', true).text('正在更换密钥...');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message, res) {
            if (code == 0) {
                // 安全 DOM 构造，按换行渲染并以 <code> 展示令牌，避免 .html() DOM XSS 或暴露原始标签文本
                var $res = $('#authkeyResult').empty();
                var lines = String(message || 'auth_key 已更换，当前会话即将下线。').split(/\r?\n/);
                lines.forEach(function (line) {
                    if (!line) return;
                    var row = document.createElement('div');
                    var sepIdx = line.indexOf('：');
                    if (sepIdx !== -1 && (line.indexOf('新的采集令牌') === 0 || line.indexOf('地址替换专用令牌') === 0)) {
                        row.appendChild(document.createTextNode(line.slice(0, sepIdx + 1)));
                        var codeEl = document.createElement('code');
                        codeEl.textContent = line.slice(sepIdx + 1);
                        row.appendChild(codeEl);
                    } else {
                        row.textContent = line;
                    }
                    $res.append(row);
                });
                var a = document.createElement('a');
                a.href = location.pathname + location.search;
                a.className = 'btn btn-sm btn-success mt-2';
                a.textContent = '重新登录后台';
                $res.append(a).removeClass('d-none');
                jform.remove();
            } else {
                if (res && res.safe_token) jform.find('[name="safe_token"]').val(res.safe_token);
                $.alert(message);
                jsubmit.prop('disabled', false).text(origText);
            }
        });
        return false;
    });
})(jQuery);
