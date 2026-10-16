/**
 * Accessibility fixes.
 *
 * Loaded only while the "accessibility fixes" option is on. See section 2c of
 * ja-performance.php, which enqueues this file and explains the measurements.
 *
 * Three things that CSS cannot do, each one a finding from the audit tool on
 * 12 October 2026:
 *
 * 1. button-name. The Google reviews widget renders its carousel arrows as bare
 *    <button> elements with no text and no label, so a screen reader announces
 *    "button" and nothing else. Four of them on the homepage.
 * 2. select-name. The form plugin hides its field labels with display:none, so the
 *    accessibility tree computes an empty name. Measured directly against the tree:
 *    role combobox, name ''. Six dropdowns on the contact page. Copying the label
 *    text into aria-label fixes the name without touching a single pixel of layout,
 *    which is why this is done here and not in the stylesheet.
 * 3. The video poster images carry the placeholder alt "youtube-video-thumbnail",
 *    which is worse for a screen reader than nothing at all. The play button beside
 *    each poster already carries the real name ("Play video"), so the poster is
 *    decoration and should be marked as such.
 *
 * Everything here is idempotent and re-runs, because the reviews widget swaps its
 * slides in after load and rebuilds the arrows with them.
 */
(function () {
  'use strict';

  function nameCarouselButtons() {
    var map = [
      { sel: '.grw-prev', label: 'Previous review' },
      { sel: '.grw-next', label: 'Next review' }
    ];
    var named = 0;
    map.forEach(function (item) {
      document.querySelectorAll(item.sel).forEach(function (btn) {
        if (btn.getAttribute('aria-label') === item.label) { return; }
        btn.setAttribute('aria-label', item.label);
        if (!btn.getAttribute('title')) { btn.setAttribute('title', item.label); }
        named++;
      });
    });
    return named;
  }

  function labelFormFields() {
    var fixed = 0;
    document.querySelectorAll('.gform_wrapper label.gfield_label[for]').forEach(function (lbl) {
      var field = document.getElementById(lbl.getAttribute('for'));
      if (!field) { return; }
      if (field.getAttribute('aria-label') || field.getAttribute('aria-labelledby')) { return; }
      var text = (lbl.textContent || '').replace(/\s+/g, ' ').trim().replace(/\*+$/, '').trim();
      if (!text) { return; }
      field.setAttribute('aria-label', text);
      fixed++;
    });
    return fixed;
  }

  function fixPosterAlts() {
    var fixed = 0;
    document.querySelectorAll('.uabb-video__play img').forEach(function (img) {
      if (img.getAttribute('alt') === '') { return; }
      img.setAttribute('alt', '');
      fixed++;
    });
    return fixed;
  }

  function run(where) {
    var result = {
      where: where,
      buttons: nameCarouselButtons(),
      fields: labelFormFields(),
      posters: fixPosterAlts()
    };
    // Kept on window so the fix can be verified from the browser instead of assumed.
    window.__jaA11y = result;
    return result;
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { run('dom'); });
  } else {
    run('immediate');
  }

  window.addEventListener('load', function () {
    run('load');
    // The reviews widget re-renders its arrows shortly after load.
    setTimeout(function () { run('late'); }, 2500);
  });
})();
