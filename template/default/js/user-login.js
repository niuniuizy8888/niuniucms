
$(function() {
    var jform = $('#form');
    jform.on('submit', function() {
        var jsubmit = jform.find('#submit');
        jform.reset();
        jsubmit.button('loading');
        var postdata = jform.serializeObject();
        $.xpost(jform.attr('action'), postdata, function(code, message, data) {
            if (data && typeof data.safe_token === 'string' && data.safe_token) {
                jform.find('[name="safe_token"]').val(data.safe_token);
            }
            if(code == 0) {
                jsubmit.button(message);
                var referer = String(postdata.referer || '').trim();
                var safeReferer = '';
                if (referer && !/[\x00-\x1f\x7f]/.test(referer)) {
                    try {
                        var parsed = new URL(referer, window.location.origin);
                        if (parsed.origin === window.location.origin && (parsed.protocol === 'http:' || parsed.protocol === 'https:')) {
                            safeReferer = parsed.href;
                        }
                    } catch (e) {}
                }
                setTimeout(function(){
                    if (safeReferer) {
                        window.location.href = safeReferer;
                    } else {
                        window.location.reload();
                    }
                }, 1000);
            } else if (xn.is_number(code)) {
                $.alert(message);
                jsubmit.button('reset');
            } else {
                var jfield = jform.find('[name="' + code + '"]');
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
