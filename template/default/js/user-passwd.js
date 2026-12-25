
$(function() {
    var body = $('body');
    body.on('submit', '#form', function () {
        var jthis = $(this);
        var jsubmit = jthis.find('#submit');
        jthis.reset();
        jsubmit.button('loading');
        var postdata = jthis.serializeObject();
        $.xpost(jthis.attr('action'), postdata, function (code, message, data) {
            if (data && typeof data.safe_token === 'string' && data.safe_token) {
                jthis.find('[name="safe_token"]').val(data.safe_token);
            }
            if (code == 0) {
                $.alert(message);
                jsubmit.button(message);
                // 改密后会话已更换，页内其他表单（如退出登录）的令牌也失效了，重新载入
                setTimeout(function () { window.location.reload(); }, 1500);
            } else if (xn.is_number(code)) {
                $.alert(message);
                jsubmit.button('reset');
            } else {
                var jfield = jthis.find('[name="' + code + '"]');
                if (jfield.length) {
                    jfield.fieldAlert(message).focus();
                } else {
                    $.alert(message);
                }
                jsubmit.button('reset');
            }
        });
        return false;
    });
});
