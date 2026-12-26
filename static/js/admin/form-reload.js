/* 后台表单：保存成功后提示并刷新当前页（editor.html、set_cache.html 共用） */
(function ($) {
    var jform = $('#form');
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message) {
            if (code == 0) { $.alert(message); jsubmit.text(message).delay(1000).location(); }
            else if (xn.is_number(code)) { $.alert(message); jsubmit.button('reset'); }
            else { jform.find('[name="' + code + '"]').fieldAlert(message).focus(); jsubmit.button('reset'); }
        });
        return false;
    });
})(jQuery);
