# Fix pack

The apply side of the work: one must-use plugin, one child theme stylesheet, two
small JavaScript files and the sixteen binary assets they reference.

Everything here was tested against a live WordPress install built with a page
builder, not written from theory. The figures below were measured on that
install, one page at a time, before and after each individual change.

## What is in this folder

| Path | What it is |
|---|---|
| `theme/ja-performance.php` | The deliverable: all ten optimisations in one must-use plugin, each behind its own option. |
| `theme/style.css` | The child theme stylesheet: the hero background rule, the video facade layout, four `@font-face` rules and the inline-SVG icon masks. |
| `theme/lazy-videos.js` | The video facade. Loads from the head, runs on every page. |
| `theme/a11y-fixes.js` | Accessible names for controls that ship without one. |
| `theme/functions-additions.php` | The same changes written as eight independent blocks for a child theme's `functions.php`, for an install that would rather not use a must-use plugin. |
| `push/assets/` | The sixteen binary assets (4 woff2 fonts, 12 AVIF images). |

## Install

1. Copy `theme/ja-performance.php` to `/wp-content/mu-plugins/`.
2. Copy `theme/style.css` over the child theme's stylesheet, and copy the two
   JavaScript files into that theme's `js/` directory.
3. Upload everything in `push/assets/` to `/wp-content/uploads/2026/10/`. The
   pages reference these files by URL, so a missing one shows up as a broken
   image or a fallback font.
4. Open Settings, Site Performance and switch the options on.
5. Purge the page cache before measuring anything, otherwise you are measuring
   the page you replaced.

Every option ships off, so nothing on the site changes until it is switched on.

## Roll back

Delete `/wp-content/mu-plugins/ja-performance.php`. Every optimisation stops at
once and the site returns to its previous behaviour. Individual options can be
switched off in the settings page instead.

## The work, in the order it was measured

Sections 1 to 4 are the ones that move the mobile score. Do them in this order
and measure after each one, so you know which change earned what.

### 1. The hero image (biggest single win)

**Why:** the hero fallback image does not exist in the served HTML. The page
builder's background video module creates it at runtime and applies it as a CSS
background. The request started at **6.8 s** on a throttled mobile connection
and the LCP landed at 6.0 to 7.8 s. On the contact page, where the hero is a row
background rather than scripted, the request still only starts at 3.5 s, because
a background image carries no priority.

**Do:**

1. Edit the top row in the page builder and remove the background video. That
   alone stops a 10,612 KB stream on desktop (the whole 13.1 MB desktop page
   weight).
2. Put the banner back as either a row background photo or, better, an Image
   module. An Image module gives a real `<img>` the preload scanner can see, and
   a place to set `fetchpriority="high"`.
3. Repeat for the contact page hero, which uses a different file.
4. Upload the matching AVIF from `push/assets/` and point the row at it.

| File | Was | 1920 AVIF | 750 AVIF |
|---|---|---|---|
| Homepage banner | 52.0 KB | 16.4 KB | **4.5 KB** |
| Second banner | 33.1 KB | 14.3 KB | **4.1 KB** |

5. Then, and only then, uncomment the preload block in
   `theme/functions-additions.php` (section 4b) and point
   `ja_the_hero_image_url()` at the uploaded AVIF. The must-use plugin already
   does this when `preload_hero` is on.

**Expected:** LCP from 6.0 to 7.8 s down to roughly TTFB plus 0.5 s, so under
2.5 s on the audit profile.

**Do not** just re-encode the hero smaller and leave the video module in place.
The paint waits for the JavaScript either way.

### 2. Stop the four video players loading (biggest byte win)

**Why:** all four video modules create a full YouTube player on load, even
though the module plugin ships a click-to-play facade. Measured: 4 iframe
documents, the 472 KB player bundle, its stylesheet, the iframe API, a
DoubleClick beacon, and 1.7 MB of the 2.65 MB mobile page.

**Do:**

1. Copy `theme/lazy-videos.js` into the child theme's `js/` directory.
2. Copy section 7 of `theme/functions-additions.php` into the child theme's
   `functions.php`. Note the `$in_footer = false`: the script has to be in the
   head to win the race against the module's footer script. The must-use plugin
   already does this when `video_facade` is on.
3. If the installed version of the module plugin has a lazy-load option on its
   video element, turn that on as well. Belt and braces: the script covers you
   either way, including pages where nobody remembers to set the option.
4. The poster images are separate. The module asks the video host for
   `maxresdefault.jpg` (1280x720, 141 and 148 KB for two of them). JavaScript
   cannot save those, because the parser has already started the download by the
   time a script could rewrite the src, so section 7 of the PHP file rewrites
   them in the served HTML instead.

**Expected:** mobile 2.65 MB to about 0.9 MB, and a large part of the 5.6 s of
main-thread work disappears.

### 3. Get the analytics tag out of the critical path

**Why:** 159 KB and 392 to 419 ms of main-thread blocking, 66 KB of it unused on
load.

**Do:** copy section 6 of the PHP file. It deregisters the analytics plugin's tag
and loads it on the first scroll, mousemove, touch, key or click, with a 4 s
fallback after `load`, so a reader who never interacts is still counted.

**Expected:** TBT down by roughly 400 ms, one less piece of render-blocking work
in the critical window.

### 4. Unblock the render path

**Why:** 10 stylesheets and 9 scripts in the head, all blocking. Two of the
stylesheets are third-party (the font service). The audit estimated 950 ms of
mobile savings from this on the homepage and 920 ms on the contact page.

**Do, in this order, measuring after each:**

1. Section 2 of the PHP file: remove the unused animation stylesheet and, once
   the icons are replaced with inline SVG, the icon font.
2. Section 1: drop the legacy jQuery shim.
3. Section 3, and the `defer_assets` option: defer the page builder and theme
   scripts. This is the item most likely to break something visual, so test the
   menu, the lightbox, the reviews slider and the form after it.
4. Section 5, and the `fonts_local` option: self-host the two families as subset
   woff2, preload the faces used above the fold, and drop the font service
   request. A caching plugin can do items 3 and 5 with checkboxes if maintaining
   fonts by hand is not wanted.
5. There was no caching plugin on the install, which is why all of this was
   still blocking. One is the fastest route to items 3 and 5, and to the cache
   headers in section 6.

### 5. Images across the site

**Why:** 155 PNG and 107 JPG references, zero WebP, zero AVIF, and exactly one
`srcset` on the whole page. WordPress had already generated the smaller sizes;
nothing was using them.

**Do:**

1. Run the rest of the media library through a converter, or through the same
   kind of pipeline that produced `push/assets/` for the handful of hero and logo
   files.
2. Measured on the real files:

| File | Now | Best variant | Saving |
|---|---|---|---|
| Header logo (PNG, displayed 330x62) | 76.5 KB (+ a second 50 KB copy) | 8.2 KB AVIF at 660 | 89% |
| Video poster 1 | 147.4 KB | 21.4 KB AVIF at 640 | 85% |
| Video poster 2 | 140.4 KB | 19.6 KB AVIF at 640 | 86% |
| Headshot (PNG at 80x80) | 16.3 KB | about 2 KB WebP | 87% |

3. Give the 51 images missing `width`/`height` their dimensions, starting with
   the ten testimonial headshots. That is the desktop CLS of 0.444, and it is
   the cheapest fix in this document; the plugin does it centrally.
4. Replace the PNG logo with an SVG. It is a wordmark in a disc, which is what
   SVG is for.
5. Stop lazy-loading the header logo: it was lazy and fetched twice, 78 KB and
   50 KB, for a 330x62 box.

### 6. Delivery

**Why:** HTML TTFB was 1.9 to 2.0 s against a flat 1.24 s for a static file on
the same machine, because WordPress generated every page. Compression was gzip
only and there was no CDN in front of the origin.

**Do:** what the host needs to change: Brotli compression, one-year immutable
asset caching, a CDN in front with a cache rule for anonymous traffic and HTTP/3,
and a full page cache on the origin.

**Expected:** TTFB from 610 ms to under 200 ms, and the long-cache-TTL check
clears.

## Test after each option

- the menu, the lightbox and any slider, after the deferred scripts
- a real click on a video poster, with a mouse. A facade that passes a scripted
  `element.click()` can still have every human click intercepted by an overlay.
- the contact form, after the tabindex fix
- the page builder's editor while the plugin is active. The output buffer skips
  `<script>` and `<style>` blocks on purpose: the editor's config is one large
  inline script containing HTML fragments, and editing inside it breaks the
  editor's boot.

## What is honestly still unresolved

- The hero heading runs `h1` then `h4`. Making that line a `p` at 18px is a
  content edit, worth about one point of accessibility on the homepage.
- A section title on the contact page renders as `h3` straight after the `h1`.
  Same class of fix.
- One menu item has no URL, which fails the crawlable-anchors check and caps the
  SEO score. Left as it is by the site owner's decision, not a defect.
- A desktop-only CLS of 0.444 that also appears on the untouched production
  copy, does not appear in a direct `PerformanceObserver` measurement, and
  survived three candidate causes. Left open and documented rather than guessed
  at.
- `.well-known/ai-catalog.json` deliberately not shipped: the specification is
  mid-transition, and a catalogue that fails schema conformance turns a Not
  Applicable into a failure.
- The third-party widgets on the contact page should load when the form scrolls
  into view instead of on load. Not written yet; it depends on how the form is
  embedded.
- The blocks in `functions-additionals.php` were written against the handle
  names read off the rendered HTML but never run through a PHP runtime, so test
  each block separately on a staging copy.
