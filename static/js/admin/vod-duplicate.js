/* 重复视频检测（vod_duplicate.html）：勾选后批量合并 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    document.getElementById('select-all').addEventListener('change', function () {
        document.querySelectorAll('.group-checkbox').forEach(function (cb) { cb.checked = this.checked; }.bind(this));
    });
    var dupActionUrl = boot.action_url;
    var dupToken = boot.safe_token;
    function batchMerge(type) {
        var checkboxes = document.querySelectorAll('.group-checkbox:checked');
        if (checkboxes.length === 0) { window.showToast('请选择要合并的视频组', 'warning'); return; }
        var groups = [];
        checkboxes.forEach(function (cb) {
            groups.push({ group_vid: cb.value, vids: cb.dataset.vids });
        });
        var ruleLabel = (type === 'max') ? '保留最大 VID 记录（合并其余重复项播放源并移除重复记录）' : '保留最小 VID 记录（合并其余重复项播放源并移除重复记录）';
        window.nnConfirm({
            title: '确认批量合并重复视频？',
            message: '已勾选 ' + groups.length + ' 组同名视频。\n合并策略：' + ruleLabel + '\n组内只要有一部已发布，合并后就是已发布。',
            tone: 'warning',
            confirmText: '确认合并'
        }, function () {
            var $btns = $('#btnMergeMax, #btnMergeMin').prop('disabled', true);
            $.xpost(dupActionUrl, {
                safe_token: dupToken,
                action: type === 'max' ? 'batch_merge_max' : 'batch_merge_min',
                groups: encodeURIComponent(JSON.stringify(groups))
            }, function (code, message) {
                if (code == 0) {
                    var cleanMsg = String(message || '').replace(/<[^>]*>/g, '').trim() || ('成功合并 ' + groups.length + ' 组视频');
                    var partial = cleanMsg.indexOf('没有合并') !== -1;
                    if (window.showToast) window.showToast(cleanMsg, partial ? 'warning' : 'success', partial ? 8000 : 2000);
                    setTimeout(function () { window.location.reload(); }, partial ? 8000 : 700);
                } else {
                    $btns.prop('disabled', false);
                    $.alert(message || '合并失败');
                }
            });
        });
    }
    document.querySelectorAll('[data-merge-mode]').forEach(function (btn) {
        btn.addEventListener('click', function () { batchMerge(btn.getAttribute('data-merge-mode')); });
    });
})(jQuery);
