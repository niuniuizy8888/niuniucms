/* 新建/编辑分类（cate_post.html） */
(function ($) {
    var jform = $('#form');
    /* 单页/频道切换：单页隐藏上级分类、显示正文；频道反之。载入时也对齐一次：刷新或后退时浏览器会恢复下拉框的旧选择 */
    function syncCateType() {
        var isPage = ($('#cate_type').val() == '2');
        $('#parent_box').toggle(!isPage);
        $('#content_box').toggle(isPage);
    }
    $('#cate_type').on('change', syncCateType);
    syncCateType();
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message) {
            if (code == 0) { $.alert(message); jsubmit.text(message).delay(1000).location(xn.url('cate-list', '', true)); }
            else { $.alert(message); jsubmit.button('reset'); }
        });
        return false;
    });
})(jQuery);
