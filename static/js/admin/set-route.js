/* 路由设置（set_route.html） */
(function ($) {
    var jform = $('#form');
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message) {
            jsubmit.button('reset');
            if (code == 0) { $.alert(message); }
            else { $.alert(message || '保存失败'); }
        });
        return false;
    });
})(jQuery);
