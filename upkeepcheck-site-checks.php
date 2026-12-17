<?php
/**
 * Plugin Name: UpkeepCheck Site Checks
 * Plugin URI: https://upkeepcheck.com/plugins/site-checks/
 * Description: Reads your own pages from your site's server, the way a search engine sees them. Finds noindex left on, missing or double H1, wrong canonicals, title and description length, old years in titles, broken buy links, and checks ads.txt and AdSense. Has a launch checklist, and can clean up small faults as pages are served (opt in).
 * Version: 1.1.1
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Author: Upkeep Check
 * Author URI: https://upkeepcheck.com/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: upkeepcheck-site-checks
 *
 * @package UpkeepSiteChecks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'UPKEEP_SC_VERSION', '1.1.1' );

require_once __DIR__ . '/inc/cleanup.php';
define( 'UPKEEP_SC_OPT', 'upkeep_sc_opts' );
define( 'UPKEEP_SC_STATE', 'upkeep_sc_state' );
define( 'UPKEEP_SC_STEP', 'upkeep_sc_step' );
define( 'UPKEEP_SC_DAILY', 'upkeep_sc_daily' );

/**
 * Settings with their defaults.
 *
 * @return array
 */
function upkeep_sc_opts() {
	$o = get_option( UPKEEP_SC_OPT, array() );
	if ( ! is_array( $o ) ) {
		$o = array();
	}
	return array_merge(
		array(
			'daily' => 0,
			'pages' => 25,
			'buy'   => 0,
			'hosts' => "amazon.com\namzn.to\namzn.com\nwalmart.com\nebay.com\nbestbuy.com\ntarget.com\nshareasale.com\nshop-links.co",
		),
		$o
	);
}

/**
 * The hosts that count as buy links, one per line in the setting.
 *
 * @return string[]
 */
function upkeep_sc_hosts() {
	$o = upkeep_sc_opts();
	$h = preg_split( '/[\s,]+/', strtolower( (string) $o['hosts'] ) );
	return array_values( array_filter( array_unique( $h ) ) );
}

/**
 * The saved state of the last run.
 *
 * @return array
 */
function upkeep_sc_state() {
	$s = get_option( UPKEEP_SC_STATE, array() );
	if ( ! is_array( $s ) ) {
		$s = array();
	}
	return array_merge(
		array(
			'running' => 0,
			'started' => 0,
			'last'    => 0,
			'done'    => 0,
			'queue'   => array(),
			'links'   => array(),
			'seen'    => array(),
			'pages'   => 0,
			'nlinks'  => 0,
			'issues'  => array(),
			'site'    => array(),
		),
		$s
	);
}

/**
 * Read a page of this site the way a visitor's browser would.
 *
 * @param string $url  Address.
 * @param int    $size Biggest body to keep, in bytes.
 * @return array|WP_Error code, robots header, body.
 */
function upkeep_sc_fetch( $url, $size = 600000 ) {
	$res = wp_remote_get(
		$url,
		array(
			'timeout'     => 12,
			'redirection' => 3,
			'user-agent'  => 'Mozilla/5.0 (compatible; UpkeepSiteChecks/' . UPKEEP_SC_VERSION . '; +https://upkeepcheck.com/)',
			'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ),
		)
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$robots = wp_remote_retrieve_header( $res, 'x-robots-tag' );
	if ( is_array( $robots ) ) {
		$robots = implode( ',', $robots );
	}
	return array(
		'code'   => (int) wp_remote_retrieve_response_code( $res ),
		'robots' => strtolower( (string) $robots ),
		'body'   => substr( (string) wp_remote_retrieve_body( $res ), 0, $size ),
	);
}

/**
 * Parse HTML into a document, quietly.
 *
 * @param string $html HTML.
 * @return DOMDocument|null
 */
function upkeep_sc_dom( $html ) {
	if ( '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
		return null;
	}
	$prev = libxml_use_internal_errors( true );
	$dom  = new DOMDocument();
	$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
	libxml_clear_errors();
	libxml_use_internal_errors( $prev );
	return $dom;
}

/**
 * Make an address comparable: no scheme, no www, no query, no trailing slash.
 *
 * @param string $u Address.
 * @return string
 */
function upkeep_sc_norm( $u ) {
	$p = wp_parse_url( (string) $u );
	if ( empty( $p['host'] ) ) {
		return '';
	}
	$host = preg_replace( '/^www\./', '', strtolower( $p['host'] ) );
	$path = isset( $p['path'] ) ? rtrim( $p['path'], '/' ) : '';
	return $host . $path;
}

/**
 * Run every page check on one page.
 *
 * @param string $url  Address of the page.
 * @param array  $page What upkeep_sc_fetch returned.
 * @return array List of array( check, message ).
 */
function upkeep_sc_check_page( $url, $page ) {
	$out = array();
	if ( 200 !== $page['code'] ) {
		$out[] = array( 'status', sprintf( /* translators: %d: HTTP status. */ __( 'The page answered %d instead of 200.', 'upkeepcheck-site-checks' ), $page['code'] ) );
		return $out;
	}
	if ( false !== strpos( $page['robots'], 'noindex' ) ) {
		$out[] = array( 'noindex', __( 'The server sends a noindex header (X-Robots-Tag), so search engines skip this page.', 'upkeepcheck-site-checks' ) );
	}
	$dom = upkeep_sc_dom( $page['body'] );
	if ( ! $dom ) {
		return $out;
	}
	$xp = new DOMXPath( $dom );

	foreach ( $xp->query( '//meta[translate(@name,"ROBTS","robts")="robots"]/@content' ) as $a ) {
		if ( false !== stripos( $a->nodeValue, 'noindex' ) ) {
			$out[] = array( 'noindex', __( 'The page has a noindex tag, so search engines skip it.', 'upkeepcheck-site-checks' ) );
			break;
		}
	}

	$title = '';
	$t     = $xp->query( '//title' );
	if ( $t->length ) {
		$title = trim( preg_replace( '/\s+/', ' ', $t->item( 0 )->textContent ) );
	}
	$tl = function_exists( 'mb_strlen' ) ? mb_strlen( $title ) : strlen( $title );
	if ( '' === $title ) {
		$out[] = array( 'title', __( 'No title tag.', 'upkeepcheck-site-checks' ) );
	} elseif ( $tl > 60 ) {
		/* translators: %d: number of characters. */
		$out[] = array( 'title', sprintf( __( 'The title is %d characters. Google usually cuts it after about 60.', 'upkeepcheck-site-checks' ), $tl ) );
	} elseif ( $tl < 15 ) {
		/* translators: %d: number of characters. */
		$out[] = array( 'title', sprintf( __( 'The title is only %d characters. A fuller one tells people more.', 'upkeepcheck-site-checks' ), $tl ) );
	}

	$desc = '';
	foreach ( $xp->query( '//meta[translate(@name,"DESCRIPTION","description")="description"]/@content' ) as $a ) {
		$desc = trim( preg_replace( '/\s+/', ' ', $a->nodeValue ) );
		break;
	}
	$dl = function_exists( 'mb_strlen' ) ? mb_strlen( $desc ) : strlen( $desc );
	if ( '' === $desc ) {
		$out[] = array( 'desc', __( 'No meta description. Google will pick a piece of the page.', 'upkeepcheck-site-checks' ) );
	} elseif ( $dl > 160 ) {
		/* translators: %d: number of characters. */
		$out[] = array( 'desc', sprintf( __( 'The meta description is %d characters. Google usually cuts it after about 160.', 'upkeepcheck-site-checks' ), $dl ) );
	} elseif ( $dl < 70 ) {
		/* translators: %d: number of characters. */
		$out[] = array( 'desc', sprintf( __( 'The meta description is only %d characters.', 'upkeepcheck-site-checks' ), $dl ) );
	}

	$h1s = $xp->query( '//h1' );
	if ( 0 === $h1s->length ) {
		$out[] = array( 'h1', __( 'No H1 heading.', 'upkeepcheck-site-checks' ) );
	} elseif ( $h1s->length > 1 ) {
		/* translators: %d: number of H1 headings. */
		$out[] = array( 'h1', sprintf( __( '%d H1 headings. A page should have one.', 'upkeepcheck-site-checks' ), $h1s->length ) );
	}

	$canon = $xp->query( '//link[translate(@rel,"CANONIAL","canonial")="canonical"]/@href' );
	if ( 0 === $canon->length ) {
		$out[] = array( 'canonical', __( 'No canonical tag.', 'upkeepcheck-site-checks' ) );
	} else {
		$c = trim( $canon->item( 0 )->nodeValue );
		if ( upkeep_sc_norm( $c ) !== upkeep_sc_norm( $url ) ) {
			/* translators: %s: the canonical address. */
			$out[] = array( 'canonical', sprintf( __( 'The canonical points somewhere else: %s', 'upkeepcheck-site-checks' ), $c ) );
		}
	}

	$year = (int) gmdate( 'Y' );
	$seen = array();
	$h1t  = $h1s->length ? $h1s->item( 0 )->textContent : '';
	if ( preg_match_all( '/\b(20[0-9]{2})\b/', $title . ' ' . $h1t, $m ) ) {
		foreach ( array_unique( $m[1] ) as $y ) {
			if ( (int) $y < $year && (int) $y >= 2000 ) {
				$seen[] = $y;
			}
		}
	}
	if ( $seen ) {
		/* translators: 1: old year, 2: this year. */
		$out[] = array( 'year', sprintf( __( 'The title or heading says %1$s. It is %2$s now. If the page is not about that year, update it.', 'upkeepcheck-site-checks' ), implode( ', ', $seen ), $year ) );
	}
	return $out;
}

/**
 * Buy links on a page: links to the listed hosts, or marked sponsored.
 *
 * @param string $html Page HTML.
 * @return string[]
 */
function upkeep_sc_buy_links( $html ) {
	$dom = upkeep_sc_dom( $html );
	if ( ! $dom ) {
		return array();
	}
	$hosts = upkeep_sc_hosts();
	$own   = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	$out   = array();
	foreach ( ( new DOMXPath( $dom ) )->query( '//a[@href]' ) as $a ) {
		$h = trim( $a->getAttribute( 'href' ) );
		if ( ! preg_match( '#^https?://#i', $h ) ) {
			continue;
		}
		$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $h, PHP_URL_HOST ) ) );
		if ( '' === $host || $host === $own ) {
			continue;
		}
		$hit = false !== stripos( ' ' . $a->getAttribute( 'rel' ) . ' ', 'sponsored' );
		foreach ( $hosts as $x ) {
			if ( $host === $x || substr( $host, -strlen( $x ) - 1 ) === '.' . $x ) {
				$hit = true;
				break;
			}
		}
		if ( $hit ) {
			$out[ md5( $h ) ] = $h;
		}
	}
	return array_values( $out );
}

/**
 * Check one buy link. Only a missing page or a dead host counts as broken.
 *
 * @param string $url Address.
 * @return string Empty if fine, else the reason.
 */
function upkeep_sc_check_link( $url ) {
	$args = array(
		'timeout'     => 8,
		'redirection' => 5,
		'user-agent'  => 'Mozilla/5.0 (compatible; UpkeepSiteChecks/' . UPKEEP_SC_VERSION . '; +https://upkeepcheck.com/)',
	);
	$res  = wp_remote_head( $url, $args );
	if ( ! is_wp_error( $res ) && in_array( (int) wp_remote_retrieve_response_code( $res ), array( 403, 405, 429, 500, 501, 503 ), true ) ) {
		$res = wp_remote_get( $url, $args );
	}
	if ( is_wp_error( $res ) ) {
		$m = $res->get_error_message();
		if ( false !== stripos( $m, 'resolve' ) || false !== stripos( $m, 'could not connect' ) ) {
			return __( 'The address does not answer.', 'upkeepcheck-site-checks' );
		}
		return '';
	}
	$c = (int) wp_remote_retrieve_response_code( $res );
	if ( 404 === $c || 410 === $c ) {
		/* translators: %d: HTTP status. */
		return sprintf( __( 'The shop answers %d: the product page is gone.', 'upkeepcheck-site-checks' ), $c );
	}
	return '';
}

/**
 * Site wide checks, from the home page and a few fixed addresses.
 *
 * @return array id => array( ok (true, false or null), message ).
 */
function upkeep_sc_site_checks() {
	$r = array();

	$pub = (bool) get_option( 'blog_public' );
	$r['public'] = array( $pub, $pub ? __( 'Search engines are allowed.', 'upkeepcheck-site-checks' ) : __( 'WordPress is asking search engines to stay away. Untick it in Settings, Reading.', 'upkeepcheck-site-checks' ) );

	$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
	$r['https'] = array( $https, $https ? __( 'The site address uses https.', 'upkeepcheck-site-checks' ) : __( 'The site address starts with http, not https.', 'upkeepcheck-site-checks' ) );

	$pl = (string) get_option( 'permalink_structure' );
	$r['permalinks'] = array( '' !== $pl, '' !== $pl ? __( 'Page addresses use words.', 'upkeepcheck-site-checks' ) : __( 'Page addresses look like ?p=123. Pick Post name in Settings, Permalinks.', 'upkeepcheck-site-checks' ) );

	$tag  = trim( (string) get_option( 'blogdescription' ) );
	$tagok = ( '' !== $tag && 'Just another WordPress site' !== $tag );
	$r['tagline'] = array( $tagok, $tagok ? __( 'The tagline is set.', 'upkeepcheck-site-checks' ) : __( 'The tagline is empty or still the WordPress default.', 'upkeepcheck-site-checks' ) );

	$r['icon'] = array( (bool) has_site_icon(), has_site_icon() ? __( 'A site icon is set.', 'upkeepcheck-site-checks' ) : __( 'No site icon (Appearance, Customize, Site Identity).', 'upkeepcheck-site-checks' ) );

	$pp = get_privacy_policy_url();
	$r['privacy'] = array( '' !== $pp, '' !== $pp ? __( 'A privacy policy page is published.', 'upkeepcheck-site-checks' ) : __( 'No privacy policy page is chosen (Settings, Privacy).', 'upkeepcheck-site-checks' ) );

	$sample = get_posts(
		array(
			'name'           => 'hello-world',
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
		)
	);
	$sample2 = get_posts(
		array(
			'name'           => 'sample-page',
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
		)
	);
	$left = (bool) ( $sample || $sample2 );
	$r['sample'] = array( ! $left, $left ? __( 'WordPress\'s sample post or page is still published.', 'upkeepcheck-site-checks' ) : __( 'The WordPress sample content is gone.', 'upkeepcheck-site-checks' ) );

	$home = upkeep_sc_fetch( home_url( '/' ) );
	$body = is_array( $home ) ? $home['body'] : '';
	if ( ! is_array( $home ) ) {
		$r['home'] = array( false, __( 'The home page could not be read from the server.', 'upkeepcheck-site-checks' ) );
	} else {
		$r['home'] = array( 200 === $home['code'], 200 === $home['code'] ? __( 'The home page answers 200.', 'upkeepcheck-site-checks' ) : sprintf( /* translators: %d: HTTP status. */ __( 'The home page answers %d.', 'upkeepcheck-site-checks' ), $home['code'] ) );
	}

	$robots = upkeep_sc_fetch( home_url( '/robots.txt' ), 50000 );
	$block  = false;
	if ( is_array( $robots ) && 200 === $robots['code'] ) {
		$star = false;
		foreach ( preg_split( '/\r?\n/', $robots['body'] ) as $line ) {
			$line = strtolower( trim( preg_replace( '/#.*/', '', $line ) ) );
			if ( 0 === strpos( $line, 'user-agent:' ) ) {
				$star = ( '*' === trim( substr( $line, 11 ) ) );
			} elseif ( $star && preg_match( '#^disallow:\s*/\s*$#', $line ) ) {
				$block = true;
			}
		}
	}
	$r['robots'] = array( ! $block, $block ? __( 'robots.txt blocks every crawler from the whole site.', 'upkeepcheck-site-checks' ) : __( 'robots.txt does not block the site.', 'upkeepcheck-site-checks' ) );

	$sm = false;
	foreach ( array( '/wp-sitemap.xml', '/sitemap.xml', '/sitemap_index.xml' ) as $p ) {
		$x = upkeep_sc_fetch( home_url( $p ), 20000 );
		if ( is_array( $x ) && 200 === $x['code'] && ( false !== stripos( $x['body'], '<urlset' ) || false !== stripos( $x['body'], '<sitemapindex' ) ) ) {
			$sm = true;
			break;
		}
	}
	$r['sitemap'] = array( $sm, $sm ? __( 'A sitemap answers.', 'upkeepcheck-site-checks' ) : __( 'No sitemap found at /wp-sitemap.xml, /sitemap.xml or /sitemap_index.xml.', 'upkeepcheck-site-checks' ) );

	$ga = (bool) preg_match( '#googletagmanager\.com/(gtag/js|gtm\.js)|google-analytics\.com/analytics\.js#i', $body );
	$r['analytics'] = array( $ga ? true : null, $ga ? __( 'Google Analytics or Tag Manager code is on the home page.', 'upkeepcheck-site-checks' ) : __( 'No Google Analytics code found on the home page. Skip this if you use something else.', 'upkeepcheck-site-checks' ) );

	$pubs = array();
	if ( preg_match_all( '/ca-pub-([0-9]{10,20})/', $body, $m ) ) {
		$pubs = array_unique( $m[1] );
	}
	$ads  = upkeep_sc_fetch( home_url( '/ads.txt' ), 50000 );
	$adsp = array();
	if ( is_array( $ads ) && 200 === $ads['code'] && preg_match_all( '/google\.com\s*,\s*pub-([0-9]{10,20})/i', $ads['body'], $m2 ) ) {
		$adsp = array_unique( $m2[1] );
	}
	if ( $pubs ) {
		$r['adsense'] = array( true, __( 'AdSense code is on the home page.', 'upkeepcheck-site-checks' ) );
		if ( ! $adsp ) {
			$r['adstxt'] = array( false, __( 'AdSense code is on the page but ads.txt has no google.com line. Google can pause ads without it.', 'upkeepcheck-site-checks' ) );
		} elseif ( array_diff( $pubs, $adsp ) ) {
			$r['adstxt'] = array( false, __( 'ads.txt has a different publisher number than the AdSense code on the page.', 'upkeepcheck-site-checks' ) );
		} else {
			$r['adstxt'] = array( true, __( 'ads.txt matches the AdSense code.', 'upkeepcheck-site-checks' ) );
		}
	} else {
		$r['adsense'] = array( null, __( 'No AdSense code found on the home page. Skip this if the site does not use AdSense.', 'upkeepcheck-site-checks' ) );
		$r['adstxt']  = array( null, $adsp ? __( 'ads.txt is there.', 'upkeepcheck-site-checks' ) : __( 'No ads.txt. Needed once you add AdSense.', 'upkeepcheck-site-checks' ) );
	}
	return $r;
}

/**
 * Whether a run is marked running but no step has happened for 15 minutes, which means WP-Cron is not firing.
 *
 * @param array $s Saved state.
 * @return bool
 */
function upkeep_sc_stalled( $s ) {
	$last = max( (int) $s['started'], (int) $s['last'] );
	return ! empty( $s['running'] ) && time() - $last > 15 * MINUTE_IN_SECONDS;
}

/**
 * Start a run: the home page and the newest public pages and posts.
 *
 * @return bool False if one is already running.
 */
function upkeep_sc_start() {
	$s = upkeep_sc_state();
	if ( $s['running'] && ! upkeep_sc_stalled( $s ) ) {
		return false;
	}
	$o     = upkeep_sc_opts();
	$types = array_diff( array_keys( get_post_types( array( 'public' => true ) ) ), array( 'attachment' ) );
	$ids   = get_posts(
		array(
			'post_type'      => array_values( $types ),
			'post_status'    => 'publish',
			'posts_per_page' => max( 5, min( 100, (int) $o['pages'] ) ),
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'has_password'   => false,
		)
	);
	$queue = array( home_url( '/' ) );
	foreach ( $ids as $id ) {
		$u = get_permalink( $id );
		if ( $u && ! in_array( $u, $queue, true ) ) {
			$queue[] = $u;
		}
	}
	update_option(
		UPKEEP_SC_STATE,
		array(
			'running' => 1,
			'started' => time(),
			'last'    => time(),
			'done'    => (int) $s['done'],
			'queue'   => $queue,
			'links'   => array(),
			'seen'    => array(),
			'pages'   => 0,
			'nlinks'  => 0,
			'issues'  => array(),
			'site'    => upkeep_sc_site_checks(),
		),
		false
	);
	wp_schedule_single_event( time() + 5, UPKEEP_SC_STEP );
	return true;
}

/**
 * One step: five pages, then, when the pages are done, ten buy links.
 */
function upkeep_sc_step() {
	$s = upkeep_sc_state();
	if ( ! $s['running'] ) {
		return;
	}
	$s['last'] = time();
	$o         = upkeep_sc_opts();
	if ( $s['queue'] ) {
		for ( $i = 0; $i < 5 && $s['queue']; $i++ ) {
			$url  = array_shift( $s['queue'] );
			$page = upkeep_sc_fetch( $url );
			++$s['pages'];
			if ( is_wp_error( $page ) ) {
				$s['issues'][] = array( 'u' => $url, 'c' => 'status', 'm' => __( 'The page could not be read from the server.', 'upkeepcheck-site-checks' ) );
				continue;
			}
			foreach ( upkeep_sc_check_page( $url, $page ) as $f ) {
				$s['issues'][] = array( 'u' => $url, 'c' => $f[0], 'm' => $f[1] );
			}
			if ( ! empty( $o['buy'] ) && 200 === $page['code'] ) {
				foreach ( upkeep_sc_buy_links( $page['body'] ) as $l ) {
					$k = md5( $l );
					if ( ! isset( $s['seen'][ $k ] ) && count( $s['links'] ) < 300 ) {
						$s['seen'][ $k ] = 1;
						$s['links'][]    = array( $l, $url );
					}
				}
			}
		}
	} elseif ( $s['links'] ) {
		for ( $i = 0; $i < 10 && $s['links']; $i++ ) {
			$l = array_shift( $s['links'] );
			++$s['nlinks'];
			$why = upkeep_sc_check_link( $l[0] );
			if ( '' !== $why ) {
				$s['issues'][] = array( 'u' => $l[1], 'c' => 'buy', 'm' => $l[0] . ' ' . $why );
			}
		}
	}
	if ( ! $s['queue'] && ! $s['links'] ) {
		$s['running'] = 0;
		$s['done']    = time();
		$s['seen']    = array();
		$s['issues']  = array_slice( $s['issues'], 0, 500 );
		update_option( UPKEEP_SC_STATE, $s, false );
		return;
	}
	update_option( UPKEEP_SC_STATE, $s, false );
	wp_schedule_single_event( time() + 10, UPKEEP_SC_STEP );
}
add_action( UPKEEP_SC_STEP, 'upkeep_sc_step' );

/**
 * The daily run, if switched on.
 */
add_action(
	UPKEEP_SC_DAILY,
	function () {
		$o = upkeep_sc_opts();
		if ( ! empty( $o['daily'] ) ) {
			upkeep_sc_start();
		}
	}
);

add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( UPKEEP_SC_DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', UPKEEP_SC_DAILY );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( UPKEEP_SC_DAILY );
		wp_clear_scheduled_hook( UPKEEP_SC_STEP );
	}
);

add_action(
	'admin_menu',
	function () {
		add_management_page( __( 'Site Checks', 'upkeepcheck-site-checks' ), __( 'Site Checks', 'upkeepcheck-site-checks' ), 'manage_options', 'upkeepcheck-site-checks', 'upkeep_sc_page' );
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=upkeepcheck-site-checks' ) ) . '">' . esc_html__( 'Site Checks', 'upkeepcheck-site-checks' ) . '</a>' );
		return $links;
	}
);

add_action(
	'admin_post_upkeep_sc_run',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'upkeepcheck-site-checks' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'upkeep_sc_run' );
		$ok = upkeep_sc_start();
		wp_safe_redirect( admin_url( 'tools.php?page=upkeepcheck-site-checks&' . ( $ok ? 'started=1' : 'busy=1' ) ) );
		exit;
	}
);

add_action(
	'admin_post_upkeep_sc_save',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change this.', 'upkeepcheck-site-checks' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'upkeep_sc_save' );
		$o          = upkeep_sc_opts();
		$o['daily'] = empty( $_POST['daily'] ) ? 0 : 1;
		$o['buy']   = empty( $_POST['buy'] ) ? 0 : 1;
		$o['pages'] = isset( $_POST['pages'] ) ? max( 5, min( 100, (int) $_POST['pages'] ) ) : 25;
		if ( isset( $_POST['hosts'] ) ) {
			$h          = preg_split( '/[\s,]+/', strtolower( sanitize_textarea_field( wp_unslash( $_POST['hosts'] ) ) ) );
			$h          = array_filter( $h, function ( $x ) {
				return (bool) preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $x );
			} );
			$o['hosts'] = implode( "\n", array_unique( $h ) );
		}
		update_option( UPKEEP_SC_OPT, $o, false );
		wp_safe_redirect( admin_url( 'tools.php?page=upkeepcheck-site-checks&saved=1' ) );
		exit;
	}
);

/**
 * Names of the checks, and what to do about each.
 *
 * @return array id => array( title, how ).
 */
function upkeep_sc_names() {
	return array(
		'noindex'   => array( __( 'Pages telling search engines to stay away', 'upkeepcheck-site-checks' ), __( 'Look for a noindex setting in your SEO plugin or the page\'s own settings.', 'upkeepcheck-site-checks' ) ),
		'status'    => array( __( 'Pages that do not answer 200', 'upkeepcheck-site-checks' ), __( 'Open the page. A cache, firewall or redirect may be in the way.', 'upkeepcheck-site-checks' ) ),
		'h1'        => array( __( 'Missing or double H1', 'upkeepcheck-site-checks' ), __( 'Each page needs one H1, normally the page title.', 'upkeepcheck-site-checks' ) ),
		'canonical' => array( __( 'Canonical missing or pointing elsewhere', 'upkeepcheck-site-checks' ), __( 'The canonical should be the page\'s own address unless you meant otherwise.', 'upkeepcheck-site-checks' ) ),
		'title'     => array( __( 'Title length', 'upkeepcheck-site-checks' ), __( 'Aim for 15 to 60 characters.', 'upkeepcheck-site-checks' ) ),
		'desc'      => array( __( 'Meta description', 'upkeepcheck-site-checks' ), __( 'Aim for 70 to 160 characters. Your SEO plugin has a box for it.', 'upkeepcheck-site-checks' ) ),
		'year'      => array( __( 'Old years in titles', 'upkeepcheck-site-checks' ), __( 'Update the year and what is under it, or drop the year.', 'upkeepcheck-site-checks' ) ),
		'buy'       => array( __( 'Broken buy links', 'upkeepcheck-site-checks' ), __( 'Replace the link with the product\'s current page, or remove it.', 'upkeepcheck-site-checks' ) ),
	);
}

/**
 * The launch checklist's names.
 *
 * @return array id => title.
 */
function upkeep_sc_site_names() {
	return array(
		'public'      => __( 'Search engines are allowed in', 'upkeepcheck-site-checks' ),
		'home'        => __( 'The home page loads', 'upkeepcheck-site-checks' ),
		'https'       => __( 'Site address uses https', 'upkeepcheck-site-checks' ),
		'permalinks'  => __( 'Page addresses use words', 'upkeepcheck-site-checks' ),
		'sitemap'     => __( 'A sitemap answers', 'upkeepcheck-site-checks' ),
		'robots'      => __( 'robots.txt lets crawlers in', 'upkeepcheck-site-checks' ),
		'tagline'     => __( 'Tagline is set', 'upkeepcheck-site-checks' ),
		'icon'        => __( 'Site icon is set', 'upkeepcheck-site-checks' ),
		'privacy'     => __( 'Privacy policy page', 'upkeepcheck-site-checks' ),
		'sample'      => __( 'Sample post and page removed', 'upkeepcheck-site-checks' ),
		'analytics'   => __( 'Analytics is on the page', 'upkeepcheck-site-checks' ),
		'adsense'     => __( 'AdSense code is on the page', 'upkeepcheck-site-checks' ),
		'adstxt'      => __( 'ads.txt matches AdSense', 'upkeepcheck-site-checks' ),
	);
}

/**
 * The screen.
 */
function upkeep_sc_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$o  = upkeep_sc_opts();
	$s  = upkeep_sc_state();
	$nm = upkeep_sc_names();
	// A stalled run counts as stopped, so the screen does not show Running forever and a new run can start.
	$stalled = upkeep_sc_stalled( $s );
	if ( $stalled ) {
		$s['running'] = 0;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only notices.
	$flag = array(
		'saved'   => isset( $_GET['saved'] ),
		'started' => isset( $_GET['started'] ),
		'busy'    => isset( $_GET['busy'] ),
	);
	// phpcs:enable
	$by = array();
	foreach ( $s['issues'] as $i ) {
		$by[ $i['c'] ][] = $i;
	}
	?>
	<div class="wrap upkeep-sc">
		<h1><?php esc_html_e( 'Site Checks', 'upkeepcheck-site-checks' ); ?></h1>
		<p><?php esc_html_e( 'Reads your own pages from your site\'s server, the way a search engine sees them, and lists what is wrong. Nothing is changed on your site unless you switch on a cleanup below.', 'upkeepcheck-site-checks' ); ?></p>
		<?php if ( $flag['saved'] ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'upkeepcheck-site-checks' ); ?></p></div>
		<?php endif; ?>
		<?php if ( $flag['started'] ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The check has started. It reads a few pages every ten seconds. Reload this screen in a minute.', 'upkeepcheck-site-checks' ); ?></p></div>
		<?php endif; ?>
		<?php if ( $flag['busy'] ) : ?>
			<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'A check is already running.', 'upkeepcheck-site-checks' ); ?></p></div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="upkeep_sc_run">
			<?php wp_nonce_field( 'upkeep_sc_run' ); ?>
			<p>
				<?php submit_button( __( 'Check my site now', 'upkeepcheck-site-checks' ), 'primary', 'submit', false ); ?>
				<span style="margin-left:12px">
					<?php
					if ( $stalled ) {
						esc_html_e( 'The background check stopped. WP-Cron may not be running on this site.', 'upkeepcheck-site-checks' );
					} elseif ( $s['running'] ) {
						/* translators: %d: pages read so far. */
						printf( esc_html__( 'Running: %d pages read so far.', 'upkeepcheck-site-checks' ), (int) $s['pages'] );
					} elseif ( $s['done'] ) {
						/* translators: 1: date and time, 2: pages read, 3: buy links checked. */
						printf( esc_html__( 'Last check %1$s: %2$d pages and %3$d buy links.', 'upkeepcheck-site-checks' ), esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $s['done'] ) ), (int) $s['pages'], (int) $s['nlinks'] );
					} else {
						esc_html_e( 'Not checked yet.', 'upkeepcheck-site-checks' );
					}
					?>
				</span>
			</p>
		</form>

		<h2><?php esc_html_e( 'Pages', 'upkeepcheck-site-checks' ); ?></h2>
		<?php if ( ! $s['done'] && ! $s['running'] ) : ?>
			<p><?php esc_html_e( 'Press Check my site now. It reads your home page and your newest pages and posts.', 'upkeepcheck-site-checks' ); ?></p>
		<?php elseif ( ! $by ) : ?>
			<p><?php echo $s['running'] ? esc_html__( 'Nothing found so far.', 'upkeepcheck-site-checks' ) : esc_html__( 'Nothing found. Every page it read passed.', 'upkeepcheck-site-checks' ); ?></p>
		<?php else : ?>
			<?php foreach ( $nm as $id => $n ) : ?>
				<?php
				if ( empty( $by[ $id ] ) ) {
					continue;
				}
				?>
				<details class="upkeep-sc-grp" style="margin:0 0 8px;max-width:900px;background:#fff;border:1px solid #c3c4c7;padding:8px 12px">
					<summary style="cursor:pointer;font-weight:600">
						<?php
						/* translators: 1: name of the check, 2: number of findings. */
						printf( esc_html__( '%1$s (%2$s)', 'upkeepcheck-site-checks' ), esc_html( $n[0] ), esc_html( number_format_i18n( count( $by[ $id ] ) ) ) );
						?>
					</summary>
					<p class="description"><?php echo esc_html( $n[1] ); ?></p>
					<table class="widefat striped">
						<tbody>
						<?php foreach ( $by[ $id ] as $f ) : ?>
							<?php
							$pid  = url_to_postid( $f['u'] );
							$edit = $pid ? get_edit_post_link( $pid, 'raw' ) : '';
							?>
							<tr>
								<td style="word-break:break-all;width:38%"><a href="<?php echo esc_url( $f['u'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $f['u'] ); ?></a><?php if ( $edit ) : ?> <a href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit', 'upkeepcheck-site-checks' ); ?></a><?php endif; ?></td>
								<td style="word-break:break-word"><?php echo esc_html( $f['m'] ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</details>
			<?php endforeach; ?>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Launch checklist', 'upkeepcheck-site-checks' ); ?></h2>
		<?php if ( $s['site'] ) : ?>
			<?php $sn = upkeep_sc_site_names(); ?>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
				<?php foreach ( $sn as $id => $title ) : ?>
					<?php
					if ( ! isset( $s['site'][ $id ] ) ) {
						continue;
					}
					$r = $s['site'][ $id ];
					if ( true === $r[0] ) {
						$mark = __( 'Good', 'upkeepcheck-site-checks' );
						$col  = '#116329';
					} elseif ( false === $r[0] ) {
						$mark = __( 'Fix', 'upkeepcheck-site-checks' );
						$col  = '#b32d2e';
					} else {
						$mark = __( 'Skip', 'upkeepcheck-site-checks' );
						$col  = '#50575e';
					}
					?>
					<tr>
						<td style="width:80px;font-weight:600;color:<?php echo esc_attr( $col ); ?>"><?php echo esc_html( $mark ); ?></td>
						<td style="width:32%"><?php echo esc_html( $title ); ?></td>
						<td><?php echo esc_html( $r[1] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p><?php esc_html_e( 'Filled in the first time you check your site.', 'upkeepcheck-site-checks' ); ?></p>
		<?php endif; ?>

		<div class="upkeep-pitch" style="max-width:900px;margin:20px 0 24px;padding:14px 20px 16px;background:#f0f6fc;border:1px solid #72aee6;border-left:4px solid #2271b1">
			<h2 style="margin-top:0"><?php esc_html_e( 'Checks that need an outside server', 'upkeepcheck-site-checks' ); ?></h2>
			<p><?php esc_html_e( 'A site cannot watch itself go down, and a domain or certificate runs out on the registrar\'s side. These are done by Upkeep Check, a separate free account.', 'upkeepcheck-site-checks' ); ?></p>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
					<tr><td style="width:32%"><?php esc_html_e( 'Down alerts and uptime', 'upkeepcheck-site-checks' ); ?></td><td><?php esc_html_e( 'Your site is pinged from outside and you get an email when it stops answering.', 'upkeepcheck-site-checks' ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Domain and certificate expiry', 'upkeepcheck-site-checks' ); ?></td><td><?php esc_html_e( 'A warning before either runs out.', 'upkeepcheck-site-checks' ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Ranking drops and title results', 'upkeepcheck-site-checks' ); ?></td><td><?php esc_html_e( 'Uses your Google Search Console numbers to show pages that lost clicks and whether a new title helped.', 'upkeepcheck-site-checks' ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Form monitor', 'upkeepcheck-site-checks' ); ?></td><td><?php esc_html_e( 'Sends a test entry through your form and tells you when it stops arriving.', 'upkeepcheck-site-checks' ); ?></td></tr>
				</tbody>
			</table>
			<p style="margin:12px 0 0">
				<a class="button button-primary" href="<?php echo esc_url( 'https://upkeepcheck.com/app/start?src=plugin-upkeep-site-checks' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Start free on Upkeep Check', 'upkeepcheck-site-checks' ); ?></a>
				<a class="button" href="<?php echo esc_url( 'https://upkeepcheck.com/help/connect-wordpress/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'How connecting works', 'upkeepcheck-site-checks' ); ?></a>
			</p>
			<p class="description" style="margin-top:10px"><?php esc_html_e( 'Nothing is sent to Upkeep Check unless you connect. The only requests this plugin makes are to your own site and, for buy links, to the shop addresses already on your pages.', 'upkeepcheck-site-checks' ); ?></p>
		</div>

		<?php upkeep_sc_clean_section(); ?>

		<h2><?php esc_html_e( 'Settings', 'upkeepcheck-site-checks' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="upkeep_sc_save">
			<?php wp_nonce_field( 'upkeep_sc_save' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Check every day', 'upkeepcheck-site-checks' ); ?></th>
					<td><label><input name="daily" type="checkbox" value="1" <?php checked( 1, (int) $o['daily'] ); ?>> <?php esc_html_e( 'Run the check once a day in the background', 'upkeepcheck-site-checks' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="usc-pages"><?php esc_html_e( 'Pages to read', 'upkeepcheck-site-checks' ); ?></label></th>
					<td><input id="usc-pages" name="pages" type="number" min="5" max="100" value="<?php echo esc_attr( (int) $o['pages'] ); ?>" class="small-text">
					<p class="description"><?php esc_html_e( 'Your home page plus this many of your newest pages and posts, 5 to 100.', 'upkeepcheck-site-checks' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Buy links', 'upkeepcheck-site-checks' ); ?></th>
					<td><label><input name="buy" type="checkbox" value="1" <?php checked( 1, (int) $o['buy'] ); ?>> <?php esc_html_e( 'Check that buy links still lead to a product page', 'upkeepcheck-site-checks' ); ?></label>
					<p class="description"><?php esc_html_e( 'Only a missing page (404 or 410) or an address that does not answer counts as broken. Shops that refuse robots are not reported. Links marked rel="sponsored" are always checked.', 'upkeepcheck-site-checks' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="usc-hosts"><?php esc_html_e( 'Shop sites', 'upkeepcheck-site-checks' ); ?></label></th>
					<td><textarea id="usc-hosts" name="hosts" rows="6" class="large-text code"><?php echo esc_textarea( $o['hosts'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One site per line. Links to these sites count as buy links.', 'upkeepcheck-site-checks' ); ?></p></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'upkeepcheck-site-checks' ) ); ?>
		</form>

	</div>
	<?php
}
