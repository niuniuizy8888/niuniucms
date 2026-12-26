/* 编辑用户（user_update.html） */
(function ($) {
    var jform = $('#form');
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message) {
            if (code == 0) { $.alert(message); setTimeout(function () { window.location.reload(); }, 1000); }
            else if (xn.is_number(code)) { $.alert(message); jsubmit.button('reset'); }
            else { jform.find('[name="' + code + '"]').fieldAlert(message).focus(); jsubmit.button('reset'); }
        });
        return false;
    });
})(jQuery);
