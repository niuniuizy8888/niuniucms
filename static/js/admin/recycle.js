/* 回收站（recycle.html）：清空回收站 */
(function ($) {
    $(function () {
        $('#btn-purge-all').on('click', function () {
            var $btn = $(this);
            if ($btn.prop('disabled')) return;
            window.nnConfirm({
                title: '确认清空回收站？',
                message: '清空后所有回收记录将被彻底物理删除，无法再恢复。',
                tone: 'danger',
                confirmText: '确认清空'
            }, function () {
                var origText = $btn.text();
                $btn.prop('disabled', true).text('清空中...');
                $.xpost($btn.attr('data-url'), {safe_token: $btn.attr('data-token'), type: 0, id: 0}, function (code, message) {
                    if (code == 0) {
                        $('#recycleTbody').html('<tr><td colspan="6" class="text-center text-muted py-4">回收站为空</td></tr>');
                        $('.card-footer').remove();
                        $btn.removeClass('btn-danger').addClass('btn-outline-secondary').text('清空回收站').attr('title', '当前回收站为空');
                        if (window.showToast) window.showToast('回收站已清空', 'success');
                    } else {
                        $btn.prop('disabled', false).text(origText);
                        $.alert(message || '清空回收站失败');
                    }
                });
            });
        });
    });
})(jQuery);
