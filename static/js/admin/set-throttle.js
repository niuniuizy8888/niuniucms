/* 限流设置（set_throttle.html） */
(function ($) {
    var jform = $('#form');
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message) {
            jsubmit.button('reset');
            if (code == 0) {
                window.showToast('保存成功', 'success');
            } else {
                window.showToast(message || '保存失败', 'error');
            }
        });
        return false;
    });
})(jQuery);
