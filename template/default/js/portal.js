
// portal.js - portal (front) global behavior, extracted from inline <script> in
// public/include.html + public/head.html + search.html
(function() {
  'use strict';

  // ---- search form submit (from public/head.html; config on data-* attrs) ----
  window.handleSearch = function(form) {
    if (!form || !form.querySelector) return false;
    var input = form.querySelector('input[name="keyword"]');
    var keyword = input && input.value ? input.value.replace(/^\s+|\s+$/g, '') : '';
    if (!keyword) {
      if (input && input.focus) input.focus();
      return false;
    }
    var rw = parseInt(form.getAttribute('data-rewrite') || '0', 10) || 0;
    var base = form.getAttribute('data-search') || '';
    var enc = encodeURIComponent(keyword);
    // search-hot 是热词接口地址，搜索「hot」时带上页码避开
    if (rw > 0 && keyword === 'hot') enc = rw === 1 ? 'hot-1' : 'hot/1';
    if (rw === 0) {
      var sep = base.indexOf('?') === -1 ? '?' : '&';
      window.location.href = base + sep + 'keyword=' + enc;
      return false;
    } else if (rw === 1) {
      var b1 = base.replace(/^\/\?/, '/').replace(/\.html$/i, '');
      window.location.href = b1.replace(/\/$/, '') + '-' + enc + '.html';
      return false;
    } else if (rw === 2) {
      var b2 = base.replace(/\.html$/i, '').replace(/\/$/, '');
      window.location.href = b2 + '/' + enc + '.html';
      return false;
    } else if (rw === 3) {
      var b3 = base.replace(/\.html$/i, '').replace(/\/$/, '');
      window.location.href = b3 + '/' + enc;
      return false;
    }
    return false;
  };

  // ---- page load animation (from public/include.html) ----
  window.addEventListener('load', function() {
    setTimeout(function() {
      var loading = document.querySelector('.loading');
      if (loading) loading.classList.add('hidden');
      document.body.classList.add('page-loaded');
    }, 300);
  });

  // ---- 返回上一页（带 data-nn-back 的链接，如 404 页）：没有上一页时（新标签页打开）照 href 走 ----
  document.addEventListener('click', function(e) {
    var back = e.target && e.target.closest ? e.target.closest('[data-nn-back]') : null;
    if (!back || window.history.length < 2) return;
    e.preventDefault();
    window.history.back();
  });

  document.addEventListener('DOMContentLoaded', function() {

    // search count fill (from search.html: $('.hl-total').html('{$num}'))
    document.querySelectorAll('.hl-total').forEach(function(el) {
      var c = el.getAttribute('data-count');
      if (c !== null) el.textContent = c;
    });

    // ---- search box interaction (from public/include.html) ----
    var searchInput = document.getElementById('searchInput');
    var searchWrap = document.getElementById('searchWrap');
    if (searchInput && searchWrap) {
      searchInput.addEventListener('focus', function() {
        searchWrap.classList.remove('hidden');
        requestAnimationFrame(function() {
          searchWrap.style.opacity = '1';
          searchWrap.style.transform = 'scaleY(1)';
        });
      });
      document.addEventListener('click', function(e) {
        if (!searchInput.contains(e.target) && !searchWrap.contains(e.target)) {
          searchWrap.style.opacity = '0';
          searchWrap.style.transform = 'scaleY(0.95)';
          setTimeout(function() {
            searchWrap.classList.add('hidden');
          }, 250);
        }
      });
    }

    // ---- back to top (from public/include.html) ----
    var backTop = document.getElementById('backTop');
    if (backTop) {
      var scrollTimeout;
      window.addEventListener('scroll', function() {
        if (scrollTimeout) cancelAnimationFrame(scrollTimeout);
        scrollTimeout = requestAnimationFrame(function() {
          if (window.scrollY > 300) {
            backTop.classList.remove('d-none');
            backTop.style.opacity = '1';
          } else {
            backTop.style.opacity = '0';
            setTimeout(function() {
              backTop.classList.add('d-none');
            }, 250);
          }
        });
      }, { passive: true });
      backTop.addEventListener('click', function() {
        window.scrollTo({ top: 0, behavior: 'smooth' });
      });
    }

    // ---- lazy image enhance (from public/include.html) ----
    if ('IntersectionObserver' in window) {
      var imageObserver = new IntersectionObserver(function(entries) {
        entries.forEach(function(entry) {
          if (entry.isIntersecting) {
            var img = entry.target;
            if (img.dataset.src) { img.src = img.dataset.src; img.removeAttribute('data-src'); }
            img.classList.add('loaded');
            imageObserver.unobserve(img);
          }
        });
      }, { rootMargin: '50px 0px', threshold: 0.01 });
      document.querySelectorAll('img[data-src], img.lazy, img[loading="lazy"]').forEach(function(img) {
        imageObserver.observe(img);
      });
    }

    // ---- scroll reveal (from public/include.html) ----
    if ('IntersectionObserver' in window) {
      var animateObserver = new IntersectionObserver(function(entries) {
        entries.forEach(function(entry) {
          if (entry.isIntersecting) {
            entry.target.classList.add('animate-visible');
            animateObserver.unobserve(entry.target);
          }
        });
      }, { rootMargin: '0px 0px -50px 0px', threshold: 0.1 });
      document.querySelectorAll('.animate-on-scroll').forEach(function(el) {
        animateObserver.observe(el);
      });
    }

    // ---- video card touch feedback (from public/include.html) ----
    document.querySelectorAll('.video-card, .topic-details-card').forEach(function(card) {
      card.addEventListener('touchstart', function() { this.style.transform = 'scale(0.98)'; }, { passive: true });
      card.addEventListener('touchend', function() { this.style.transform = ''; }, { passive: true });
    });

    // 导航高亮改由服务端输出 active（$nav_active/$nav_home/$nav_pku，见 core/model/view.php nn_nav_state）；
    // 原 pathname 比对在 query 形态 URL 下恒命中首页，已移除。

    // ---- 筛选行：横向滚动行把选中项滚入可视区（只动行自身 scrollLeft，不滚页面） ----
    document.querySelectorAll('.nn-row-opts').forEach(function(row) {
      var on = row.querySelector('.filter-item.active');
      if (on && row.scrollWidth > row.clientWidth) row.scrollLeft = Math.max(0, on.offsetLeft - row.offsetLeft - 48);
    });

    // ---- mobile sidebar (from public/head.html) ----
    var mobileMenuBtn = document.getElementById('mobileMenuBtn');
    var mobileSidebar = document.getElementById('mobileSidebar');
    var sidebarOverlay = document.getElementById('sidebarOverlay');
    var closeSidebarBtn = document.getElementById('closeSidebarBtn');
    var sidebarContent = document.getElementById('sidebarContent');
    // 打开时：按钮标 aria-expanded、焦点移入菜单、锁住背后页面滚动；Esc 关闭，Tab 在菜单内循环；关闭后焦点回到按钮
    var sidebarOpen = false;
    function sidebarFocusables() {
      return Array.prototype.filter.call(sidebarContent.querySelectorAll('a[href], button:not([disabled]), input, [tabindex]:not([tabindex="-1"])'), function(el) { return el.offsetParent !== null; });
    }
    function onSidebarKey(e) {
      if (e.key === 'Escape') { e.preventDefault(); closeSidebar(); return; }
      if (e.key !== 'Tab') return;
      var f = sidebarFocusables();
      if (!f.length) return;
      var first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
    function openSidebar() {
      if (sidebarOpen || !mobileSidebar || !sidebarContent) return;
      sidebarOpen = true;
      mobileSidebar.classList.remove('hidden');
      mobileMenuBtn.setAttribute('aria-expanded', 'true');
      document.documentElement.style.overflow = 'hidden';
      document.addEventListener('keydown', onSidebarKey);
      setTimeout(function() {
        sidebarContent.classList.remove('-translate-x-full');
        (closeSidebarBtn || sidebarFocusables()[0] || sidebarContent).focus();
      }, 10);
    }
    function closeSidebar() {
      if (!sidebarOpen) return;
      sidebarOpen = false;
      sidebarContent.classList.add('-translate-x-full');
      mobileMenuBtn.setAttribute('aria-expanded', 'false');
      document.documentElement.style.overflow = '';
      document.removeEventListener('keydown', onSidebarKey);
      setTimeout(function() { mobileSidebar.classList.add('hidden'); }, 300);
      mobileMenuBtn.focus();
    }
    if (mobileMenuBtn) {
      mobileMenuBtn.setAttribute('aria-expanded', 'false');
      mobileMenuBtn.setAttribute('aria-controls', 'mobileSidebar');
      mobileMenuBtn.addEventListener('click', openSidebar);
    }
    if (closeSidebarBtn) closeSidebarBtn.addEventListener('click', closeSidebar);
    if (sidebarOverlay) sidebarOverlay.addEventListener('click', closeSidebar);
  });

  // 页面切换动画改用 CSS @view-transition（responsive.css）：原先拦截所有站内链接点击、
  // 在 startViewTransition 回调里改 location，会先截屏再跳转，拖慢每次点击，也绕过了浏览器的正常导航。

  // ---- 图片加载失败：海报换成占位图，广告整条去掉，避免出现空白卡片或替代文字 ----
  var NOPIC = (document.querySelector('link[href*="css/style.css"]') || {}).href;
  NOPIC = NOPIC ? NOPIC.replace(/css\/style\.css.*$/, 'images/nopic.svg') : '';
  function imgFailed(img) {
    if (!img || img.tagName !== 'IMG' || img.dataset.nnFailed) return;
    img.dataset.nnFailed = '1';
    var ads = img.closest('.nn-ads'), ad = img.closest('.nn-ad') || (ads && img);
    if (ad) {
      ad.remove();
      if (ads && !ads.querySelector('img, .nn-ad')) ads.remove(); // 一条都不剩，外框也去掉
      return;
    }
    if (NOPIC && img.src !== NOPIC) { img.classList.add('nn-img-failed'); img.src = NOPIC; }
  }
  document.addEventListener('error', function(e) { imgFailed(e.target); }, true);
  // 脚本是 defer 加载，执行前就失败的图片在这里补处理
  document.querySelectorAll('img').forEach(function(img) {
    if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) imgFailed(img);
  });

  // ---- 详情页简介：超过约 5 行时折叠，给出「展开全部 / 收起」 ----
  document.querySelectorAll('.nn-intro').forEach(function(box) {
    box.classList.add('nn-intro-collapsed');
    if (box.scrollHeight <= box.clientHeight + 4) { box.classList.remove('nn-intro-collapsed'); return; }
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'nn-intro-toggle';
    btn.textContent = '展开全部';
    btn.setAttribute('aria-expanded', 'false');
    btn.addEventListener('click', function() {
      var open = box.classList.toggle('nn-intro-collapsed') === false;
      btn.textContent = open ? '收起' : '展开全部';
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    box.parentNode.insertBefore(btn, box.nextSibling);
  });
})();
