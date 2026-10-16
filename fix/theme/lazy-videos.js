/**
 * lazy-videos.js
 *
 * PURPOSE
 * The four video modules cost 1.7 MB and four iframe documents. The video
 * module plugin renders a poster plus a `data-src`, then replaces the module's
 * inner HTML with a live <iframe> on init.
 *
 * Fix: take `data-src` away before that plugin's script runs, keep the URL in
 * our own attribute, and build the iframe only on click. It never sees a video
 * to load, so the player never downloads.
 *
 * WHY THIS FILE IS SELF-HEALING  (learned the hard way, 11 Oct)
 * Removing data-src does not stop the module's init. It still runs and still
 * replaces the module's inner HTML, but with an <iframe> that has NO src.
 * Two consequences, both measured in a real browser:
 *
 *   - the poster image is destroyed, so the visitor sees an empty black box
 *     (the play div had height 0, the iframe 372x209 and blank, no <img> left),
 *   - and anything we appended inside the module is destroyed with it, while
 *     `data-ja-facade="ready"` SURVIVES, because innerHTML only replaces
 *     children and that marker lives on the element's own attribute.
 *
 * So a marker is not proof the facade is intact, and one pass on
 * DOMContentLoaded is not enough because the wipe can land after it. Every
 * pass now tests for the button itself, and each module carries its own
 * observer that re-applies the facade if the module tears it down. The observer
 * cannot loop: once the button exists the handler returns immediately.
 *
 * The hero row's background video is NOT handled here on purpose. The page
 * builder creates the fallback image as part of its video init, so pulling the
 * video id out from under it risks a hero with no image at all. Change that in
 * the row settings instead.
 *
 * LOAD THIS FROM THE HEAD, not the footer, or the timing argument above does
 * not hold. Enqueue with $in_footer = false.
 */
(function () {
  'use strict';

  var SRC_ATTR = 'data-ja-src';
  var LOCAL_POSTER_BASE = ''; // e.g. '/wp-content/uploads/posters/'
  var POSTER_W = 1280;
  var POSTER_H = 720;

  /* --------------------------------------- pre-empt the video module init */

  function preempt(root) {
    if (!root || !root.querySelectorAll) { return; }
    root.querySelectorAll('.uabb-video__play[data-src]').forEach(function (el) {
      el.setAttribute(SRC_ATTR, el.getAttribute('data-src'));
      el.removeAttribute('data-src');
    });
  }

  // Watch for the parser inserting the modules, and take the attribute away.
  var pendingObserver = new MutationObserver(function (records) {
    for (var i = 0; i < records.length; i++) {
      for (var j = 0; j < records[i].addedNodes.length; j++) {
        var node = records[i].addedNodes[j];
        if (node.nodeType !== 1) { continue; }
        if (node.classList && node.classList.contains('uabb-video__play')) {
          preempt(node.parentNode || node);
        } else {
          preempt(node);
        }
      }
    }
  });
  try {
    pendingObserver.observe(document, { childList: true, subtree: true });
  } catch (e) { /* not observable yet, the passes below still cover it */ }
  preempt(document);

  function stopPreempt() {
    try { pendingObserver.disconnect(); } catch (e) {}
  }

  /* ------------------------------------------------------------- the facade */

  function videoId(url) {
    var m = /(?:embed\/|v=|youtu\.be\/)([A-Za-z0-9_-]{6,})/.exec(url || '');
    return m ? m[1] : null;
  }

  function posterFor(id) {
    return LOCAL_POSTER_BASE
      ? LOCAL_POSTER_BASE + 'yt-' + id + '-640.avif'
      : 'https://i.ytimg.com/vi_webp/' + id + '/sddefault.webp';
  }

  var PLAY_SVG =
    '<svg viewBox="0 0 68 48" aria-hidden="true" width="68" height="48" focusable="false">' +
    '<path d="M66.5 7.7a8.6 8.6 0 0 0-6-6C55.2 0 34 0 34 0S12.8 0 7.5 1.7a8.6 8.6 0 0 0-6 6A89 89 0 0 0 0 24a89 89 0 0 0 1.5 16.3 8.6 8.6 0 0 0 6 6C12.8 48 34 48 34 48s21.2 0 26.5-1.7a8.6 8.6 0 0 0 6-6A89 89 0 0 0 68 24a89 89 0 0 0-1.5-16.3z" fill="#f00"/>' +
    '<path d="M45 24 27 14v20z" fill="#fff"/></svg>';

  function startPlaying(play, src, event) {
    if (event) {
      event.preventDefault();
      event.stopImmediatePropagation();
    }
    play.dataset.jaFacade = 'playing';
    var frame = document.createElement('iframe');
    var joiner = src.indexOf('?') > -1 ? '&' : '?';
    frame.src = /(^|[?&])autoplay=/.test(src) ? src : src + joiner + 'autoplay=1';
    frame.setAttribute('allow', 'autoplay; encrypted-media; picture-in-picture');
    frame.setAttribute('allowfullscreen', '1');
    frame.setAttribute('title', 'Video player');
    frame.setAttribute('frameborder', '0');
    while (play.firstChild) { play.removeChild(play.firstChild); }
    play.appendChild(frame);
  }

  function makeButton(play, src) {
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'ja-video-play';
    button.setAttribute('aria-label', 'Play video');
    button.innerHTML = PLAY_SVG;
    button.addEventListener('click', function (event) { startPlaying(play, src, event); }, true);
    button.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' || event.key === ' ') { startPlaying(play, src, event); }
    });
    return button;
  }

  /* Rebuild the facade if it is missing. Safe to call any number of times. */
  function ensureFacade(play) {
    if (!play || play.dataset.jaFacade === 'playing') { return; }
    var src = play.getAttribute(SRC_ATTR);
    if (!src) { return; }

    // The button IS the test, not the marker: the wipe keeps the marker.
    if (play.querySelector('.ja-video-play')) {
      play.dataset.jaFacade = 'ready';
      return;
    }

    // The module leaves an <iframe> with no src, which renders as an empty black box.
    Array.prototype.slice.call(play.querySelectorAll('iframe')).forEach(function (f) {
      if (f.parentNode) { f.parentNode.removeChild(f); }
    });

    // The module's init destroys the poster image too. Put one back, but do not
    // a poster that survived: swapping a live src costs a refetch, and the byte
    // win belongs to the server-side rewrite in ja-performance.php (poster_rewrite),
    //   vi/<id>/maxresdefault.jpg   140 to 147 KB
    //   vi_webp/<id>/sddefault.webp  42 to 43 KB   (note vi_webp, not vi)
    var poster = play.querySelector('img');
    if (poster) {
      poster.setAttribute('loading', 'lazy');
      poster.setAttribute('decoding', 'async');
      if (!poster.getAttribute('width')) { poster.setAttribute('width', String(POSTER_W)); }
      if (!poster.getAttribute('height')) { poster.setAttribute('height', String(POSTER_H)); }
      if (!poster.getAttribute('alt')) { poster.setAttribute('alt', ''); }
    } else {
      var id = videoId(src);
      if (id) {
        poster = document.createElement('img');
        poster.src = posterFor(id);
        poster.width = POSTER_W;
        poster.height = POSTER_H;
        poster.loading = 'lazy';
        poster.decoding = 'async';
        poster.alt = '';
        play.insertBefore(poster, play.firstChild);
      }
    }

    play.appendChild(makeButton(play, src));
    play.dataset.jaFacade = 'ready';
  }

  /* Keep each module honest: if anything tears the facade down, rebuild it. */
  function guard(play) {
    if (play.dataset.jaGuarded === '1' || typeof MutationObserver === 'undefined') { return; }
    play.dataset.jaGuarded = '1';
    try {
      new MutationObserver(function () {
        if (play.dataset.jaFacade === 'playing') { return; }
        if (play.querySelector('.ja-video-play')) { return; }
        ensureFacade(play);
      }).observe(play, { childList: true });
    } catch (e) { /* older browser, the timed passes still cover it */ }
  }

  function facades(root) {
    var scope = root || document;
    scope.querySelectorAll('.uabb-video__play').forEach(function (play) {
      if (play.dataset.jaFacade === 'playing') { return; }
      if (!play.getAttribute(SRC_ATTR)) { preempt(play.parentNode); }
      ensureFacade(play);
      guard(play);
    });
  }

  /* ------------------------------------------------------------------ boot */

  function run() {
    stopPreempt();
    preempt(document);
    facades(document);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }
  // The page builder and the video module both finish after DOMContentLoaded.
  window.addEventListener('load', function () { facades(document); });
  setTimeout(function () { facades(document); }, 1500);
  setTimeout(function () { facades(document); }, 4000);
})();
