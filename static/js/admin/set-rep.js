/* 地址替换（set_rep.html）：云端替换记录的本页过滤 */
(function () {
    var box = document.getElementById('repFilter');
    if (!box) return;
    box.addEventListener('input', function () {
        var kw = this.value.trim().toLowerCase();
        var rows = document.querySelectorAll('tr.rep-row');
        for (var i = 0; i < rows.length; i++) {
            var hit = kw === '' || (rows[i].getAttribute('data-rep') || '').indexOf(kw) !== -1;
            rows[i].style.display = hit ? '' : 'none';
        }
    });
})();
