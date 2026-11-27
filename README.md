# Site Performance

A WordPress performance and accessibility fix delivered as source: one must-use
plugin, one child theme stylesheet, two small JavaScript files and a set of
prebuilt media assets.

The install it was built for runs WordPress behind a page builder, with a page
cache at the host and several third-party scripts in the head. Nothing here
edits a page layout or a parent theme file: every change is additive, every one
is behind its own option, and every one can be switched off on its own.

## The ten flags

All ten ship switched off, so the plugin is inert until an option is turned on,
and each can be switched on and measured in isolation.

| Option | What it does |
|---|---|
| `ja_perf_preload_hero` | Preloads the hero poster so the LCP element is discovered early |
| `ja_perf_video_facade` | Click to play: the embedded video players become posters until clicked |
| `ja_perf_poster_rewrite` | Serves self-hosted AVIF video posters instead of the video host's thumbnails |
| `ja_perf_gtm_deferred` | Loads the analytics tag on first interaction, without double counting |
| `ja_perf_fonts_local` | Self-hosted woff2 instead of the third-party font stylesheet |
| `ja_perf_icon_swap` | Icons drawn as inline SVG, the icon font dropped |
| `ja_perf_image_swap` | Self-hosted AVIF copies of the heavy layout images |
| `ja_perf_defer_assets` | Defers theme and page-builder scripts, drops unused CSS and a legacy jQuery shim |
| `ja_perf_a11y_fixes` | Image alt text, form field tabindex, accessible control names |
| `ja_perf_agent_files` | Serves `/llms.txt`, assembled from the site's own content |

Each flag is a WordPress option, so a settings change survives a file deploy and
a file deploy survives a settings change. A small admin page under Settings is
the switchboard, and the same flags can be set from WP-CLI.

## How each optimisation works

### 1. Hero poster preload

The hero row is a background video whose fallback image is applied by the page
builder's JavaScript, so the browser does not discover the LCP image in the
served HTML at all — the request started at 6,841 to 7,523 ms on a throttled
mobile connection. Painting the same banner from the child theme stylesheet puts
the URL in the served CSS and moved the request to 3,737 ms, but the phase
breakdown still showed a 998 ms resource load delay, because the stylesheet that
carries the rule is the eighth blocking stylesheet in the head.

The flag closes that remaining gap by printing
`<link rel="preload" as="image" fetchpriority="high">` from `wp_head` at
priority 1, before any stylesheet link is emitted, so the download starts with
the document instead of after CSS has been parsed. The poster URLs are root
relative and keyed by template (front page, contact page) so the preload URL and
the CSS background URL resolve to the same request, and each entry can carry a
`media` attribute so a phone is not made to fetch the 1920-wide file. The same
file list feeds the child theme's background rule, which is why the two have to
be kept in step.

### 2. Video facade

The video module plugin renders a poster plus a `data-src`, then replaces the
module's inner HTML with a live iframe on init. That happens on load for every
module on the page whether or not anyone plays anything: four iframe documents,
the 472 KB player bundle, its stylesheet, the iframe API and a tracking beacon,
about 1.7 MB of a 2.65 MB mobile page.

`lazy-videos.js` is enqueued from the head rather than the footer, which is the
whole trick: before the module's own footer script runs, it moves `data-src` onto
its own `data-ja-src` attribute. The module then finds no video to initialise and
builds no player. A click builds a single iframe on demand with `autoplay=1`.

Removing the attribute does not stop the module's init, and that is why the file
is self-healing. The init still runs and still replaces the module's inner HTML —
but with an iframe that has no src. Two consequences, both observed in a real
browser: the poster image is destroyed and the visitor gets an empty black box,
and anything appended inside the module is destroyed with it. The marker the
script sets (`data-ja-facade`) survives, because `innerHTML` only replaces
children and that marker lives on the element's own attribute — so a marker is
not proof that the facade is intact. The code therefore tests for the button
itself on every pass (DOMContentLoaded, load, and again at 1.5 s and 4 s), and
each module carries its own observer that re-applies the facade if it is torn
down. The observer cannot loop: once the button exists the handler returns
immediately, and the script removes any src-less iframe and puts a poster back if
one did not survive, without touching a poster that did, since swapping a live
src costs a refetch.

The hero row's background video is deliberately left alone by this script. The
page builder builds the fallback image as part of its video init, so taking the
video id away can leave the page with no hero image at all. That one is changed
in the row settings instead.

### 3. Self-hosted video posters

The module asks the video host for `maxresdefault.jpg` (1280x720, 140 to 148 KB)
for every video on the page. This is done in the served HTML, not in JavaScript,
because the parser has already started the download by the time a script could
rewrite the src.

The rewrite is a two-tier map keyed on video id. Ids with a self-hosted poster go
to our own AVIF copy — 67.9 KB for all four against 138 KB from the video host,
and that origin then leaves the critical path entirely. Any other id falls back
to the video host's own smaller webp variant, so a video added to the site later
keeps working without a code change.

Two details that were measured rather than assumed: the webp variant lives under
`/vi_webp/`, not `/vi/` (the non-webp path returns a 1 KB error page), and
`lazy-videos.js` carries the same map for the poster it re-inserts, so both paths
land on the same file.

### 4. Deferred analytics tag

The analytics plugin prints its tag in the head: 159 KB, 240 to 419 ms of
main-thread blocking, 66 KB of it unused on load. The flag dequeues and
deregisters it, then loads it on the first real interaction — scroll, mousemove,
touchstart, keydown or click — with a 4 s fallback after `load`, so a reader who
never interacts is still counted.

The guard against double counting is the reason the deferred loader checks
`typeof window.gtag !== 'function'` before it does anything. The plugin's inline
snippet in the head already defines gtag and has queued its config call, and
gtag.js replays whatever is sitting in `dataLayer` when it arrives; calling
config a second time sends a second page_view and inflates every report. The
loader therefore only bootstraps gtag and config when that snippet is missing,
and then appends the script tag.

Two removal paths on purpose: a late `wp_enqueue_scripts` dequeue handles the
normal case, and a `script_loader_tag` filter blanks the tag if the plugin got
there first. The filter tests both the handle prefix and the URL, so a rename on
either side cannot let the tag through.

### 5. Self-hosted fonts

The page builder prints a `fonts.googleapis.com` stylesheet: 915 ms of render
blocking measured, plus two extra origins for the browser to resolve, connect
and negotiate TLS with before it knows any CSS. The same families and the same
weights now sit in the child theme as self-hosted woff2 with four `@font-face`
rules (Raleway as one variable file for 300 to 700, Kanit as three static
weights), which removes the third-party stylesheet and both origins.

The removal is done twice, and it has to be. A queue sweep at
`wp_enqueue_scripts` priority 100 removes what is already queued, but the page
builder enqueues its font stylesheet later than that — measured on 11 October,
the sweep removed the icon font and left the fonts request on the page. A
`style_loader_tag` filter blanks the printed tag as well, which cannot miss
whichever plugin queued it and whenever it did so.

Both match on the URL, not the handle: the page builder builds the Google Fonts
handle from a hash of the current font selection, so it differs from page to
page. The stylesheet is also never stripped while the builder's own editor is
open, because the editor needs its icon font to draw its UI.

### 6. Inline-SVG icons

Everything the site draws from its icon font is 17 icons, confirmed against
every URL in the sitemap. That stylesheet costs 455 ms of render blocking, and
the solid and regular font files are about 90 KB, which the theme also preloads.

The child theme stylesheet redraws those 17 glyphs as masked inline SVG: one
`::before` rule per icon, each carrying a `--ja-icon` custom property that holds
a data-URI SVG, painted with `background-color: currentColor` and `mask`. The
glyph therefore inherits colour and size exactly as the font did, and the page
loses the stylesheet, the font files and their preload in one step. The data URI
is declared once per glyph rather than once per vendor prefix, so each SVG path
appears once instead of twice.

Order matters: the CSS has to be in the child theme before the flag is switched
on, or the icons render as empty boxes.

### 7. Self-hosted AVIF images

The heavy layout images are served as our own AVIF copies. Measured savings per
image: a background photo at 66 KB served becomes 30.6 KB, another at 38 KB
becomes 13.7 KB, the logo at 50 KB becomes 10.2 KB, the two hero banners at 33 KB
and 52 KB become 14.3 KB and 16.4 KB, and three celebrity headshots at 16 KB each
become 1.7 to 2.0 KB each.

Like the posters, this is an output-buffer rewrite of the served HTML. Every size
suffix in a srcset ladder maps to the same AVIF, which collapses the ladder to
one well-compressed file per image. The map is keyed on the source file stem with
any WordPress size suffix and `-scaled` marker stripped first, so it survives a
resize and still matches.

### 8. Deferred theme and builder scripts

Ten stylesheets and nine scripts sat in the head, all of them blocking the first
paint, and the audit attributed roughly 950 ms of mobile savings to unblocking
that path on the homepage and 920 ms on the contact page. The theme and page
builder runtime, the reviews slider and the lightbox are UI behaviour, so they
are deferred.

The deferral matches on the asset URL rather than the handle. WordPress appends
`-js` to a handle when it builds the tag id, so a handle read off the rendered
HTML is the id, not the handle, and handle names change between plugin versions
while URLs do not. jQuery itself is left alone, because other scripts depend on
it; the legacy jQuery migration shim is removed by taking it out of jQuery's
dependency list. The unused animation stylesheet is dequeued by URL as well,
because an add-on enqueues it under one handle and WordPress renders another.

### 9. Accessibility fixes

Three separate root causes, each one a distinct failure:

- **Missing image alt text.** Ten images carry no `alt` attribute at all, which
  fails both the accessibility and the SEO checks. Three of them are informative
  photographs and get real descriptions from a map; the rest sit beside the
  reviewer's name already, so they are decorative and get `alt=""`.
- **Numbered form fields.** The form plugin numbers every field from 101 upwards
  (measured: 101, 103, 105, 106, 107, 108, 109, 111), which the tabindex check
  flags. A filter returns 0 for every field, which is neutral.
- **Unnamed dropdowns.** The form plugin hides its field labels with
  `display:none`, so the accessibility tree computes an empty name — measured
  directly against the tree: role combobox, name empty. A visually hidden label
  rule in the child stylesheet fixes the name without moving a single pixel of
  layout, and `a11y-fixes.js` copies visible label text into `aria-label` for the
  fields that have none.

The reviews carousel ships its arrows as bare `<button>` elements with no text
and no label, so `a11y-fixes.js` names them from a selector map and loads only
while this flag is on. Everything in that file is idempotent and re-runs late,
because the reviews widget swaps its slides in after load and rebuilds the
arrows with them; the video posters are also marked decorative there, since the
play button beside each one already carries the accessible name.

### 10. Agent files

The flag serves `/llms.txt` from `parse_request`, with `noindex` headers. The
text is assembled from the site's own metadata — name, tagline and the published
page list — rather than hard-coded, so the file always describes the site it is
served from and nothing in it can go stale.

This is optional: a missing file is scored as Not Applicable rather than a
failure. `.well-known/ai-catalog.json` is deliberately not served, because that
specification is mid-transition and a catalogue that fails schema conformance
turns a Not Applicable into a failure.

## Why three things could not be done the obvious way

### The served HTML, not image filters

For both the video posters and the layout images, the replacement happens in an
output buffer on the served HTML rather than through `wp_get_attachment_image`
and friends. The page builder prints its own `<img>` tags and emits its own
srcset ladders, so nothing that filters WordPress attachment attributes reaches
them — measured, a filter on those attributes did nothing for the ten headshots.
And where a srcset exists the browser picks its own candidate, so a JavaScript
swap is both late and unreliable. Rewriting the bytes on the way out is the only
point that lands before the browser has already chosen and started fetching.

The corollary is that both rewrites are cheap and early-returning: they check for
one substring in the buffer and do nothing at all if it is absent.

### The row backgrounds, overridden from the child theme

Two full-width row backgrounds were served by the page builder from its own
generated layout stylesheet at full original size (99.7 KB and 83.1 KB, measured
on the mobile run). That stylesheet cannot be the place to fix them: it is
regenerated every time the layout is saved, so the edit disappears with the next
builder save. The override therefore lives in the child theme stylesheet, at the
same specificity and later in the cascade, where it survives a layout save. Each
row is targeted by its builder node id, which is stable across saves.

### Rollback by deleting one file

Delivery is a must-use plugin (`/wp-content/mu-plugins/`). A must-use plugin
cannot be deactivated from the admin, a theme update cannot remove it, and a
plugin update cannot touch it, so the delivery point is stable and there is no
activate/deactivate step. The trade is that the only way to roll everything back
at once is to delete that single file — which is the documented rollback — while
individual optimisations are switched off in the settings page without touching a
file at all. The flags have to keep their current option names for that to hold:
renaming one would disconnect the deployed plugin from its saved settings.

## Two failures worth knowing about

Both of these were found in production after the change had passed a scripted
test, and both left a rule in the code.

### The transparent overlay that swallowed real clicks

The facade passed every scripted check: a synthetic click dispatched to the play
button created exactly one iframe and started playback. A real click did nothing.

The cause is hit testing. A scripted click dispatches straight to the element and
never consults the stacking order, so it cannot see that the video module paints
a transparent, full-size `::before` overlay with `z-index: 2` across the module,
above the facade button, and that a human pointer never reaches the button at
all. The module's own play icon is a second, similar obstacle: it sits above the
facade button too, so the click landed on that.

The fix has two halves. The facade button is lifted above the overlay
(`z-index: 3`), and the module's own play icon is hidden only for modules the
facade has taken over — the ones carrying `data-ja-src` — so the module still
works normally if the facade is switched off.

The rule: a facade's play control has to be verified with real coordinate clicks.
Anything that only proves the handler runs proves nothing about whether a person
can reach it.

### The inline builder configuration an over-broad fix corrupted

The first version of the accessibility filter ran its `<img>` regex over the
whole response. That appeared to work, and then the page builder's editor stopped
opening: it never got past its loading overlay.

The cause is what a builder's editor config looks like. It is a single inline
script of about 550 KB which contains HTML fragments as encoded strings, and the
`<img>` regex matched two of those fragments and injected `alt=""` inside them.
That broke the script's parse, so the configuration object the editor's
JavaScript expects was never defined, the editor's own script threw on it, and
the editor hung before it could render.

The rule, and it is now in the code as a comment: an output-buffer regex that
edits HTML must split the buffer on `<script>` and `<style>` blocks and only
touch the parts between them. Editing inside a script block is editing data, not
markup, and the result is not HTML that a browser will forgive.

## Delivery, assets and rollback

| File | Where it goes on a site |
|---|---|
| `fix/theme/ja-performance.php` | `/wp-content/mu-plugins/` — must-use, so a theme update cannot remove it |
| `fix/theme/style.css` | the child theme directory, as its stylesheet |
| `fix/theme/lazy-videos.js` | `<child theme>/js/lazy-videos.js` |
| `fix/theme/a11y-fixes.js` | `<child theme>/js/a11y-fixes.js` |
| `fix/theme/functions-additions.php` | reference copy: the same changes as eight independent blocks for a child theme's `functions.php`, for an install that would rather not use a must-use plugin |
| `fix/push/assets/` | 16 binary assets (4 woff2 fonts, 12 AVIF images) for `/wp-content/uploads/2026/10/` |

The 16 assets are not part of any deployable code file: the pages reference them
by URL, so one missing file shows up as a broken image or a fallback font. They
have to exist at `/wp-content/uploads/2026/10/` before the options that use them
are switched on. `fix/README.md` has the install order and what to test after
each option.

Rollback is one file: delete `/wp-content/mu-plugins/ja-performance.php` and
every optimisation stops at once, returning the site to its previous behaviour.
Individual options can also be switched off in the settings page, and the child
theme stylesheet can be reverted on its own.

## Measured results

Mobile, the same page and the same method on both sides of the work.

| | Before | After |
|---|---|---|
| Page weight | 2,651 KiB | 624 KiB |
| Accessibility | 84 | 98 (measured before a colour change was reverted) |
| Best practices | 96 | 100 |
| Agentic browsing | 1 of 3 | 3 of 3 |

Page weight and request count are the stable signals: they move only when the
bytes move. Score-style numbers for the same unchanged page drifted with machine
load, so they are not quoted here.

## Layout

```
README.md
fix/
  README.md   install order, what was changed and what is still open
  theme/      the mu-plugin, the child theme stylesheet and the two JS files
  push/
    assets/   the 16 binary assets, to be uploaded to the site
```
