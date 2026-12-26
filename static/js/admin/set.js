/* 站点设置（set.html）：视频重复入库规则的说明联动，表单保存 */
(function ($) {
    var mode = document.getElementById('collectionMatchMode');
    var box = document.getElementById('collectionMatchCustom');
    function refreshRule() {
        var custom = mode.value === 'custom';
        box.hidden = !custom;
        document.getElementById('collectionMatchDefault').hidden = custom;
        var labels = ['片名'];
        box.querySelectorAll('input[name="collection_match_fields[]"]:checked').forEach(function (input) {
            labels.push(input.parentElement.textContent.trim());
        });
        document.getElementById('collectionMatchSummary').textContent = '当前匹配条件：' + labels.join(' ＋ ');
    }
    if (mode && box) {
        mode.addEventListener('change', refreshRule);
        box.addEventListener('change', refreshRule);
        refreshRule();
    }

    var jform = $('#form');
    jform.on('submit', function () {
        jform.reset();
        var jsubmit = jform.find('#submit');
        jsubmit.button('loading');
        $.xpost(jform.attr('action'), jform.serialize(), function (code, message) {
            jsubmit.button('reset');
            if (code == 0) { $.alert(message); }
            else if (xn.is_number(code)) { $.alert(message || '保存失败'); }
            else { $.alert(message); jform.find('[name="' + code + '"]').focus(); }
        });
        return false;
    });
})(jQuery);
