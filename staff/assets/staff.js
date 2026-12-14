// HLTS staff app: the phone menu.
(function () {
  'use strict';

  // ---- Phone menu ----
  var toggle = document.querySelector('[data-menu]');
  if (toggle) {
    var setOpen = function (open) {
      document.body.classList.toggle('menu-open', open);
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    toggle.addEventListener('click', function (e) {
      e.stopPropagation();
      setOpen(!document.body.classList.contains('menu-open'));
    });
    // Tap outside the menu, or press Escape, to close it.
    document.addEventListener('click', function (e) {
      var side = document.getElementById('side');
      if (document.body.classList.contains('menu-open') && side && !side.contains(e.target)) setOpen(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') setOpen(false);
    });
  }
})();
