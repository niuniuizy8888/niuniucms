/* 清空全站数据（set_rm.html）：勾选 + 输入「清空」+ 弹窗三道确认 */
(function ($) {
    var jform = $('#form');
    jform.on('submit', function () {
        var word = $.trim(String(jform.find('[name="confirm_word"]').val() || ''));
        var checked = jform.find('input[name="clear_data"]').is(':checked');
        if (!checked) { window.showToast('请先勾选“确认清空”复选框', 'warning'); return false; }
        if (word !== '清空') { jform.find('[name="confirm_word"]').fieldAlert('请输入「清空」两个字确认').focus(); return false; }
        window.nnConfirm({
            title: '最后确认：清空全站数据？',
            message: '此操作将立即清空视频、文章、分类、标签及采集绑定且无法撤销。确定继续吗？',
            tone: 'danger',
            confirmText: '立即清空'
        }, function () {
            jform.reset();
            var jsubmit = jform.find('#submit');
            jsubmit.button('loading');
            $.xpost(jform.attr('action'), jform.serialize(), function (code, message, res) {
                if (code == 0) {
                    jsubmit.text('已清空');
                    if (window.showToast) window.showToast(message || '全站数据清理完成', 'success');
                    setTimeout(function () { window.location.reload(); }, 900);
                } else if (xn.is_number(code)) {
                    if (res && res.safe_token) jform.find('[name="safe_token"]').val(res.safe_token);
                    $.alert(message);
                    jsubmit.button('reset');
                } else {
                    if (res && res.safe_token) jform.find('[name="safe_token"]').val(res.safe_token);
                    jform.find('[name="' + code + '"]').fieldAlert(message).focus();
                    jsubmit.button('reset');
                }
            });
        });
        return false;
    });
})(jQuery);
