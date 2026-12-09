// Loaded in the head of every page, before the stylesheet: it sets data-theme before first paint, then wires the moon button.
(function () {
  var KEY = 'intakt-theme';
  var root = document.documentElement;
  var stored;
  try { stored = localStorage.getItem(KEY); } catch (e) {}
  root.dataset.theme = (stored === 'light' || stored === 'dark') ? stored : (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');

  var wire = function () {
    document.querySelectorAll('[data-theme-toggle]').forEach(function (b) {
      var sync = function () { b.setAttribute('aria-pressed', root.dataset.theme === 'dark' ? 'true' : 'false'); };
      sync();
      b.addEventListener('click', function () {
        root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
        try { localStorage.setItem(KEY, root.dataset.theme); } catch (e) {}
        sync();
      });
    });
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', wire);
  } else {
    wire();
  }
})();
