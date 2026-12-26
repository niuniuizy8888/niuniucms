/* 新建用户（user_create.html）：成功后回用户列表 */
(function ($) {
    var jform = $('#form');
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message) {
            if (code == 0) { $.alert(message); jsubmit.text(message).delay(1000).location(xn.url('user-list', '', true)); }
            else if (xn.is_number(code)) { $.alert(message); jsubmit.button('reset'); }
            else { jform.find('[name="' + code + '"]').fieldAlert(message).focus(); jsubmit.button('reset'); }
        });
        return false;
    });
})(jQuery);
