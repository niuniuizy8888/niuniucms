/* 广告管理（ad.html）：新建、编辑、删除广告，上传图片，预览缩略图，自动插入开关 */
(function ($) {
    var boot = JSON.parse(document.getElementById('nnPageBoot').textContent);
    var body = $('body');
    var modal = $('#ad_manage');
    var safeToken = boot.safe_token;

    // 「结束天数」输入框的原始提示；编辑时会被换成「目前剩 X 天，留空不改动」，新建时要换回来
    function adDaysInput() {
        var input = modal.find('input[name="days"]');
        if (input.data('defaultPlaceholder') === undefined) input.data('defaultPlaceholder', input.attr('placeholder') || '');
        return input;
    }

    function adResetForm() {
        modal.find('input[name="id"]').val('0');
        modal.find('input[name="name"]').val('');
        modal.find('input[name="url"]').val('');
        modal.find('input[name="img_url"]').val('');
        var daysInput = adDaysInput();
        daysInput.val('30').attr('placeholder', daysInput.data('defaultPlaceholder'));
        modal.find('input[name="area"]').prop('checked', false);
        modal.find('input[name="area"][value="all"]').prop('checked', true);
        modal.find('#ad_manage_label').text('添加广告');
        modal.data('mode', 'create');
    }

    function adShowModal() {
        if (window.bootstrap && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(modal[0]).show();
        } else {
            modal.modal('show');
        }
    }

    body.on('click', 'a.ad-add', function (e) {
        e.preventDefault();
        adResetForm();
        adShowModal();
        return false;
    });

    body.on('click', 'a.edit', function (e) {
        e.preventDefault();
        var $a = $(this);
        var id = $a.attr('data-id') || '0';
        var name = $a.attr('data-name') || '';
        var url = $a.attr('data-url') || '';
        var imgUrl = $a.attr('data-img-url') || '';
        var area = $a.attr('data-area') || 'all';
        var endTime = parseInt($a.attr('data-end-time'), 10) || 0;
        var left = Math.ceil((endTime - Date.now() / 1000) / 86400);
        var state = !endTime ? '目前不过期' : (left > 0 ? '目前剩 ' + left + ' 天' : '目前已过期');
        modal.find('input[name="id"]').val(id);
        modal.find('input[name="name"]').val(name);
        modal.find('input[name="url"]').val(url);
        modal.find('input[name="img_url"]').val(imgUrl);
        adDaysInput().val('').attr('placeholder', state + '，留空不改动');
        var jareas = modal.find('input[name="area"]').prop('checked', false);
        var jarea = jareas.filter(function () { return this.value === area; });
        (jarea.length ? jarea : jareas.filter('[value="all"]')).prop('checked', true);
        modal.find('#ad_manage_label').text('编辑广告');
        modal.data('mode', 'edit');
        adShowModal();
        return false;
    });

    body.on('click', 'button.create', function () {
        var name = modal.find('input[name="name"]').val();
        var url = modal.find('input[name="url"]').val();
        var img_url = modal.find('input[name="img_url"]').val();
        var area = modal.find('input[name="area"]:checked').val();
        var days = modal.find('input[name="days"]').val();
        var id = modal.find('input[name="id"]').val();
        var mode = modal.data('mode') || 'create';
        var payload = {name:name, url:url, img_url:img_url, area:area, days:days, safe_token:safeToken};
        if (mode === 'edit' && parseInt(id, 10) > 0) {
            payload.type = 2;
            payload.id = id;
        } else {
            payload.type = 1;
        }
        $.xpost(xn.url('ad', '', true), payload, function (code, message) {
            if (code == 0) {
                window.location.reload();
            } else {
                $.alert(message);
            }
        });
        return false;
    });
    body.on('click', 'button.upload', function () {
        $('#ad_upload').val('');
        $('#ad_upload').trigger('click');
    });
    body.on('change', '#ad_upload', function () {
        var f = this.files && this.files[0] ? this.files[0] : null;
        if (!f) return;
        var reader = new FileReader();
        reader.onload = function (e) {
            var data = e.target.result;
            $.xpost(xn.url('ad', '', true), {type:3,data:data,filename:f.name,safe_token:safeToken}, function (code, message) {
                if (code == 0) {
                    if (message && message.url) {
                        modal.find('input[name="img_url"]').val(message.url);
                    }
                } else {
                    $.alert(message);
                }
            });
        };
        reader.readAsDataURL(f);
    });
    body.on('click', 'a.delete', function (e) {
        e.preventDefault();
        var $el = $(this), href = $el.data('href'), $tr = $el.closest('tr');
        window.nnConfirm({
            title: '确认删除该广告位？',
            message: '删除后前台对应位置的广告内容将停止展示。',
            tone: 'danger',
            confirmText: '确认删除'
        }, function () {
            $.xpost(href, {type:0,safe_token:safeToken}, function (code, message) {
                if (code == 0) {
                    if (window.showToast) window.showToast('广告已删除', 'success');
                    $tr.fadeOut(160, function () {
                        $tr.remove();
                        if ($('table.table tbody tr').length === 0) window.location.reload();
                    });
                } else {
                    $.alert(message);
                }
            });
        });
        return false;
    });

    // 缩略图没加载出来：图片在外站可能是好的，这里只能说明当前浏览器的情况
    function thumbFailed(img) {
        if (!img.classList || !img.classList.contains('nn-admin-ad-thumb') || img.style.display === 'none') return;
        img.style.display = 'none';
        $('<small class="text-danger d-block"></small>').text('当前浏览器加载失败（图床异常或被广告拦截插件屏蔽）').insertAfter(img);
    }
    // 图片的 error 事件不冒泡，只能在捕获阶段监听
    document.addEventListener('error', function (e) { thumbFailed(e.target); }, true);
    // 脚本执行前就已经失败的图片在这里补处理
    $('.nn-admin-ad-thumb').each(function () {
        if (this.complete && !this.naturalWidth) thumbFailed(this);
    });

    // 已过期的外站图片不自动加载，点了才请求
    body.on('click', '.ad-preview', function () {
        var img = document.createElement('img');
        img.className = 'nn-admin-ad-thumb';
        img.alt = '';
        img.referrerPolicy = 'no-referrer';
        img.src = this.getAttribute('data-preview-src');
        $(this).replaceWith(img);
    });

    body.on('change', '#adAutoInject', function () {
        var box = this;
        box.disabled = true;
        $.xpost(xn.url('ad', '', true), {type:4,enabled:box.checked ? 1 : 0,safe_token:safeToken}, function (code, message) {
            if (code == 0) {
                window.location.reload();
            } else {
                box.checked = !box.checked;
                box.disabled = false;
                $.alert(message);
            }
        });
    });

    modal.on('hidden.bs.modal', function () {
        adResetForm();
    });

    // 原生 <dialog> 使用说明弹窗：兼容不支持 Invoker Commands / closedby 的浏览器
    var helpDialog = document.getElementById('ad_help');
    if (helpDialog) {
        if (!('commandForElement' in HTMLButtonElement.prototype)) {
            body.on('click', '.ad-help-btn', function () {
                if (!helpDialog.open) helpDialog.showModal();
            });
            helpDialog.addEventListener('click', function (e) {
                if (e.target.closest('[data-dialog-close="ad_help"]')) helpDialog.close();
            });
        }
        if (!('closedBy' in HTMLDialogElement.prototype)) {
            var outsideDialog = function (e) {
                var r = helpDialog.getBoundingClientRect();
                return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
            };
            var pressedOutside = false;
            helpDialog.addEventListener('pointerdown', function (e) {
                pressedOutside = outsideDialog(e);
            });
            helpDialog.addEventListener('pointerup', function (e) {
                if (pressedOutside && outsideDialog(e)) helpDialog.close();
                pressedOutside = false;
            });
        }
    }
})(jQuery);
