/* 定时采集弹窗（collection_schedule.html，采集列表页与任务管理页共用）：生成并复制计划任务命令 */
(function () {
    var boot = JSON.parse(document.getElementById('nnScheduleBoot').textContent);
    var code = '', modal = document.getElementById('scheduleModal');
    // 从当前页面保留公网协议、端口和安装目录，避免反代传给 PHP 的 Host 丢失端口。
    var base = new URL('.', window.location.href).href.replace(/\/$/, '');
    // 部分宝塔版本的非 root 任务用 bash -c 单引号包住整条命令；参数用双引号并转义 shell 展开字符。
    function quote(s) { return '"' + s.replace(/[\\"$`]/g, '\\$&') + '"'; }
    function command() {
        var hours = document.getElementById('scheduleHours').value;
        var endpoint = (base + '/api.php?route=collect&code=' + encodeURIComponent(code) + '&h=' + hours).replace(/'/g, '%27');
        document.getElementById('scheduleCommand').value = 'curl -fsSL --connect-timeout 15 --max-time 3600 --max-redirs 10000 -H ' + quote('X-NNCMS-Token: ' + boot.collect_token) + ' ' + quote(endpoint);
        document.getElementById('copyScheduleResult').textContent = '';
    }
    modal.addEventListener('show.bs.modal', function (e) {
        if (!e.relatedTarget) return;
        code = e.relatedTarget.dataset.source;
        document.getElementById('scheduleTitle').textContent = e.relatedTarget.dataset.name + ' · 定时采集';
        command();
    });
    document.getElementById('scheduleHours').addEventListener('change', command);
    document.getElementById('copySchedule').addEventListener('click', function () {
        command();
        var field = document.getElementById('scheduleCommand'), result = document.getElementById('copyScheduleResult');
        function fallback() { field.select(); result.textContent = '请按 Ctrl+C 复制'; }
        if (!navigator.clipboard) { fallback(); return; }
        navigator.clipboard.writeText(field.value).then(function () { result.textContent = '已复制，请替换宝塔中的旧命令'; }).catch(fallback);
    });
})();
