/* 编辑用户组（user_group_update.html） */
(function ($) {
    var jform = $('#form');
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message) {
            if (code == 0) { $.alert(message); setTimeout(function () { window.location.reload(); }, 1000); }
            else { $.alert(message); jsubmit.button('reset'); }
        });
        return false;
    });
})(jQuery);
