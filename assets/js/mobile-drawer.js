(function () {
  function bindDrawer(config) {
    var drawer = document.getElementById(config.drawerId);
    var backdrop = document.getElementById(config.backdropId);
    var openBtns = document.querySelectorAll(config.openSelector);
    var closeBtns = document.querySelectorAll(config.closeSelector);
    if (!drawer || !openBtns.length) return;

    var openClass = config.openClass || 'is-open';

    function setOpen(next) {
      drawer.classList.toggle(openClass, next);
      if (backdrop) backdrop.classList.toggle('is-open', next);
      document.body.classList.toggle('drawer-scroll-locked', next);
      drawer.setAttribute('aria-hidden', next ? 'false' : 'true');
      openBtns.forEach(function (btn) {
        btn.setAttribute('aria-expanded', next ? 'true' : 'false');
      });
    }

    openBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        setOpen(!drawer.classList.contains(openClass));
      });
    });

    closeBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        setOpen(false);
      });
    });

    if (backdrop) {
      backdrop.addEventListener('click', function () {
        setOpen(false);
      });
    }

    drawer.querySelectorAll('a').forEach(function (link) {
      link.addEventListener('click', function () {
        setOpen(false);
      });
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && drawer.classList.contains(openClass)) {
        setOpen(false);
      }
    });
  }

  function init() {
    bindDrawer({
      drawerId: 'site-mobile-drawer',
      backdropId: 'site-drawer-backdrop',
      openSelector: '.mobile-nav-toggle',
      closeSelector: '.site-drawer-close',
      openClass: 'is-open'
    });

    bindDrawer({
      drawerId: 'kds-sidebar-drawer',
      backdropId: 'kds-drawer-backdrop',
      openSelector: '#kds-drawer-toggle',
      closeSelector: '#kds-drawer-close',
      openClass: 'is-drawer-open'
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
