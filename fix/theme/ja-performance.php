<?php
/**
 * Plugin Name: Site Performance
 * Description: Hero poster preload, video facades, script deferral, self-hosted fonts, inline-SVG icons, self-hosted AVIF images, accessibility fixes and llms.txt. Each optimisation is behind its own option so it can be switched on and measured one at a time.
 * Version:     0.5.1
 * Author:      Ronald Nunez
 *
 * INSTALL (mu-plugin, so a theme update cannot remove it):
 *   /wp-content/mu-plugins/ja-performance.php
 *
 * FEATURE SWITCHES (no file edit needed after upload):
 *   wp option get  ja_perf_preload_hero      default on
 *   wp option get  ja_perf_poster_rewrite    default off
 *   wp option get  ja_perf_defer_assets      default off
 *   wp option get  ja_perf_gtm_deferred      default off
 *   wp option get  ja_perf_video_facade      default off
 *   wp option update ja_perf_gtm_deferred 1        <- turn one on
 *   wp option update ja_perf_gtm_deferred 0        <- turn it off again
 *
 * Every hardcoded path is site relative, so this file behaves identically on
 * staging and on production.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feature flags, option backed so they can be flipped from wp-admin or WP-CLI.
 */
function ja_perf_on( $name ) {
	$defaults = array(
		'preload_hero'   => '1',
		'poster_rewrite' => '0',
		'defer_assets'   => '0',
		'gtm_deferred'   => '0',
		'video_facade'   => '0',
		'fonts_local'    => '0',
		'icon_swap'      => '0',
		'image_swap'     => '0',
		'a11y_fixes'     => '0',
		'agent_files'    => '0',
	);
	$default = isset( $defaults[ $name ] ) ? $defaults[ $name ] : '0';
	return '1' === (string) get_option( 'ja_perf_' . $name, $default );
}

/**
 * The hero poster files, per template. Root relative so the preload URL and the
 * CSS background URL in the child theme resolve to the same request.
 *
 * Keep this in step with the matching rule in the child theme stylesheet.
 */
function ja_perf_hero_posters() {
	$posters = array();

	// Homepage hero row (fl-node-5f95640195f57 background video fallback).
	$posters[] = array(
		'url'      => '/wp-content/uploads/2026/10/Banner-Magician-Sydney-Jackson-Aces-in-Kings-Cross-01-1920.avif',
		'where'    => 'front',
		'media'    => '',
	);

	// Contact page hero (row background photo, different file).
	$posters[] = array(
		'url'      => '/wp-content/uploads/2026/10/Homepage-Banner-Cardistry-Magician-Sydney-Jackson-Aces-1-3-1-1920.avif',
		'where'    => 'contact',
		'media'    => '',
	);

	return apply_filters( 'ja_perf_hero_posters', $posters );
}

function ja_perf_is_contact() {
	if ( function_exists( 'is_page' ) && ( is_page( 'contact' ) || is_page( 'contact-us' ) ) ) {
		return true;
	}
	$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	return false !== strpos( $path, '/contact' );
}

/**
 * 1. PRELOAD THE HERO POSTER.
 *
 * Measured before this change: the hero image was requested at 6,841 to 7,523 ms
 * because the page builder's background video module applies it as a fallback from
 * JavaScript. With the poster painted from the child theme stylesheet the request
 * moved to 3,737 ms and the audit attributed LCP to the row, but the phase
 * breakdown still showed a 998 ms resource load delay, because the stylesheet
 * that carries the rule is the eighth blocking stylesheet in the head. This
 * preload removes that dependency.
 *
 * Printed as early as possible, before the stylesheet links.
 */
add_action( 'wp_head', function () {
	if ( ! ja_perf_on( 'preload_hero' ) ) {
		return;
	}

	$is_front   = is_front_page();
	$is_contact = ja_perf_is_contact();

	foreach ( ja_perf_hero_posters() as $poster ) {
		$wanted = ( 'front' === $poster['where'] && $is_front )
			|| ( 'contact' === $poster['where'] && $is_contact );
		if ( ! $wanted ) {
			continue;
		}
		$media = $poster['media'] ? ' media="' . esc_attr( $poster['media'] ) . '"' : '';
		echo '<link rel="preload" as="image" fetchpriority="high" href="'
			. esc_url( $poster['url'] ) . '"' . $media . '>' . "\n";
	}
}, 1 );

/**
 * 2. POSTER REWRITE.
 *
 * The video module plugin asks YouTube for maxresdefault.jpg (1280x720, 140 to 148 KB) for every
 * video on the page. JavaScript cannot save these, because the parser has already
 * started the download by the time a script could rewrite the src, so it has to
 * be done in the served HTML.
 *
 * Two tiers:
 *   - ids we have our own AVIF for (the prebuilt set in fix/push/assets,
 *     uploaded to the Media Library) are rewritten to our origin. 640 wide AVIF,
 *     67.9 KB for all four against 138 KB from i.ytimg.com, and that origin drops
 *     off the critical path entirely. A 1280 wide variant can be delivered the
 *     same way if a sharper desktop poster is ever wanted.
 *   - any other id falls back to YouTube's own WebP variant, still half the bytes
 *     of maxresdefault.jpg, so a video added to the site later keeps working.
 *
 * lazy-videos.js carries the same map for the poster it re-inserts after the video module plugin
 * wipes the module markup, so both paths land on our own file.
 */
function ja_perf_local_posters() {
	return array(
		'0runZRgAQmA' => '/wp-content/uploads/2026/10/yt-0runZRgAQmA-640.avif',
		'O-ZlA91ZmaE' => '/wp-content/uploads/2026/10/yt-O-ZlA91ZmaE-640.avif',
		'ulJbY231L3I' => '/wp-content/uploads/2026/10/yt-ulJbY231L3I-640.avif',
		'ZRC6U_Ltc5s' => '/wp-content/uploads/2026/10/yt-ZRC6U_Ltc5s-640.avif',
	);
}

add_action( 'template_redirect', function () {
	if ( ! ja_perf_on( 'poster_rewrite' ) || is_admin() || is_feed() || is_robots() ) {
		return;
	}
	ob_start( function ( $html ) {
		if ( false === strpos( $html, 'i.ytimg.com' ) ) {
			return $html;
		}
		$local = ja_perf_local_posters();
		// The WebP variant lives under /vi_webp/, not /vi/. Verified 11 Oct:
		//   vi/<id>/maxresdefault.jpg      140 to 147 KB
		//   vi/<id>/sddefault.webp         returns a 1 KB error page, do not use
		//   vi_webp/<id>/sddefault.webp    42 to 43 KB
		//   vi/<id>/sddefault.jpg          56 to 60 KB
		return preg_replace_callback(
			'#https://i\.ytimg\.com/vi(?:_webp)?/([A-Za-z0-9_-]+)/[a-z]+default\.(?:jpg|webp)#',
			function ( $m ) use ( $local ) {
				if ( isset( $local[ $m[1] ] ) ) {
					return $local[ $m[1] ];
				}
				return 'https://i.ytimg.com/vi_webp/' . $m[1] . '/sddefault.webp';
			},
			$html
		);
	} );
}, 1 );

/**
 * 2b. IMAGES WE SERVE OURSELVES (AVIF).
 *
 * Keyed by the SOURCE file stem as it appears in the uploads directory; the
 * value is the AVIF that replaces it, from the prebuilt set in fix/push/assets,
 * measured savings per image:
 *   magician-at-melbourne-cup          66 KB served -> 30.6 KB AVIF
 *   beau-ryan roving blackties         38 KB served -> 13.7 KB AVIF
 *   logo (displays 345x65)             50 KB served -> 10.2 KB AVIF
 *   Kings Cross hero banner (homepage)  33 KB source -> 14.3 KB AVIF at 1920
 *   Cardistry hero banner (contact)     52 KB source -> 16.4 KB AVIF at 1920
 *   three celebrity headshots          16 KB each   -> 1.7 to 2.0 KB each
 *   video posters, see ja_perf_local_posters above
 *
 * Why the served HTML and not the theme: the page builder prints these <img> tags
 * itself and emits its own srcset ladders, so nothing that filters WordPress
 * attachments reaches them (measured: wp_get_attachment_image_attributes did
 * nothing for the ten headshots), and with a srcset the browser picks its own
 * candidate, so a JavaScript swap is both late and unreliable. Every size suffix
 * in a ladder maps to the same AVIF, which collapses the srcset to one well
 * compressed file per image.
 */
function ja_perf_local_images() {
	return array(
		'magician-at-melbourne-cup' => '/wp-content/uploads/2026/10/magician-at-melbourne-cup-1024.avif',
		'Magician-sydney-jackson-aces-beau-ryan-roving-blackties-magicians-' => '/wp-content/uploads/2026/10/Magician-sydney-jackson-aces-beau-ryan-roving-blackties-magicians-1024.avif',
		'Banner-Magician-Sydney-Jackson-Aces-in-Kings-Cross-01' => '/wp-content/uploads/2026/10/Banner-Magician-Sydney-Jackson-Aces-in-Kings-Cross-01-1920.avif',
		'Homepage-Banner-Cardistry-Magician-Sydney-Jackson-Aces-1-3-1' => '/wp-content/uploads/2026/10/Homepage-Banner-Cardistry-Magician-Sydney-Jackson-Aces-1-3-1-1920.avif',
		'Logo-Jackson-Aces-Magician-Sydney-Compressed' => '/wp-content/uploads/2026/10/Logo-Jackson-Aces-Magician-Sydney-Compressed-690.avif',
		'Tom-Cruise-Headshot-web' => '/wp-content/uploads/2026/10/Tom-Cruise-Headshot-web-80.avif',
		'50-Cent-Headshot-web' => '/wp-content/uploads/2026/10/50-Cent-Headshot-web-80.avif',
		'Nancy-Cartwright-Headshot-web' => '/wp-content/uploads/2026/10/Nancy-Cartwright-Headshot-web-80.avif',
	);
}

add_action( 'template_redirect', function () {
	if ( ! ja_perf_on( 'image_swap' ) || is_admin() || is_feed() || is_robots() ) {
		return;
	}
	ob_start( function ( $html ) {
		if ( false === strpos( $html, '/wp-content/uploads/' ) ) {
			return $html;
		}
		$images = ja_perf_local_images();
		return preg_replace_callback(
			'#/wp-content/uploads/[0-9]{4}/[0-9]{2}/([A-Za-z0-9_.\-]+\.(?:jpe?g|png))#',
			function ( $m ) use ( $images ) {
				// Strip a WordPress size suffix and any -scaled marker, then the
				// extension, to get the stem the map is keyed on.
				$stem = preg_replace( '#-(?:scaled|\d+x\d+)(?=\.)#', '', $m[1] );
				$stem = preg_replace( '#\.(?:jpe?g|png)$#', '', $stem );
				return isset( $images[ $stem ] ) ? $images[ $stem ] : $m[0];
			},
			$html
		);
	} );
}, 1 );

/**
 * 2c. ACCESSIBILITY.
 *
 * Three root causes, each measured with the audit tool on 12 October 2026, each one
 * separate:
 *
 *   image-alt    10 images on the homepage carry no alt attribute at all, which fails
 *                the accessibility audit and the SEO audit at the same time. Three are
 *                informative photographs of celebrities, so they get real descriptions
 *                in the map below; the rest are review avatars that sit beside the
 *                reviewer's name already, so they are decorative and get alt="".
 *   tabindex     The form plugin numbers every field from 101 upwards (measured: 101,
 *                103, 105, 106, 107, 108, 109, 111) which the tabindex audit flags.
 *                The filter below returns 0 for every field.
 *   select-name  The form plugin hides the dropdown labels with display:none, so the
 *                accessibility tree computes an empty name. Measured directly against
 *                the tree: role combobox, name ''. That one is fixed in the child
 *                stylesheet, see the visually-hidden rule there.
 *
 * The reviews carousel buttons, which have no accessible name either, are named from
 * a11y-fixes.js, loaded only while this flag is on.
 */
function ja_perf_image_alts() {
	return array(
		'Tom-Cruise-Headshot-web'       => 'Tom Cruise photographed at a live event',
		'50-Cent-Headshot-web'          => '50 Cent photographed at a live event',
		'Nancy-Cartwright-Headshot-web' => 'Nancy Cartwright photographed at a live event',
	);
}

// The form plugin: stop numbering fields 101, 103, 105... A zero tabindex is neutral.
add_filter( 'gform_tabindex', function () {
	return 0;
}, 10, 1 );

/*
 * Name the reviews carousel buttons, which ship as bare <button> elements, and treat the
 * video poster images as decorative, since the play button beside them already carries
 * the accessible name. Deferred, so it never blocks rendering, and only loaded while the
 * flag is on. See fix/theme/a11y-fixes.js.
 */
add_action( 'wp_enqueue_scripts', function () {
	if ( ! ja_perf_on( 'a11y_fixes' ) || is_admin() ) {
		return;
	}
	$file = get_stylesheet_directory() . '/js/a11y-fixes.js';
	$ver  = file_exists( $file ) ? (string) filemtime( $file ) : '1.0';
	wp_enqueue_script(
		'ja-a11y-fixes',
		get_stylesheet_directory_uri() . '/js/a11y-fixes.js',
		array(),
		$ver,
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);
} );

add_action( 'template_redirect', function () {
	if ( ! ja_perf_on( 'a11y_fixes' ) || is_admin() || is_feed() || is_robots() ) {
		return;
	}
	ob_start( function ( $html ) {
		if ( false === strpos( $html, '<img' ) ) {
			return $html;
		}
		$alts = ja_perf_image_alts();

		/*
		 * Edit markup ONLY outside <script> and <style> blocks.
		 *
		 * This was a real bug, caught on 12 Oct when the page builder's editor
		 * stopped opening. Its editor config is one inline script of about
		 * 550 KB which contains HTML fragments as encoded strings. The first version
		 * of this filter ran its <img> regex over the whole page, matched two of
		 * those fragments, and injected `alt=""` inside them. That broke the
		 * script's parse, so FLBuilderConfig was never defined, the builder's JS
		 * threw on it, and the editor never got past its loading overlay.
		 *
		 * Splitting on the script and style blocks and only touching the parts
		 * between them is the correct way to edit markup in an output buffer.
		 */
		$parts = preg_split(
			'#(<script\b[^>]*>.*?</script>|<style\b[^>]*>.*?</style>)#is',
			$html,
			-1,
			PREG_SPLIT_DELIM_CAPTURE
		);
		if ( false === $parts ) {
			return $html;
		}
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				continue;   // the script and style blocks themselves, left untouched
			}
			$parts[ $i ] = preg_replace_callback( '#<img\b[^>]*>#i', function ( $m ) use ( $alts ) {
				$tag = $m[0];
				if ( preg_match( '#\balt\s*=#i', $tag ) ) {
					return $tag;   // already has one, leave it alone
				}
				$alt = '';
				foreach ( $alts as $stem => $text ) {
					if ( false !== strpos( $tag, $stem ) ) {
						$alt = $text;
						break;
					}
				}
				$tag = preg_replace( '#\s*/?>\s*$#', '', $tag );
				return $tag . ' alt="' . esc_attr( $alt ) . '">';
			}, $part );
		}
		return implode( '', $parts );
	} );
}, 1 );

/**
 * 7. AGENT DISCOVERY (llms.txt).
 *
 * The audit tool's agentic-browsing category looks for llms.txt at the domain root.
 * A missing file is Not Applicable rather than a failure, so this is optional, but a
 * valid one gains a passing check and, more usefully, gives AI assistants a correct
 * summary of the business instead of leaving them to infer one from the markup.
 *
 * The text is assembled from the site's own metadata rather than hard-coded, so
 * the file always describes the site it is served from and nothing in it can go
 * stale.
 *
 * Deliberately NOT serving /.well-known/ai-catalog.json: the ARD specification is
 * mid-transition (v0.91 moved the file to ard.json and the relation to rel="ard")
 * while the audit tool still looks for the predecessor path, and a catalog that
 * fails schema conformance turns a Not Applicable into a FAILURE. Revisit when the
 * specification settles.
 */
function ja_perf_llms_txt() {
	$name = wp_strip_all_tags( (string) get_bloginfo( 'name' ) );
	$desc = wp_strip_all_tags( (string) get_bloginfo( 'description' ) );

	$out  = '# ' . ( '' !== $name ? $name : 'Website' ) . "\n\n";
	if ( '' !== $desc ) {
		$out .= $desc . "\n\n";
	}

	$out .= "## Key pages\n\n";
	$out .= '- [Home](' . home_url( '/' ) . "): the main page\n";

	$pages = get_pages(
		array(
			'parent'      => 0,
			'sort_column' => 'menu_order',
			'number'      => 10,
		)
	);
	if ( is_array( $pages ) ) {
		foreach ( $pages as $page ) {
			$out .= '- [' . wp_strip_all_tags( (string) $page->post_title ) . ']('
				. get_permalink( $page ) . ")\n";
		}
	}

	$out .= "\n## Notes\n\nThis file is generated from the site's own WordPress content.\n";

	return $out;
}

add_action( 'parse_request', function () {
	if ( ! ja_perf_on( 'agent_files' ) ) {
		return;
	}
	$path = isset( $GLOBALS['wp']->request ) ? trim( $GLOBALS['wp']->request, '/' ) : '';
	if ( 'llms.txt' !== $path ) {
		return;
	}
	nocache_headers();
	header( 'Content-Type: text/plain; charset=utf-8' );
	header( 'X-Robots-Tag: noindex' );
	echo ja_perf_llms_txt();   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit;
}, 1 );

/**
 * 3. VIDEO FACADE.
 *
 * loaded from the head, deliberately: lazy-videos.js takes data-src away from the
 * module markup before the video module plugin's footer script runs, so no player is ever built.
 * Measured: 4 iframes and 1.7 MB of YouTube before, 0 iframes after.
 */
add_action( 'wp_enqueue_scripts', function () {
	if ( ! ja_perf_on( 'video_facade' ) ) {
		return;
	}
	wp_enqueue_script(
		'ja-lazy-videos',
		get_stylesheet_directory_uri() . '/js/lazy-videos.js',
		array(),
		'1.0',
		false // false = print in the head, this is deliberate
	);
}, 1 );

/**
 * 4. DEFER THE SCRIPTS THAT DO NOT NEED TO RUN BEFORE PAINT.
 *
 * The theme and builder runtime, the reviews slider and the lightbox are UI
 * behaviour. jQuery itself is left alone.
 */
function ja_perf_defer_tag( $tag ) {
	if ( false !== strpos( $tag, ' defer' ) || false !== strpos( $tag, ' async' ) ) {
		return $tag;
	}
	return str_replace( ' src=', ' defer src=', $tag );
}

add_filter( 'script_loader_tag', function ( $tag, $handle ) {
	if ( ! ja_perf_on( 'defer_assets' ) || is_admin() || is_customize_preview() ) {
		return $tag;
	}
	// Match on the asset URL rather than the handle. WordPress appends -js to a
	// handle when it builds the tag id, so google_gtagjs becomes
	// google_gtagjs-js and fl-automator becomes fl-automator-js: a handle read
	// off the rendered HTML is the id, not the handle. Handle names also change
	// between plugin versions. URLs do not.
	$urls = array(
		'/themes/bb-theme/js/',       // theme.min.js
		'/uploads/bb-plugin/cache/',  // per-layout JS and the layout bundle
		'/bb-plugin/js/libs/',        // imagesloaded, throttle-debounce, magnificpopup
		'/widget-google-reviews/',    // reviews slider
	);

	foreach ( $urls as $needle ) {
		if ( false !== strpos( $tag, $needle ) ) {
			return ja_perf_defer_tag( $tag );
		}
	}
	return $tag;
}, 10, 2 );

/**
 * jQuery Migrate: one less blocking request. Test the menu, the lightbox, the
 * reviews slider and the form after switching this on.
 */
add_action( 'wp_default_scripts', function ( $scripts ) {
	if ( is_admin() || ! ja_perf_on( 'defer_assets' ) ) {
		return;
	}
	if ( isset( $scripts->registered['jquery'] ) && $scripts->registered['jquery']->deps ) {
		$scripts->registered['jquery']->deps = array_diff(
			$scripts->registered['jquery']->deps,
			array( 'jquery-migrate' )
		);
	}
} );

/**
 * An unused animation stylesheet (4 KB) is in the head and nothing on the page uses it.
 */
add_action( 'wp_enqueue_scripts', function () {
	if ( ! ja_perf_on( 'defer_assets' ) || is_admin() ) {
		return;
	}
	// By URL, not by handle: an add-on enqueues the animation stylesheet under the
	// pp-animate handle, and the rendered id (pp-animate-css) is not the handle.
	global $wp_styles;
	if ( empty( $wp_styles->queue ) ) {
		return;
	}
	foreach ( $wp_styles->queue as $style_handle ) {
		$src = isset( $wp_styles->registered[ $style_handle ]->src )
			? (string) $wp_styles->registered[ $style_handle ]->src
			: '';
		if ( false !== strpos( $src, 'bbpowerpack/assets/css/animate.min.css' ) ) {
			wp_dequeue_style( $style_handle );
		}
	}
}, 100 );

/**
 * 5. GOOGLE TAG MANAGER OUT OF THE CRITICAL PATH.
 *
 * The analytics plugin prints google_gtagjs: 159 KB, 240 to 419 ms of main
 * thread blocking, 66 KB of it unused on load. Loaded on the first sign of a real
 * user instead, with a fallback so a reader who never interacts is still counted.
 *
 * Two hooks on purpose: the dequeue handles the normal case and the tag filter
 * blanks the tag if the analytics plugin got there first. On init the script is
 * not registered yet, which is why the dequeue hangs off wp_enqueue_scripts late.
 */
add_action( 'wp_enqueue_scripts', function () {
	if ( ! ja_perf_on( 'gtm_deferred' ) || is_admin() || is_user_logged_in() ) {
		return;
	}
	// Handle is google_gtagjs; the -js suffix only exists on the rendered id.
	wp_dequeue_script( 'google_gtagjs' );
	wp_deregister_script( 'google_gtagjs' );
}, 99 );

add_filter( 'script_loader_tag', function ( $tag, $handle ) {
	if ( ! ja_perf_on( 'gtm_deferred' ) ) {
		return $tag;
	}
	// Two checks on purpose: the handle prefix catches the analytics plugin's own
	// tag whoever prints it, and the URL check catches it if the handle is renamed.
	if ( 0 === strpos( (string) $handle, 'google_gtagjs' ) ) {
		return '';
	}
	if ( false !== strpos( $tag, 'googletagmanager.com/gtag/js' ) ) {
		return '';
	}
	return $tag;
}, 99, 2 );

add_action( 'wp_footer', function () {
	if ( ! ja_perf_on( 'gtm_deferred' ) || is_user_logged_in() ) {
		return;
	}
	$id = apply_filters( 'ja_perf_gtm_id', 'GT-KTTRSK4' );
	?>
<script>
(function () {
  var id = <?php echo wp_json_encode( $id ); ?>;
  var loaded = false;
  function load() {
    if (loaded) { return; }
    loaded = true;
    window.dataLayer = window.dataLayer || [];
    // The analytics plugin's inline snippet in the head already defines gtag and
    // has queued
    // its config call, and gtag.js replays whatever is in dataLayer when it
    // arrives. Only bootstrap when that snippet is missing: calling config a
    // second time sends a SECOND page_view and double counts the visit.
    if (typeof window.gtag !== 'function') {
      function gtag() { dataLayer.push(arguments); }
      window.gtag = gtag;
      gtag('js', new Date());
      gtag('config', id);
    }
    var s = document.createElement('script');
    s.async = true;
    s.src = 'https://www.googletagmanager.com/gtag/js?id=' + id;
    document.head.appendChild(s);
  }
  ['scroll', 'mousemove', 'touchstart', 'keydown', 'click'].forEach(function (e) {
    window.addEventListener(e, load, { once: true, passive: true });
  });
  window.addEventListener('load', function () { setTimeout(load, 4000); });
})();
</script>
	<?php
}, 20 );

/* -------------------------------------------------------------------------
 * 6. FONTS AND ICONS OFF THE THIRD-PARTY PATH.
 *
 * fonts_local: the page builder prints a fonts.googleapis.com stylesheet, 915 ms
 *   of render blocking measured, plus two extra origins for the browser to
 *   connect to. The same families and the same weights now sit in the child
 *   theme as self-hosted @font-face rules, so the request can go.
 *
 * icon_swap: everything the site draws from its icon font is 17 icons, confirmed
 *   against every URL in the sitemap. That stylesheet costs 455 ms of render
 *   blocking and the solid and regular font files are about 90 KB. The child
 *   theme draws those 17 as masked inline SVG, which inherits colour and size
 *   the same way. Do NOT switch this on before that CSS is in the child theme
 *   stylesheet, or the icons render as empty boxes.
 *
 * Both match on the URL, not the handle: the page builder builds the Google
 * Fonts handle from a hash of the current font selection, so it differs per page.
 * ---------------------------------------------------------------------- */

/**
 * Drop every queued stylesheet whose URL contains one of these needles.
 */
function ja_perf_dequeue_styles_by_url( array $needles ) {
	global $wp_styles;
	if ( empty( $wp_styles->queue ) ) {
		return;
	}
	foreach ( $wp_styles->queue as $handle ) {
		$src = isset( $wp_styles->registered[ $handle ]->src )
			? (string) $wp_styles->registered[ $handle ]->src
			: '';
		if ( '' === $src ) {
			continue;
		}
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $src, $needle ) ) {
				wp_dequeue_style( $handle );
				wp_deregister_style( $handle );
				break;
			}
		}
	}
}

add_action( 'wp_enqueue_scripts', function () {
	if ( is_admin() || is_customize_preview() ) {
		return;
	}
	// The page builder's editor is the front end with ?fl_builder, and it needs
	// its own icon font to draw its UI. Never strip assets while it is open.
	if ( isset( $_GET['fl_builder'] ) || isset( $_GET['fl_builder_ui'] ) ) {
		return;
	}
	if ( ja_perf_on( 'fonts_local' ) ) {
		ja_perf_dequeue_styles_by_url( array( 'fonts.googleapis.com' ) );
	}
	if ( ja_perf_on( 'icon_swap' ) ) {
		ja_perf_dequeue_styles_by_url( array( 'bb-plugin/fonts/fontawesome' ) );
	}
}, 100 );

/**
 * The same two removals, one hook later, on the tag itself.
 *
 * Needed because the page builder enqueues its Google Fonts stylesheet later
 * than wp_enqueue_scripts priority 100: the queue sweep above removes the icon
 * font but leaves fonts.googleapis.com on the page, measured on 11 Oct (icon
 * font gone, the fonts request still there). Filtering the printed tag cannot
 * miss, whichever plugin queued it and whenever it did so. Same belt and braces
 * as the analytics-tag removal.
 */
add_filter( 'style_loader_tag', function ( $tag, $handle, $href ) {
	if ( is_admin() || is_customize_preview() ) {
		return $tag;
	}
	if ( isset( $_GET['fl_builder'] ) || isset( $_GET['fl_builder_ui'] ) ) {
		return $tag;
	}
	$href = (string) $href;
	if ( '' === $href ) {
		return $tag;
	}
	if ( ja_perf_on( 'fonts_local' ) && false !== strpos( $href, 'fonts.googleapis.com' ) ) {
		return '';
	}
	if ( ja_perf_on( 'icon_swap' ) && false !== strpos( $href, 'bb-plugin/fonts/fontawesome' ) ) {
		return '';
	}
	return $tag;
}, 99, 3 );

/**
 * 6b. SMALL HYGIENE.
 * The header logo should not be lazy loaded. It is currently lazy and fetched
 * twice (78 KB at 1024x192 and 50 KB at 768x144) for a box displaying 330x62.
 */
add_filter( 'wp_get_attachment_image_attributes', function ( $attr, $attachment ) {
	$file = basename( (string) get_attached_file( $attachment->ID ) );
	if ( false !== strpos( $file, 'Logo-Jackson-Aces' ) ) {
		$attr['loading']       = 'eager';
		$attr['fetchpriority'] = 'high';
	}
	return $attr;
}, 20, 2 );

// No emoji script, no oEmbed discovery: requests nobody needs.
add_action( 'init', function () {
	remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	remove_action( 'wp_print_styles', 'print_emoji_styles' );
	remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
} );

// Repeat visits should not go back to WordPress inside five minutes.
add_filter( 'wp_headers', function ( $headers ) {
	if ( ! is_user_logged_in() ) {
		$headers['Cache-Control'] = 'public, max-age=600, stale-while-revalidate=86400';
	}
	return $headers;
} );

/**
 * Version the child theme stylesheet by its own modification time.
 *
 * WordPress serves it as style.css?ver=7.0.7, where 7.0.7 is the parent theme
 * version, so editing style.css does not change the URL and returning visitors
 * keep the old file for up to 30 days. Measured on staging 11 October: the hero
 * poster rule was live on the server but the URL was unchanged.
 */
add_filter( 'style_loader_src', function ( $src, $handle ) {
	// By URL: the handle is fl-child-theme, and the rendered id is fl-child-theme-css.
	if ( false === strpos( (string) $src, '/themes/bb-theme-child/style.css' ) ) {
		return $src;
	}
	$file = get_stylesheet_directory() . '/style.css';
	if ( file_exists( $file ) ) {
		$src = add_query_arg( 'v', filemtime( $file ), remove_query_arg( 'ver', $src ) );
	}
	return $src;
}, 10, 2 );

/**
 * 6c. GIVE IMAGES THEIR DIMENSIONS.
 *
 * Ten images on the homepage render with no width and height, which the audit
 * flags as "unsized images", and it is the classic layout shift hazard: until the
 * file arrives the browser has reserved no space for it. They all come through
 * wp_get_attachment_image, so it can be fixed centrally instead of in twenty
 * page builder modules. Only fills gaps: any dimension a module sets explicitly
 * still wins.
 */
add_filter( 'wp_get_attachment_image_attributes', function ( $attr, $attachment ) {
	if ( ! empty( $attr['width'] ) && ! empty( $attr['height'] ) ) {
		return $attr;
	}
	$src = wp_get_attachment_image_src( $attachment->ID, 'full' );
	if ( ! $src ) {
		return $attr;
	}
	if ( empty( $attr['width'] ) ) {
		$attr['width'] = $src[1];
	}
	if ( empty( $attr['height'] ) ) {
		$attr['height'] = $src[2];
	}
	return $attr;
}, 20, 2 );

/* -------------------------------------------------------------------------
 * 7. SETTINGS PAGE
 *    Settings, Site Performance. Exists so the feature switches can be flipped
 *    from wp-admin instead of WP-CLI: the work needs a toggle per optimisation,
 *    and SSH round trips are the slowest possible way to do it.
 * ---------------------------------------------------------------------- */
function ja_perf_flags() {
	return array(
		'preload_hero'   => 'Preload the hero poster',
		'video_facade'   => 'Build the video player only on click',
		'poster_rewrite' => 'Serve the smaller self-hosted video posters',
		'gtm_deferred'   => 'Load Google Tag Manager on first interaction',
		'fonts_local'    => 'Self-hosted fonts instead of the fonts.googleapis.com stylesheet',
		'icon_swap'      => 'Draw the icons as inline SVG and drop the icon font',
		'image_swap'     => 'Serve self-hosted AVIF copies of the heavy layout images',
		'a11y_fixes'     => 'Accessibility fixes: image alt text, form tabindex, control names',
		'agent_files'    => 'Serve llms.txt for AI agents',
		'defer_assets'   => 'Defer the theme and page builder scripts, drop unused CSS and a legacy jQuery shim',
	);
}

add_action( 'admin_menu', function () {
	add_options_page(
		'Site Performance',
		'Site Performance',
		'manage_options',
		'ja-performance',
		function () {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$flags = ja_perf_flags();

			if ( isset( $_POST['ja_perf_save'] ) ) {
				check_admin_referer( 'ja_perf_save' );
				foreach ( array_keys( $flags ) as $key ) {
					update_option( 'ja_perf_' . $key, isset( $_POST[ 'ja_perf_' . $key ] ) ? '1' : '0' );
				}
				echo '<div class="notice notice-success"><p><strong>Saved.</strong> Purge the page cache before measuring, otherwise you are measuring the old page.</p></div>';
			}

			echo '<div class="wrap"><h1>Site Performance</h1>';
			echo '<p>Each optimisation is independent. Switch one on, re-measure, then move to the next.</p>';
			// The nonce is what check_admin_referer() verifies on save. Without it
			// WordPress answers "The link you followed has expired" and nothing is
			// saved, which is exactly what happened on the first upload.
			echo '<form method="post">';
			wp_nonce_field( 'ja_perf_save' );
			echo '<table class="form-table"><tbody>';
			foreach ( $flags as $key => $label ) {
				echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
				echo '<label><input type="checkbox" name="ja_perf_' . esc_attr( $key ) . '" value="1"' . checked( ja_perf_on( $key ), true, false ) . '> enabled</label>';
				echo '</td></tr>';
			}
			echo '</tbody></table>';
			echo '<p><button class="button button-primary" name="ja_perf_save" value="1">Save changes</button></p>';
			echo '</form>';
			echo '<hr><p><em>Plugin file:</em> <code>wp-content/mu-plugins/ja-performance.php</code>. Deleting that file disables everything at once.</p>';
			echo '</div>';
		}
	);
} );
