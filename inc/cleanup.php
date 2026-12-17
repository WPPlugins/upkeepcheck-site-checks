<?php
/**
 * Clean these up automatically as pages are served (opt in, every kind off by default).
 *
 * Fixes small faults in the finished page HTML on its way to the visitor. Nothing stored is changed:
 * turn a kind off and pages show exactly as saved again. A log keeps what changed on the last 20 pages.
 *
 * @package UpkeepSiteChecks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'UPKEEP_SC_CLEAN_LOG', 'upkeep_sc_clean_log' );

/**
 * The kinds of cleanup, with a name and what each does.
 *
 * @return array id => array( name, what ).
 */
function upkeep_sc_clean_kinds() {
	return array(
		'img'   => array( __( 'The same picture twice', 'upkeepcheck-site-checks' ), __( 'Inside the main content, a picture 120 pixels or wider that already showed higher up is taken out (with a figure that held only it). Logos, icons and small marks are left alone.', 'upkeepcheck-site-checks' ) ),
		'words' => array( __( 'Doubled words', 'upkeepcheck-site-checks' ), __( 'A word written twice in a row in the page text, like "the the", is written once. "had had" and "that that" are left alone, and so are two capitalised words like "Walla Walla".', 'upkeepcheck-site-checks' ) ),
		'links' => array( __( 'Broken buy link addresses', 'upkeepcheck-site-checks' ), __( 'A link address escaped twice, like "&&tag=" or "&amp;#038;tag=", is put back the way the shop expects, so the sale still counts.', 'upkeepcheck-site-checks' ) ),
		'text'  => array( __( 'Leftover code in text', 'upkeepcheck-site-checks' ), __( 'CDATA wrappers and apostrophes escaped twice that show up as text, often from imported names.', 'upkeepcheck-site-checks' ) ),
		'na'    => array( __( '"n/a" filler', 'upkeepcheck-site-checks' ), __( '"size n/a," is taken out of a line, and a cell holding only "n/a" says "Not listed".', 'upkeepcheck-site-checks' ) ),
		'robots' => array( __( 'Sitemap line in robots.txt', 'upkeepcheck-site-checks' ), __( 'When robots.txt names no sitemap and WordPress makes one, its address is added.', 'upkeepcheck-site-checks' ) ),
	);
}

/**
 * Which kinds are on.
 *
 * @return string[]
 */
function upkeep_sc_clean_on() {
	$o = upkeep_sc_opts();
	$c = isset( $o['clean'] ) && is_array( $o['clean'] ) ? $o['clean'] : array();
	return array_values( array_intersect( array_keys( upkeep_sc_clean_kinds() ), $c ) );
}

/**
 * Clean one finished page.
 *
 * @param string   $h     The page HTML.
 * @param string[] $kinds Kinds to run.
 * @param array    $did   Filled with kind => number of changes.
 * @return string
 */
function upkeep_sc_clean_html( $h, $kinds, &$did = array() ) {
	$did = array();
	if ( ! is_string( $h ) || '' === $h || false === stripos( $h, '<html' ) || ! $kinds ) {
		return $h;
	}
	$on    = array_flip( $kinds );
	$count = function ( $k, $n ) use ( &$did ) {
		if ( $n > 0 ) {
			$did[ $k ] = ( isset( $did[ $k ] ) ? $did[ $k ] : 0 ) + $n;
		}
	};

	if ( isset( $on['text'] ) ) {
		$n = 0;
		$h = str_replace( array( '&lt;![CDATA[', ']]&gt;' ), '', $h, $n );
		$count( 'text', $n );
		$h = str_replace( array( '&amp;amp;apos;', '&amp;apos;' ), '&#39;', $h, $n );
		$count( 'text', $n );
	}

	if ( isset( $on['links'] ) ) {
		$n = 0;
		$h = preg_replace_callback(
			'/\bhref=(["\'])(https?:\/\/[^"\']+)\1/i',
			function ( $m ) use ( &$n ) {
				$u = $m[2];
				if ( false === strpos( $u, '&amp;#038;' ) && false === strpos( $u, '&&' ) && false === strpos( $u, '&amp;&amp;' ) ) {
					return $m[0];
				}
				// "&#038;" is how WordPress writes every & in a link, so only a double escaped "&amp;#038;" is repaired.
				$u = str_replace( array( '&amp;#038;', '&amp;&amp;', '&&' ), array( '&amp;', '&amp;', '&' ), $u );
				$u = preg_replace( '/\?(?:&amp;|&)/', '?', $u );
				++$n;
				return 'href=' . $m[1] . $u . $m[1];
			},
			$h
		);
		$count( 'links', $n );
	}

	if ( isset( $on['na'] ) ) {
		$a = 0;
		$b = 0;
		$h = preg_replace( '/\bsize n\/a,\s*/i', '', $h, -1, $a );
		$h = preg_replace( '/>(\s*)n\/a(\s*)</i', '>$1' . esc_html__( 'Not listed', 'upkeepcheck-site-checks' ) . '$2<', $h, -1, $b );
		$count( 'na', $a + $b );
	}

	// Main content: the body inside <main>, or between the header and footer when there is no <main>.
	$found = preg_match( '/<main\b[\s\S]*<\/main>/i', $h, $mm, PREG_OFFSET_CAPTURE ) || preg_match( '/<\/header>[\s\S]*<footer\b/i', $h, $mm, PREG_OFFSET_CAPTURE );
	if ( $found && ( isset( $on['img'] ) || isset( $on['words'] ) ) ) {
		$main = $mm[0][0];
		$new  = $main;
		if ( isset( $on['words'] ) ) {
			$n   = 0;
			$new = preg_replace_callback(
				'/<(script|style|textarea|pre|code)\b[\s\S]*?<\/\1>|>([^<]+)</i',
				function ( $m ) use ( &$n ) {
					if ( ! isset( $m[2] ) || '' === $m[2] ) {
						return $m[0];
					}
					$t = preg_replace_callback(
						'/\b([A-Za-z]{3,})(\s+)\1\b/i',
						function ( $w ) use ( &$n ) {
							// Two capitalised words are a name or title, like "Walla Walla", and stay as written.
							if ( ctype_upper( $w[1][0] ) && ctype_upper( substr( $w[0], -strlen( $w[1] ), 1 ) ) ) {
								return $w[0];
							}
							if ( preg_match( '/^(had|that|bye|very|blah|cha|knock|tut|now|well|bang|boom|ding|bla|so)$/i', $w[1] ) ) {
								return $w[0];
							}
							++$n;
							return $w[1];
						},
						$m[2]
					);
					return '>' . $t . '<';
				},
				$new
			);
			$count( 'words', $n );
		}
		if ( isset( $on['img'] ) ) {
			$n    = 0;
			$seen = array();
			$key  = function ( $tag ) {
				if ( ! preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $tag, $s ) || 0 === strpos( $s[1], 'data:' ) ) {
					return '';
				}
				$p = strtok( $s[1], '?' );
				return preg_replace( '/-\d{2,4}x\d{2,4}(?=\.[a-z]{3,4}$)/i', '', $p );
			};
			$new  = preg_replace_callback(
				'/<figure\b[^>]*>\s*(?:<a\b[^>]*>\s*)?(<img\b[^>]*>)\s*(?:<\/a>\s*)?(?:<figcaption\b[\s\S]*?<\/figcaption>\s*)?<\/figure>|<img\b[^>]*>/i',
				function ( $m ) use ( &$seen, &$n, $key ) {
					$tag = isset( $m[1] ) && '' !== $m[1] ? $m[1] : $m[0];
					$k   = $key( $tag );
					if ( '' === $k || preg_match( '/(pixel|spacer|1x1|blank|logo|icon|avatar|gravatar|emoji)/i', $k ) ) {
						return $m[0];
					}
					if ( preg_match( '/\bwidth=["\']?(\d+)/i', $tag, $w ) && (int) $w[1] < 120 ) {
						return $m[0];
					}
					if ( isset( $seen[ $k ] ) ) {
						++$n;
						return '';
					}
					$seen[ $k ] = 1;
					return $m[0];
				},
				$new
			);
			$count( 'img', $n );
		}
		if ( is_string( $new ) && $new !== $main ) {
			$h = substr_replace( $h, $new, $mm[0][1], strlen( $main ) );
		}
	}
	return $h;
}

/**
 * Keep a line in the log for a page that changed. One write per page a day and one write a minute at most, newest 20 kept.
 *
 * @param string $url Page address.
 * @param array  $did kind => changes.
 */
function upkeep_sc_clean_note( $url, $did ) {
	if ( ! $did ) {
		return;
	}
	$log = get_option( UPKEEP_SC_CLEAN_LOG, array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	// At most one write a minute, however busy the site is.
	if ( get_transient( 'upkeep_sc_clean_wrote' ) ) {
		return;
	}
	$sig = md5( $url . wp_json_encode( $did ) );
	foreach ( $log as $row ) {
		if ( isset( $row['s'] ) && $row['s'] === $sig && time() - (int) $row['t'] < DAY_IN_SECONDS ) {
			return;
		}
	}
	$log = array_values(
		array_filter(
			$log,
			function ( $row ) use ( $url ) {
				return isset( $row['u'] ) && $row['u'] !== $url;
			}
		)
	);
	array_unshift(
		$log,
		array(
			'u' => esc_url_raw( $url ),
			't' => time(),
			'd' => $did,
			's' => $sig,
		)
	);
	set_transient( 'upkeep_sc_clean_wrote', 1, MINUTE_IN_SECONDS );
	update_option( UPKEEP_SC_CLEAN_LOG, array_slice( $log, 0, 20 ), false );
}

add_action(
	'template_redirect',
	function () {
		if ( is_admin() || wp_doing_ajax() || is_feed() || is_robots() || is_trackback() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$kinds = array_diff( upkeep_sc_clean_on(), array( 'robots' ) );
		if ( ! $kinds ) {
			return;
		}
		$url = home_url( isset( $_SERVER['REQUEST_URI'] ) ? strtok( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '?' ) : '/' );
		// WordPress 6.9's template enhancement output buffer: WordPress opens and closes the buffer, this only filters the finished page.
		add_filter(
			'wp_template_enhancement_output_buffer',
			function ( $h ) use ( $kinds, $url ) {
				$did = array();
				$out = upkeep_sc_clean_html( $h, $kinds, $did );
				if ( $did ) {
					upkeep_sc_clean_note( $url, $did );
				}
				return $out;
			},
			20
		);
	},
		10
);

add_filter(
	'robots_txt',
	function ( $out, $public ) {
		if ( ! in_array( 'robots', upkeep_sc_clean_on(), true ) || ! $public || false !== stripos( (string) $out, 'sitemap:' ) || ! function_exists( 'wp_sitemaps_get_server' ) || ! wp_sitemaps_get_server()->sitemaps_enabled() ) {
			return $out;
		}
		return rtrim( (string) $out ) . "\n\nSitemap: " . esc_url_raw( wp_sitemaps_get_server()->index->get_index_url() ) . "\n";
	},
	999,
	2
);

/**
 * The settings and log section on the Site Checks screen.
 */
function upkeep_sc_clean_section() {
	$on  = upkeep_sc_clean_on();
	$log = get_option( UPKEEP_SC_CLEAN_LOG, array() );
	$nm  = upkeep_sc_clean_kinds();
	?>
	<h2 id="clean"><?php esc_html_e( 'Clean these up automatically', 'upkeepcheck-site-checks' ); ?></h2>
	<p style="max-width:900px"><?php esc_html_e( 'Fixes these as pages are served, so visitors and search engines see the clean version. Your saved pages are not changed: switch a kind off and pages show exactly as stored again. Each kind is off until you switch it on.', 'upkeepcheck-site-checks' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="upkeep_sc_clean">
		<?php wp_nonce_field( 'upkeep_sc_clean' ); ?>
		<table class="form-table" role="presentation">
			<?php foreach ( $nm as $id => $n ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $n[0] ); ?></th>
					<td><label><input name="clean[]" type="checkbox" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $on, true ) ); ?>> <?php esc_html_e( 'Clean this up', 'upkeepcheck-site-checks' ); ?></label>
					<p class="description"><?php echo esc_html( $n[1] ); ?></p></td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php submit_button( __( 'Save cleanup', 'upkeepcheck-site-checks' ) ); ?>
	</form>
	<h3><?php esc_html_e( 'What it changed', 'upkeepcheck-site-checks' ); ?></h3>
	<?php if ( ! $log ) : ?>
		<p><?php echo $on ? esc_html__( 'Nothing yet. Pages show here once a visit gets a cleaned copy.', 'upkeepcheck-site-checks' ) : esc_html__( 'Switch a kind on above and the last 20 pages it changed show here.', 'upkeepcheck-site-checks' ); ?></p>
	<?php else : ?>
		<table class="widefat striped" style="max-width:900px">
			<thead><tr><th><?php esc_html_e( 'Page', 'upkeepcheck-site-checks' ); ?></th><th><?php esc_html_e( 'Changed', 'upkeepcheck-site-checks' ); ?></th><th><?php esc_html_e( 'When', 'upkeepcheck-site-checks' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $log as $row ) : ?>
				<?php
				$parts = array();
				foreach ( (array) $row['d'] as $k => $c ) {
					$parts[] = ( isset( $nm[ $k ] ) ? $nm[ $k ][0] : $k ) . ' ' . (int) $c;
				}
				?>
				<tr>
					<td style="word-break:break-all;width:46%"><a href="<?php echo esc_url( $row['u'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row['u'] ); ?></a></td>
					<td><?php echo esc_html( implode( ', ', $parts ) ); ?></td>
					<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $row['t'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
	<?php
}

add_action(
	'admin_post_upkeep_sc_clean',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change this.', 'upkeepcheck-site-checks' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'upkeep_sc_clean' );
		$o          = upkeep_sc_opts();
		$in         = isset( $_POST['clean'] ) && is_array( $_POST['clean'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['clean'] ) ) : array();
		$o['clean'] = array_values( array_intersect( array_keys( upkeep_sc_clean_kinds() ), $in ) );
		update_option( UPKEEP_SC_OPT, $o, false );
		if ( ! $o['clean'] ) {
			delete_option( UPKEEP_SC_CLEAN_LOG );
		}
		wp_safe_redirect( admin_url( 'tools.php?page=upkeepcheck-site-checks&saved=1#clean' ) );
		exit;
	}
);
