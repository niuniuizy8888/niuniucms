/* 快速入库结果页（api_fast_res.html）：还有下一批时 1 秒后自动继续 */
setTimeout(function () {
    var form = document.getElementById('fastdb-next-form');
    /* 表单内有 id="submit" 的按钮，会遮蔽 form.submit 方法，必须走原型调用 */
    if (form) HTMLFormElement.prototype.submit.call(form);
}, 1000);
