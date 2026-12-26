/* SEO 设置（set_seo.html）：点变量标签插入到输入框光标处；各表单 AJAX 提交 */
(function ($) {
    $(function () {
        $('.clickable').on('click', function () {
            var value = $(this).text();
            var target = $(this).data('target');
            var input = $(target)[0];
            if (!input) return;
            var start = input.selectionStart;
            var end = input.selectionEnd;
            var currentVal = input.value;
            input.value = currentVal.substring(0, start) + value + currentVal.substring(end);
            var newPos = start + value.length;
            input.setSelectionRange(newPos, newPos);
            input.focus();
        });
    });
    $('form.ajax-submit').on('submit', function (e) {
        e.preventDefault();
        var jform = $(this);
        var postdata = jform.serialize();
        var jsubmit = jform.find('button[type=submit]');
        jsubmit.prop('disabled', true).text('提交中...');
        $.xpost(jform.attr('action'), postdata, function (code, message) {
            if (code == 0) { $.alert(message); setTimeout(function () { window.location.reload(); }, 1000); }
            else { $.alert(message); jsubmit.prop('disabled', false).text('提交'); }
        });
    });
})(jQuery);
