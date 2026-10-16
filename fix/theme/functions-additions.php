<?php
/**
 * Performance fixes for the child theme.
 *
 * File to edit:  wp-content/themes/bb-theme-child/functions.php
 * Handle names below were read off the live HTML, so they match this install.
 *
 * Work through the blocks in order. Each block is independent: comment one out
 * at a time if you need to bisect. Test after every block, this theme has
 * page builder and its add-ons all touching the same pages.
 */


/* -------------------------------------------------------------------------
 * 1. Remove jQuery Migrate
 *    Saves one blocking request (5 KB) and one dependency edge.
 *    Only safe if nothing on the site calls the deprecated jQuery 1.x API.
 *    Test the contact form, the lightbox, the menu and any slider after this.
 * ---------------------------------------------------------------------- */
add_action( 'wp_default_scripts', function ( $scripts ) {
	if ( ! is_admin() && isset( $scripts->registered['jquery'] ) ) {
		$script = $scripts->registered['jquery'];
		if ( $script->deps ) {
			$script->deps = array_diff( $script->deps, array( 'jquery-migrate' ) );
		}
	}
} );


/* -------------------------------------------------------------------------
 * 2. Drop stylesheets that are not doing any work on this page
 *    pp-animate-css is an animation stylesheet (4 KB). Nothing in the homepage
 *    HTML uses an "animated"/"fadeIn" class, so it is dead weight. If you ever
 *    add an entrance animation, delete this block.
 * ---------------------------------------------------------------------- */
add_action( 'wp_enqueue_scripts', function () {
	if ( is_admin() ) {
		return;
	}
	wp_dequeue_style( 'pp-animate-css' );

	// The whole icon font: 13 KB CSS plus 91 KB of woff2 that the
	// theme preloads. Only remove this after replacing the icons in use
	// (play/pause controls, video audio, review stars) with inline SVG.
	// wp_dequeue_style( 'font-awesome-5-css' );
}, 100 );


/* -------------------------------------------------------------------------
 * 3. Defer the scripts that do not need to run before paint
 *    Everything here is UI behaviour: the theme's menu/scroll code, the page
 *    builder's layout runtime, the video module, the reviews slider.
 *    jQuery itself stays as-is, WordPress has other things depending on it.
 * ---------------------------------------------------------------------- */
add_filter( 'script_loader_tag', function ( $tag, $handle ) {
	if ( is_admin() || is_customize_preview() ) {
		return $tag;
	}

	$defer = array(
		'fl-automator-js',
		'imagesloaded-js',
		'jquery-throttle-js',
		'jquery-magnificpopup-js',
		'grw-public-main-js-js',
	);

	// The page builder's per-layout files carry a post id and a hash in the
	// handle, so match on the prefix rather than the full name.
	$defer_prefix = array( 'fl-builder-layout-', 'fl-builder-layout-bundle-' );

	foreach ( $defer as $h ) {
		if ( $h === $handle ) {
			return ja_defer_tag( $tag );
		}
	}
	foreach ( $defer_prefix as $p ) {
		if ( 0 === strpos( $handle, $p ) ) {
			return ja_defer_tag( $tag );
		}
	}
	return $tag;
}, 10, 2 );

/**
 * Add defer without touching a tag that already has defer or async, so a
 * plugin that got there first does not end up with the attribute twice.
 */
function ja_defer_tag( $tag ) {
	if ( false !== strpos( $tag, ' defer' ) || false !== strpos( $tag, ' async' ) ) {
		return $tag;
	}
	return str_replace( ' src=', ' defer src=', $tag );
}


/* -------------------------------------------------------------------------
 * 4. The hero image: make it discoverable, then stop the JS from revealing it
 *
 *    This is the block that moves LCP, but preloading on its own is NOT enough
 *    and it is worth knowing why. Measured on the live page 11 Oct: the hero
 *    fallback image is applied by the page builder's JS at 6.8 s. A preload
 *    starts the download earlier (saving about 1.1 s of transfer on 4G) but
 *    the paint still waits for that JS.
 *
 *    So two steps, in this order:
 *      a) Server-render the hero. In the page builder, edit the top row, remove
 *         the background video, and use either a Row background photo or an
 *         Image module for the banner. A CSS row background works but gets no
 *         fetchpriority, which is exactly why the contact page hero still
 *         loads its image at 3.5 s. An Image module with fetchpriority high is
 *         the best of the three.
 *      b) Then preload it here, as a support act. Point the URLs at the
 *         prebuilt AVIF set in fix/push/assets (the 750px hero is 4 KB where
 *         the source file was 33 KB).
 * ---------------------------------------------------------------------- */
function ja_the_hero_image_url() {
	// Root relative. Substitute the file name of the hero you server-render.
	return '/wp-content/uploads/YYYY/MM/hero-1920.avif';
}

/**
 * Step (b): the preload. Enable this once the hero row has a Background Photo
 * set, because that is what makes the image server-rendered.
 *
 * Measured on staging 11 October: the page builder applies the background-video
 * fallback image at 6.8 to 7.4 s (initiator: css, an inline style applied by
 * script). A preload moves the fetch to 2.7 s but the paint still waits for
 * that script, so a preload on its own does not fix LCP. With the row set to a
 * background photo, the image is in the served CSS, and this preload removes
 * the wait for the layout stylesheet (measured at 3.5 s without it on the
 * contact page).
 */
// add_action( 'wp_head', function () {
// 	$url = ja_the_hero_image_url();
// 	if ( ! $url ) {
// 		return;
// 	}
// 	// media queries keep the preload honest: a phone should not fetch the 1920px file.
// 	echo "\n<link rel=\"preload\" as=\"image\" media=\"(min-width: 769px)\" href=\"" . esc_url( $url ) . "\">\n";
// 	echo "<link rel=\"preload\" as=\"image\" media=\"(max-width: 768px)\" href=\"" . esc_url( str_replace( '-1920.', '-750.', $url ) ) . "\">\n";
// }, 0 );

/**
 * The page builder's own image markup gets fetchpriority high on the first
 * content image and eager loading, which is what we want for anything above
 * the fold. Below the fold keeps WordPress's lazy loading.
 */
add_filter( 'wp_get_attachment_image_attributes', function ( $attr, $attachment, $size ) {
	static $done = false;
	if ( $done ) {
		return $attr;
	}
	$done               = true;
	$attr['fetchpriority'] = 'high';
	$attr['loading']    = 'eager';
	unset( $attr['decoding'] );
	return $attr;
}, 10, 3 );

/**
 * Never lazy-load the header logo. It is currently lazy, fetched twice (78 KB
 * at 1024x192 and 50 KB at 768x144) for a box that displays at 330x62.
 *
 * This matches on the file name because the page builder renders its own logo
 * markup, so there is no attachment context to hook. Adjust the needle if the
 * logo file gets renamed.
 */
add_filter( 'wp_get_attachment_image_attributes', function ( $attr, $attachment ) {
	$file = basename( (string) get_attached_file( $attachment->ID ) );
	if ( false !== strpos( $file, 'Logo-Jackson-Aces' ) ) {
		$attr['loading']       = 'eager';
		$attr['fetchpriority'] = 'high';
	}
	return $attr;
}, 20, 2 );


/* -------------------------------------------------------------------------
 * 5. Google Fonts: serve them yourself
 *    The fonts.googleapis.com stylesheet is render blocking and costs extra
 *    DNS, TCP and TLS before the browser knows any CSS. The page builder builds
 *    that request, so dequeue its handle and print your own preload plus
 *    @font-face rules pointing at self-hosted woff2 files.
 *
 *    The weights actually used are Raleway 400 and 700, Kanit 400 and 600;
 *    self-host them in:
 *      wp-content/themes/bb-theme-child/fonts/
 * ---------------------------------------------------------------------- */
add_action( 'wp_enqueue_scripts', function () {
	if ( is_admin() ) {
		return;
	}
	// The page builder's Google Fonts handle contains a hash, so match the prefix.
	global $wp_styles;
	if ( ! empty( $wp_styles->queue ) ) {
		foreach ( $wp_styles->queue as $handle ) {
			if ( 0 === strpos( $handle, 'fl-builder-google-fonts-' ) ) {
				wp_dequeue_style( $handle );
			}
		}
	}
	wp_enqueue_style( 'ja-fonts', get_stylesheet_directory_uri() . '/fonts/fonts.css', array(), '1.0' );
}, 100 );

add_action( 'wp_head', function () {
	$base = get_stylesheet_directory_uri() . '/fonts/';
	// Only the faces used above the fold. Everything else can swap in.
	foreach ( array( 'raleway-400', 'kanit-600' ) as $face ) {
		echo "<link rel=\"preload\" as=\"font\" type=\"font/woff2\" crossorigin href=\"" . esc_url( $base . $face . '.woff2' ) . "\">\n";
	}
}, 2 );


/* -------------------------------------------------------------------------
 * 6. Google Tag Manager: get it out of the critical path
 *    The analytics plugin prints google_gtagjs (159 KB, 392 to 419 ms of main
 *    thread blocking on this site, 66 KB unused on load). Load it on the first
 *    sign of a real user instead. Tag Manager itself stays configured in the
 *    container, nothing in the GTM UI needs to change.
 *
 *    Two hooks on purpose: the dequeue handles the normal case, and the tag
 *    filter blanks the tag if the analytics plugin got there first. On init the
 *    script is not registered yet, which is why the dequeue has to hang off
 *    wp_enqueue_scripts at a late priority.
 * ---------------------------------------------------------------------- */
add_action( 'wp_enqueue_scripts', function () {
	if ( is_admin() || is_user_logged_in() ) {
		return;
	}
	wp_dequeue_script( 'google_gtagjs-js' );
	wp_deregister_script( 'google_gtagjs-js' );
}, 99 );

add_filter( 'script_loader_tag', function ( $tag, $handle ) {
	if ( 'google_gtagjs-js' === $handle || 'google_gtagjs-js-after' === $handle ) {
		return '';
	}
	return $tag;
}, 99, 2 );

add_action( 'wp_footer', function () {
	$id = 'GT-KTTRSK4';
	?>
<script>
(function () {
  var loaded = false;
  function load() {
    if (loaded) { return; }
    loaded = true;
    var s = document.createElement('script');
    s.async = true;
    s.src = 'https://www.googletagmanager.com/gtag/js?id=<?php echo esc_js( $id ); ?>';
    document.head.appendChild(s);
    window.dataLayer = window.dataLayer || [];
    function gtag() { dataLayer.push(arguments); }
    window.gtag = gtag;
    gtag('js', new Date());
    gtag('config', '<?php echo esc_js( $id ); ?>');
  }
  ['scroll', 'mousemove', 'touchstart', 'keydown', 'click'].forEach(function (e) {
    window.addEventListener(e, load, { once: true, passive: true });
  });
  // do not lose the pageview for someone who just reads
  window.addEventListener('load', function () { setTimeout(load, 4000); });
})();
</script>
	<?php
}, 20 );


/* -------------------------------------------------------------------------
 * 7. YouTube facades: only build an iframe when the visitor asks for one
 *    All four video modules currently create a full YouTube player on load.
 *    lazy-videos.js takes the data-src away before the video module plugin's
 *    footer script runs and builds the iframe on click instead.
 *
 *    This MUST print in the head. If it loads in the footer, that plugin has
 *    already created the players and the timing trick is lost. Measured on
 *    11 Oct: 4 iframes and 1.7 MB before, 0 iframes after.
 * ---------------------------------------------------------------------- */
add_action( 'wp_enqueue_scripts', function () {
	wp_enqueue_script(
		'ja-lazy-videos',
		get_stylesheet_directory_uri() . '/js/lazy-videos.js',
		array(),
		'1.0',
		false // false = print in the head, this is deliberate
	);
}, 1 );

/**
 * The video module plugin asks YouTube for maxresdefault.jpg (1280x720, 140 to
 * 148 KB) for every video on the page. Rewriting the URL in the served HTML is
 * the only way to avoid those fetches: by the time JavaScript could swap the
 * src, the parser has already started the download.
 *
 * Two options, pick one:
 *   a) sddefault.webp on the same host, about 20 KB per poster, no extra work.
 *   b) your own posters from fix/push/assets, which also removes the third
 *      party connection. Upload them, then uncomment the second replacement
 *      and map the id in the callback.
 */
add_action( 'template_redirect', function () {
	if ( is_admin() || is_feed() || is_robots() ) {
		return;
	}
	ob_start( function ( $html ) {
		if ( false === strpos( $html, 'i.ytimg.com' ) ) {
			return $html;
		}
		// (a) smaller file, same CDN
		$html = preg_replace(
			'#(https://i\.ytimg\.com/vi/[A-Za-z0-9_-]+/)maxresdefault\.jpg#',
			'$1sddefault.webp',
			$html
		);
		// (b) self-hosted poster, uncomment after uploading your own posters
		// $html = preg_replace_callback(
		// 	'#https://i\.ytimg\.com/vi/([A-Za-z0-9_-]+)/[a-z]+default\.(jpg|webp)#',
		// 	function ( $m ) {
		// 		return '/wp-content/uploads/posters/yt-' . $m[1] . '-640.avif';
		// 	},
		// 	$html
		// );
		return $html;
	} );
}, 1 );


/* -------------------------------------------------------------------------
 * 8. Server-side hygiene that costs nothing
 * ---------------------------------------------------------------------- */
// No emoji script and no oEmbed discovery: both add requests nobody needs.
add_action( 'init', function () {
	remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	remove_action( 'wp_print_styles', 'print_emoji_styles' );
	remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
} );

// Tell the browser the page can be reused while WordPress refreshes it behind the scenes.
add_filter( 'wp_headers', function ( $headers ) {
	if ( ! is_user_logged_in() ) {
		$headers['Cache-Control'] = 'public, max-age=600, stale-while-revalidate=86400';
	}
	return $headers;
} );
