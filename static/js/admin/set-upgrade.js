/* 系统升级（set_upgrade.html）：确认、提交、显示进度和结果。检查新版本在 upgrade-check.js。
 * 结果固定显示在页面上，不用几秒后自动消失的弹窗；文字都用 text() 写入 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnUpgradeBoot').textContent);
    var view = boot.view;
    var busy = boot.status.running;
    // 已经知道结果的那次升级的开始时间；没有升级在跑、开始时间又与它不同，查到的就是这次的结果
    var known = busy ? 0 : boot.status.started_at;
    // 服务器下载后才发现带有迁移脚本、要求先确认的版本（商店没有标明时才会出现）
    var refusedVersion = boot.status.reason_code === 'migration_confirm_required' ? boot.status.target_version : '';
    var sending = false;  // 已提交，还没有收到回复
    var lostSince = 0;    // 从什么时候起一直查不到进度
    var percent = boot.status.percent;
    var timer;

    var $form = $('#upgradeForm');
    var $progress = $('#upgradeProgress');
    var $result = $('#upgradeResult');
    var $confirmMigration = $('#confirmMigration');
    var $confirmRepair = $('#confirmRepair');

    function needsMigration() {
        return view.has_migration === true || (refusedVersion !== '' && refusedVersion === view.cloud_version);
    }

    /* 按检查结果和当前状态更新按钮与确认框 */
    function refresh() {
        var off = boot.docker || busy;
        var same = view.cloud_version === view.version;
        var migration = needsMigration();
        if (!migration) $confirmMigration.prop('checked', false);
        if (!same) $confirmRepair.prop('checked', false);
        $('#upgradeMigration').toggleClass('d-none', !migration);
        $('#upgradeStart').prop('disabled', off || view.state !== 'available');
        $confirmRepair.prop('disabled', off || !same);
        $('#upgradeRepair').prop('disabled', off || !$confirmRepair.prop('checked'));
        $('#repairNote').toggleClass('d-none', same);
    }

    function showProgress(text, value) {
        percent = value;
        $progress.removeClass('d-none');
        $progress.find('[data-progress-text]').text(text);
        $progress.find('[data-progress-percent]').text(value + '%');
        $progress.find('.progress-bar').css('width', value + '%');
    }

    function showResult(tone, text) {
        $result.removeClass('d-none alert-danger alert-warning alert-success').addClass('alert-' + tone).text(text);
        $result[0].scrollIntoView({ block: 'nearest' });
    }

    /* 有结果了。成功后刷新，换成新版本的页面和脚本 */
    function finish(ok, text) {
        clearTimeout(timer);
        $progress.addClass('d-none');
        showResult(ok ? 'success' : 'danger', text);
        if (ok) {
            setTimeout(function () { window.location.reload(); }, 3000);
            return;
        }
        busy = false;
        refresh();
    }

    function fail(reason, text) {
        if (reason === 'migration_confirm_required') refusedVersion = view.cloud_version;
        finish(false, text);
        if (reason === 'migration_confirm_required') $confirmMigration.trigger('focus');
    }

    function poll() {
        $.ajax({ url: boot.status_url, dataType: 'json', cache: false, timeout: 10000 }).done(function (s) {
            if (!busy) return; // 提交的回复已经先给出结果
            if (!s || s.code !== 0) { lost(); return; }
            lostSince = 0;
            $('#upgradeInterrupted').toggleClass('d-none', !s.recovery.length).find('[data-recovery]').text(s.recovery.join('\n'));
            if (s.running) showProgress(s.stage_text, s.percent);
            else if (!sending) { settle(s); return; }
            pollLater();
        }).fail(function () {
            if (busy) lost();
        });
    }

    function pollLater() {
        clearTimeout(timer);
        timer = setTimeout(poll, 2000);
    }

    /* 正在替换程序文件时，偶尔返回 5xx 或半截内容都正常；连续两分钟查不到才停下，而且只说查不到，不当成失败 */
    function lost() {
        lostSince = lostSince || Date.now();
        if (Date.now() - lostSince > 120000) {
            finish(false, '连续两分钟查不到升级进度，还不能确定结果。\n升级可能仍在进行，请过几分钟刷新本页查看，先不要重复点击。');
            return;
        }
        showProgress('暂时查不到进度，正在重试', percent);
        pollLater();
    }

    function settle(s) {
        if (s.started_at === known) {
            finish(false, '没有收到服务器的回复，升级没有开始。\n请刷新页面后重试。');
            return;
        }
        known = s.started_at;
        if (s.stage === 'done') finish(true, '升级完成，当前版本 ' + s.applied_version + '，页面即将刷新。');
        else fail(s.reason_code, s.message);
    }

    function send(repair) {
        busy = sending = true;
        lostSince = 0;
        refresh();
        $result.addClass('d-none');
        showProgress('正在向商店确认版本', 2);
        $progress[0].scrollIntoView({ block: 'nearest' });
        pollLater();
        $.xpost($form.attr('action'), $form.serialize() + (repair ? '&repair=1' : ''), function (code, message, res) {
            sending = false;
            if (res && res.safe_token) $form.find('[name="safe_token"]').val(res.safe_token);
            // 已转到后台进行，或者没有收到完整的回复（网关超时等）：都以查到的进度为准
            if (!res || res.started) return;
            if (code == 0) finish(true, message + '，页面即将刷新。');
            else if (res.reason_code === 'lock_busy') showResult('warning', message); // 接着显示那次升级的进度
            else fail(res.reason_code, message);
        });
    }

    $('#upgradeStart').on('click', function () {
        if (needsMigration() && !$confirmMigration.prop('checked')) {
            showResult('warning', '这个版本附带数据库迁移脚本。请先备份数据库，再勾选上面的确认。');
            $confirmMigration.trigger('focus');
            return;
        }
        window.nnConfirm({
            title: '升级到 ' + view.cloud_version + '？',
            sub: '当前版本 ' + view.version,
            tone: 'warning',
            callout: '请确认已经备份数据库。默认模板 template/default/ 可能被覆盖，直接改过它的请先另存为自己的主题。',
            cards: [
                { label: '会被覆盖', text: '程序文件，以及升级包里带的模板和插件文件' },
                { label: '不会改动', text: '站点配置、data/、upload/，以及已有的 robots.txt、favicon.ico、static/logo.png' }
            ],
            confirmText: '开始升级'
        }, function () { send(false); });
    });

    $('#upgradeRepair').on('click', function () {
        window.nnConfirm({
            title: '重新安装 ' + view.version + '？',
            sub: '同版本修复安装，不执行数据库迁移',
            tone: 'warning',
            callout: '直接改过的程序文件和默认模板 template/default/ 会恢复成出厂内容，需要保留的请先备份。',
            confirmText: '开始修复安装'
        }, function () { send(true); });
    });

    $confirmRepair.on('change', refresh);
    $form.on('submit', function () { return false; });

    $('#upgradeCheck').on('click', function () {
        var $btn = $(this).button('loading');
        window.nnUpgradeCheck(true, function (ok) {
            $btn.button('reset');
            if (!ok) $('[data-upgrade="note"]').text('没有查到结果，请刷新页面后重试。');
        });
    });

    $(document).on('nn:upgrade-checked', function (e, res) {
        view = res.update;
        $.each(res.env, function (i, row) {
            var $row = $('[data-env="' + row.key + '"]');
            $row.find('.badge').attr('class', 'badge ' + boot.states[row.state][0]).text(boot.states[row.state][1]);
            $row.find('[data-env-detail]').text(row.detail);
            $row.find('[data-env-items]').text(row.items.join('\n'));
        });
        refresh();
    });

    refresh();
    if (busy) poll();
})(jQuery);
