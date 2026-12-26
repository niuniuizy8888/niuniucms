/* 采集结果页（api_res.html）：允许自动继续时，按服务端给的毫秒数提交下一批 */
(function () {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    setTimeout(function () {
        var form = document.getElementById('apiNextForm');
        /* 走原型调用：表单里若有名为 submit 的控件会遮蔽 form.submit 方法 */
        if (form) HTMLFormElement.prototype.submit.call(form);
    }, Number(boot.delay) || 1000);
})();
