/* 采集列表（collection_list.html，视频与文章共用）：云端异步采集弹窗、资源站搜索 */
(function () {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var asyncToken = boot.async_token, asyncSource = '', asyncBusy = false;
    var modal = document.getElementById('asyncModal'), actions = document.getElementById('asyncActions');
    var cloudStatuses = {pending: '等待执行', running: '采集中', done: '已完成', stopped: '已停止（断点保留）', error: '采集异常', timeout: '超时'};

    modal.addEventListener('show.bs.modal', function (e) {
        asyncSource = e.relatedTarget.dataset.source;
        document.getElementById('asyncTitle').textContent = e.relatedTarget.dataset.name + ' · 云端异步采集';
        document.getElementById('asyncResult').hidden = true;
        document.getElementById('asyncProgress').hidden = true;
        actions.textContent = '';
        [['register', '注册'], ['start', '启动'], ['pause', '暂停'], ['stop', '停止'], ['status', '查看进度']].forEach(function (x) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn ' + (x[0] === 'start' ? 'btn-primary' : 'btn-outline-secondary');
            b.textContent = x[1];
            b.dataset.cloudAction = x[0];
            actions.appendChild(b);
        });
    });
    modal.addEventListener('hide.bs.modal', function (e) { if (asyncBusy) e.preventDefault(); });

    function requestCloudAction(action) {
        return fetch(boot.async_url, {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
            body: new URLSearchParams({operation: action, code: asyncSource, safe_token: asyncToken})
        }).then(function (response) {
            var nextToken = response.headers.get('X-NNCMS-CSRF-Token');
            if (nextToken) asyncToken = nextToken;
            if (!response.ok) throw Error('请求失败（' + response.status + '）');
            return response.json();
        });
    }
    function showCloudProgress(result) {
        var progress = document.getElementById('asyncProgress');
        var task = result.task;
        progress.hidden = false;
        progress.classList.toggle('warn', !task);
        if (!task) {
            progress.textContent = '暂未取得任务进度。' + (result.message || '请稍后点击查看进度。');
            return;
        }
        progress.textContent = '状态：' + (cloudStatuses[task.status] || task.status) + ' · 已完成 ' + task.progress + ' / ' + task.count + ' 页 · 失败 ' + task.fail + ' 页' + (task.last_error ? ' · ' + task.last_error : '');
    }
    actions.addEventListener('click', async function (event) {
        var button = event.target.closest('[data-cloud-action]');
        if (!button || asyncBusy) return;
        var action = button.dataset.cloudAction;
        var resultBox = document.getElementById('asyncResult');
        var buttons = document.querySelectorAll('#asyncActions button');
        asyncBusy = true;
        buttons.forEach(function (item) { item.disabled = true; });
        resultBox.hidden = false;
        resultBox.classList.remove('warn');
        resultBox.textContent = '正在' + button.textContent + '…';
        document.getElementById('asyncProgress').hidden = true;
        try {
            var result = await requestCloudAction(action);
            resultBox.textContent = result.message || '操作完成';
            resultBox.classList.toggle('warn', result.code !== 0);
            if (result.task) showCloudProgress(result);
            if (action === 'start' && result.code === 0) {
                try { showCloudProgress(await requestCloudAction('status')); }
                catch (error) { showCloudProgress({message: error.message}); }
            }
        } catch (error) {
            resultBox.textContent = error.message;
            resultBox.classList.add('warn');
        } finally {
            asyncBusy = false;
            buttons.forEach(function (item) { item.disabled = false; });
        }
    });

    /* 从云端登记页带着一次性参数回来：去掉地址里的参数，直接打开对应来源并启动 */
    var startup = new URL(location.href);
    if (startup.searchParams.has('cloud_start')) {
        startup.searchParams.delete('cloud_start');
        history.replaceState(null, '', startup);
    }
    if (boot.cloud_start) {
        var trigger = Array.from(document.querySelectorAll('[data-bs-target="#asyncModal"]')).find(function (b) { return b.dataset.source === boot.cloud_start; });
        if (trigger) {
            bootstrap.Modal.getOrCreateInstance(modal).show(trigger);
            document.querySelector('#asyncActions [data-cloud-action="start"]').click();
        }
    }
    document.getElementById('sourceSearch').addEventListener('input', function (e) {
        document.querySelectorAll('[data-source-name]').forEach(function (r) { r.hidden = !r.dataset.sourceName.toLowerCase().includes(e.target.value.toLowerCase()); });
    });
})();
