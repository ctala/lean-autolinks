<?php
/**
 * Plugin Name: Lean Auto-Links
 * Plugin URI:  https://github.com/ctala/lean-autolinks
 * Description: Lightweight, configurable auto-linking engine. Custom keywords, affiliate links, glossary terms — all managed from one place. REST API included.
 * Version:     1.2.0
 * Author:      Cristian Tala
 * Author URI:  https://cristiantala.com
 * License:     GPL-2.0-or-later
 * Text Domain: lean-autolinks
 *
 * Features:
 * - Custom keyword → URL mapping with per-keyword "sponsored" and "dofollow" flags
 * - Configurable: skip headings, skip titles, skip images alt, etc.
 * - REST API for programmatic keyword management (CRUD)
 * - Bulk import via API (glossary terms, actors, affiliate links)
 * - Works on any post type (configurable)
 * - Longer terms matched first (no partial match bugs)
 * - Zero extra DB tables — uses wp_options only
 * - ~15KB, zero dependencies
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LAL_VERSION', '1.2.0' );
define( 'LAL_PLUGIN_FILE', __FILE__ );
define( 'LAL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/* =====================================================================
 * 1. Default Settings
 * ===================================================================== */

function lal_get_defaults() {
	return array(
		'enabled'            => true,
		'max_per_post'       => 10,
		'max_per_keyword'    => 1,
		'min_term_length'    => 3,
		'cache_hours'        => 24,
		'post_types'         => null, // null = auto-detect all public post types
		'external_new_tab'         => true,
		'default_nofollow_external' => true, // External links are nofollow by default; per-keyword "dofollow" overrides
		'skip_headings'      => true,
		'skip_captions'      => true,
		'skip_blockquotes'   => false,
		'skip_title'         => true,
		'case_sensitive'     => false,
		'link_class'         => 'lal-autolink',
	);
}

/**
 * Get active post types (auto-detect if not explicitly configured).
 */
function lal_get_active_post_types() {
	$settings = lal_get_settings();
	if ( ! empty( $settings['post_types'] ) && is_array( $settings['post_types'] ) ) {
		return $settings['post_types'];
	}
	// Auto: all public post types except attachment.
	$types = get_post_types( array( 'public' => true ), 'names' );
	unset( $types['attachment'] );
	return array_values( $types );
}

function lal_get_settings() {
	$saved = get_option( 'lal_settings', array() );
	return wp_parse_args( $saved, lal_get_defaults() );
}

/* =====================================================================
 * 2. Keyword Storage & Retrieval
 * ===================================================================== */

/**
 * Get all keywords sorted by length DESC.
 *
 * Each keyword: [
 *   'term'      => string,
 *   'url'       => string,
 *   'sponsored' => bool,
 *   'group'     => string (e.g. 'custom', 'glosario', 'actores', 'affiliate'),
 *   'active'    => bool,
 * ]
 */
function lal_get_keywords() {
	$settings  = lal_get_settings();
	$cache_key = 'lal_keywords_v1';
	$cached    = get_transient( $cache_key );

	if ( false !== $cached ) {
		return $cached;
	}

	$all = get_option( 'lal_keywords', array() );

	if ( ! is_array( $all ) ) {
		$all = array();
	}

	// Filter: only active, meets min length.
	$min_len = (int) $settings['min_term_length'];
	$terms   = array();
	$seen    = array();

	foreach ( $all as $entry ) {
		if ( empty( $entry['active'] ) && isset( $entry['active'] ) && false === $entry['active'] ) {
			continue;
		}

		$term = trim( $entry['term'] ?? '' );
		$url  = trim( $entry['url'] ?? '' );

		if ( '' === $term || '' === $url || mb_strlen( $term ) < $min_len ) {
			continue;
		}

		// Deduplicate (case-insensitive).
		$key = mb_strtolower( $term );
		if ( isset( $seen[ $key ] ) ) {
			continue;
		}
		$seen[ $key ] = true;

		$terms[] = array(
			'term'      => $term,
			'url'       => $url,
			'sponsored' => ! empty( $entry['sponsored'] ),
			'dofollow'  => ! empty( $entry['dofollow'] ),
			'group'     => sanitize_key( $entry['group'] ?? 'custom' ),
			'active'    => true,
		);
	}

	// Sort by term length DESC.
	usort( $terms, function ( $a, $b ) {
		return mb_strlen( $b['term'] ) - mb_strlen( $a['term'] );
	} );

	set_transient( $cache_key, $terms, max( 1, (int) $settings['cache_hours'] ) * HOUR_IN_SECONDS );

	return $terms;
}

function lal_bust_cache() {
	delete_transient( 'lal_keywords_v1' );
}

add_action( 'update_option_lal_keywords', 'lal_bust_cache' );
add_action( 'update_option_lal_settings', 'lal_bust_cache' );

/* =====================================================================
 * 3. Content Filter (the linking engine)
 * ===================================================================== */

add_filter( 'the_content', 'lal_filter_content', 999 );

function lal_filter_content( $content ) {
	$settings = lal_get_settings();

	if ( empty( $settings['enabled'] ) ) {
		return $content;
	}

	if ( ! is_singular() ) {
		return $content;
	}

	if ( ! in_array( get_post_type(), lal_get_active_post_types(), true ) ) {
		return $content;
	}

	if ( is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $content;
	}

	$terms = lal_get_keywords();
	if ( empty( $terms ) ) {
		return $content;
	}

	$max_per_post    = (int) $settings['max_per_post'];
	$max_per_keyword = (int) $settings['max_per_keyword'];
	$case_flag       = empty( $settings['case_sensitive'] ) ? 'iu' : 'u';
	$site_host       = wp_parse_url( home_url(), PHP_URL_HOST );
	$post_title      = get_the_title();

	// Build protected patterns based on settings.
	$tokens = lal_tokenize( $content, $settings );

	$links_added = 0;
	$linked_urls = array();

	foreach ( $terms as $entry ) {
		if ( $links_added >= $max_per_post ) {
			break;
		}

		$url_count = $linked_urls[ $entry['url'] ] ?? 0;
		if ( $url_count >= $max_per_keyword ) {
			continue;
		}

		// Skip if term matches post title (optional).
		if ( ! empty( $settings['skip_title'] ) ) {
			if ( mb_strtolower( $entry['term'] ) === mb_strtolower( $post_title ) ) {
				continue;
			}
		}

		$term    = $entry['term'];
		$escaped = preg_quote( $term, '/' );

		// Word boundary (Unicode-safe) with optional plural suffixes.
		$plural  = '(?:e?s|ing)?';
		$pattern = '/(?<![a-zA-ZáéíóúñüÁÉÍÓÚÑÜ\w])(' . $escaped . $plural . ')(?![a-zA-ZáéíóúñüÁÉÍÓÚÑÜ\w])/' . $case_flag;

		// Build link HTML.
		$url_host    = wp_parse_url( $entry['url'], PHP_URL_HOST );
		$is_external = ( $url_host && $url_host !== $site_host );

		$attrs = 'href="' . esc_url( $entry['url'] ) . '"';

		if ( ! empty( $settings['link_class'] ) ) {
			$attrs .= ' class="' . esc_attr( $settings['link_class'] ) . '"';
		}

		$rel_parts = array();
		if ( $is_external && ! empty( $settings['external_new_tab'] ) ) {
			$attrs .= ' target="_blank"';
			$rel_parts[] = 'noopener';
		}
		if ( ! empty( $entry['sponsored'] ) ) {
			$rel_parts[] = 'sponsored';
		}
		// Nofollow logic: global default for external, per-keyword dofollow overrides
		if ( $is_external && ! empty( $settings['default_nofollow_external'] ) && empty( $entry['dofollow'] ) ) {
			$rel_parts[] = 'nofollow';
		}
		if ( ! empty( $rel_parts ) ) {
			$attrs .= ' rel="' . implode( ' ', array_unique( $rel_parts ) ) . '"';
		}

		$replaced      = false;
		$keyword_count = 0;

		for ( $i = 0; $i < count( $tokens ); $i++ ) {
			if ( $keyword_count >= $max_per_keyword ) {
				break;
			}

			if ( 'text' !== $tokens[ $i ]['type'] ) {
				continue;
			}

			if ( preg_match( $pattern, $tokens[ $i ]['content'] ) ) {
				$link = '<a ' . $attrs . '>$1</a>';
				$tokens[ $i ]['content'] = preg_replace( $pattern, $link, $tokens[ $i ]['content'], 1, $count );

				if ( $count > 0 ) {
					$keyword_count++;
					$replaced = true;
				}
			}
		}

		if ( $replaced ) {
			$links_added += $keyword_count;
			$linked_urls[ $entry['url'] ] = $url_count + $keyword_count;
		}
	}

	$output = '';
	foreach ( $tokens as $token ) {
		$output .= $token['content'];
	}

	return $output;
}

/**
 * Tokenize HTML into text vs protected segments.
 * Protected zones are configurable via settings.
 */
function lal_tokenize( $content, $settings ) {
	$protected = array(
		'<a\b[^>]*>.*?</a>',          // Existing links (always protected)
		'<code\b[^>]*>.*?</code>',
		'<pre\b[^>]*>.*?</pre>',
		'<script\b[^>]*>.*?</script>',
		'<style\b[^>]*>.*?</style>',
	);

	if ( ! empty( $settings['skip_headings'] ) ) {
		$protected[] = '<h[1-6]\b[^>]*>.*?</h[1-6]>';
	}

	if ( ! empty( $settings['skip_captions'] ) ) {
		$protected[] = '<figcaption\b[^>]*>.*?</figcaption>';
	}

	if ( ! empty( $settings['skip_blockquotes'] ) ) {
		$protected[] = '<blockquote\b[^>]*>.*?</blockquote>';
	}

	// Always protect HTML comments and standalone tags.
	$protected[] = '<!--.*?-->';
	$protected[] = '<[^>]+>';

	$pattern = '#(' . implode( '|', $protected ) . ')#si';
	$parts   = preg_split( $pattern, $content, -1, PREG_SPLIT_DELIM_CAPTURE );
	$tokens  = array();

	foreach ( $parts as $part ) {
		if ( '' === $part ) {
			continue;
		}
		$is_protected = preg_match( '/^(?:<[^>]*>|<!--)/i', $part );
		$tokens[]     = array(
			'type'    => $is_protected ? 'protected' : 'text',
			'content' => $part,
		);
	}

	return $tokens;
}

/* =====================================================================
 * 4. Admin Settings Page
 * ===================================================================== */

add_action( 'admin_menu', 'lal_admin_menu' );

function lal_admin_menu() {
	add_options_page(
		'Lean Auto-Links',
		'Auto-Links',
		'manage_options',
		'lean-autolinks',
		'lal_admin_page'
	);
}

add_action( 'admin_init', 'lal_register_admin_settings' );

function lal_register_admin_settings() {
	register_setting( 'lal_settings_group', 'lal_settings', array(
		'type'              => 'array',
		'sanitize_callback' => 'lal_sanitize_settings',
	) );

	register_setting( 'lal_keywords_group', 'lal_keywords', array(
		'type'              => 'array',
		'sanitize_callback' => 'lal_sanitize_keywords_input',
	) );
}

function lal_sanitize_settings( $input ) {
	$defaults = lal_get_defaults();
	$clean    = array();

	$clean['enabled']          = ! empty( $input['enabled'] );
	$clean['max_per_post']     = max( 1, (int) ( $input['max_per_post'] ?? $defaults['max_per_post'] ) );
	$clean['max_per_keyword']  = max( 1, (int) ( $input['max_per_keyword'] ?? $defaults['max_per_keyword'] ) );
	$clean['min_term_length']  = max( 1, (int) ( $input['min_term_length'] ?? $defaults['min_term_length'] ) );
	$clean['cache_hours']      = max( 0, (int) ( $input['cache_hours'] ?? $defaults['cache_hours'] ) );
	$clean['external_new_tab']          = ! empty( $input['external_new_tab'] );
	$clean['default_nofollow_external'] = ! empty( $input['default_nofollow_external'] );
	$clean['skip_headings']    = ! empty( $input['skip_headings'] );
	$clean['skip_captions']    = ! empty( $input['skip_captions'] );
	$clean['skip_blockquotes'] = ! empty( $input['skip_blockquotes'] );
	$clean['skip_title']       = ! empty( $input['skip_title'] );
	$clean['case_sensitive']   = ! empty( $input['case_sensitive'] );
	$clean['link_class']       = sanitize_html_class( $input['link_class'] ?? $defaults['link_class'] );

	// Post types — from checkbox array.
	$clean['post_types'] = array();
	if ( ! empty( $input['post_types'] ) && is_array( $input['post_types'] ) ) {
		$clean['post_types'] = array_map( 'sanitize_key', $input['post_types'] );
	}

	return $clean;
}

function lal_sanitize_keywords_input( $input ) {
	if ( ! is_array( $input ) ) {
		return array();
	}

	$clean = array();
	foreach ( $input as $item ) {
		$term = sanitize_text_field( $item['term'] ?? '' );
		$url  = esc_url_raw( $item['url'] ?? '' );
		if ( '' === $term || '' === $url ) {
			continue;
		}
		$clean[] = array(
			'term'      => $term,
			'url'       => $url,
			'sponsored' => ! empty( $item['sponsored'] ),
			'dofollow'  => ! empty( $item['dofollow'] ),
			'group'     => sanitize_key( $item['group'] ?? 'custom' ),
			'active'    => isset( $item['active'] ) ? ! empty( $item['active'] ) : true,
		);
	}

	return $clean;
}

function lal_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$settings = lal_get_settings();
	$keywords = get_option( 'lal_keywords', array() );
	$active_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'keywords';

	// Get available post types.
	$post_types = get_post_types( array( 'public' => true ), 'objects' );
	unset( $post_types['attachment'] );
	?>
	<div class="wrap">
		<h1>Lean Auto-Links <small style="color:#999;">v<?php echo esc_html( LAL_VERSION ); ?></small></h1>

		<nav class="nav-tab-wrapper">
			<a href="?page=lean-autolinks&tab=keywords" class="nav-tab <?php echo 'keywords' === $active_tab ? 'nav-tab-active' : ''; ?>">
				Keywords (<?php echo esc_html( count( $keywords ) ); ?>)
			</a>
			<a href="?page=lean-autolinks&tab=settings" class="nav-tab <?php echo 'settings' === $active_tab ? 'nav-tab-active' : ''; ?>">
				Settings
			</a>
			<a href="?page=lean-autolinks&tab=stats" class="nav-tab <?php echo 'stats' === $active_tab ? 'nav-tab-active' : ''; ?>">
				Stats
			</a>
		</nav>

		<div style="margin-top:1em;">
		<?php
		switch ( $active_tab ) {
			case 'settings':
				lal_render_settings_tab( $settings, $post_types );
				break;
			case 'stats':
				lal_render_stats_tab( $settings, $keywords );
				break;
			default:
				lal_render_keywords_tab( $keywords );
				break;
		}
		?>
		</div>
	</div>
	<?php
}

function lal_render_keywords_tab( $keywords ) {
	// Get unique groups for filter.
	$groups = array_unique( array_column( $keywords, 'group' ) );
	sort( $groups );
	?>
	<form method="post" action="options.php">
		<?php settings_fields( 'lal_keywords_group' ); ?>

		<p class="description">
			Keywords se auto-linkean en el contenido de tus posts.<br/>
			<strong>Sp</strong> = <code>rel="sponsored"</code> (affiliate links) &nbsp;|&nbsp;
			<strong>DF</strong> = dofollow (override del nofollow global para externos) &nbsp;|&nbsp;
			<strong>Group</strong> = organización (custom, glosario, actores, affiliate, etc.)
		</p>

		<?php if ( ! empty( $groups ) ) : ?>
		<p>
			<strong>Filtrar:</strong>
			<a href="#" class="lal-filter-group" data-group="all">Todos</a>
			<?php foreach ( $groups as $g ) : ?>
				| <a href="#" class="lal-filter-group" data-group="<?php echo esc_attr( $g ); ?>"><?php echo esc_html( $g ); ?></a>
			<?php endforeach; ?>
		</p>
		<?php endif; ?>

		<table class="widefat" id="lal-keywords-table" style="max-width:1200px;">
			<thead>
				<tr>
					<th style="width:4%;">On</th>
					<th style="width:22%;">Keyword</th>
					<th style="width:32%;">URL</th>
					<th style="width:11%;">Group</th>
					<th style="width:4%;" title="rel=sponsored">Sp</th>
					<th style="width:4%;" title="Override nofollow → dofollow">DF</th>
					<th style="width:6%;"></th>
				</tr>
			</thead>
			<tbody>
				<?php
				if ( ! empty( $keywords ) ) :
					foreach ( $keywords as $i => $kw ) :
						$is_active = isset( $kw['active'] ) ? $kw['active'] : true;
				?>
				<tr data-group="<?php echo esc_attr( $kw['group'] ?? 'custom' ); ?>">
					<td style="text-align:center;">
						<input type="hidden" name="lal_keywords[<?php echo (int) $i; ?>][active]" value="0" />
						<input type="checkbox" name="lal_keywords[<?php echo (int) $i; ?>][active]"
						       value="1" <?php checked( $is_active ); ?> />
					</td>
					<td><input type="text" name="lal_keywords[<?php echo (int) $i; ?>][term]"
					           value="<?php echo esc_attr( $kw['term'] ); ?>" class="regular-text" style="width:100%;" /></td>
					<td><input type="url" name="lal_keywords[<?php echo (int) $i; ?>][url]"
					           value="<?php echo esc_attr( $kw['url'] ); ?>" class="regular-text" style="width:100%;" /></td>
					<td><input type="text" name="lal_keywords[<?php echo (int) $i; ?>][group]"
					           value="<?php echo esc_attr( $kw['group'] ?? 'custom' ); ?>" style="width:100%;" /></td>
					<td style="text-align:center;">
						<input type="checkbox" name="lal_keywords[<?php echo (int) $i; ?>][sponsored]"
						       value="1" <?php checked( ! empty( $kw['sponsored'] ) ); ?> />
					</td>
					<td style="text-align:center;">
						<input type="checkbox" name="lal_keywords[<?php echo (int) $i; ?>][dofollow]"
						       value="1" <?php checked( ! empty( $kw['dofollow'] ) ); ?> />
					</td>
					<td><button type="button" class="button lal-remove-kw">&times;</button></td>
				</tr>
				<?php
					endforeach;
				endif;
				?>
			</tbody>
		</table>

		<p>
			<button type="button" class="button" id="lal-add-kw">+ Agregar keyword</button>
			<button type="button" class="button" id="lal-add-5-kw">+ Agregar 5</button>
		</p>

		<?php submit_button( 'Guardar keywords' ); ?>
	</form>

	<script>
	(function(){
		var tbody = document.querySelector('#lal-keywords-table tbody');
		function addRow(){
			var idx = tbody.querySelectorAll('tr').length;
			var tr = document.createElement('tr');
			tr.setAttribute('data-group','custom');
			tr.innerHTML = '<td style="text-align:center;"><input type="hidden" name="lal_keywords['+idx+'][active]" value="0"/><input type="checkbox" name="lal_keywords['+idx+'][active]" value="1" checked/></td>'
				+'<td><input type="text" name="lal_keywords['+idx+'][term]" class="regular-text" style="width:100%;"/></td>'
				+'<td><input type="url" name="lal_keywords['+idx+'][url]" class="regular-text" style="width:100%;"/></td>'
				+'<td><input type="text" name="lal_keywords['+idx+'][group]" value="custom" style="width:100%;"/></td>'
				+'<td style="text-align:center;"><input type="checkbox" name="lal_keywords['+idx+'][sponsored]" value="1"/></td>'
				+'<td style="text-align:center;"><input type="checkbox" name="lal_keywords['+idx+'][dofollow]" value="1"/></td>'
				+'<td><button type="button" class="button lal-remove-kw">&times;</button></td>';
			tbody.appendChild(tr);
		}
		document.getElementById('lal-add-kw').addEventListener('click', addRow);
		document.getElementById('lal-add-5-kw').addEventListener('click', function(){ for(var i=0;i<5;i++) addRow(); });
		tbody.addEventListener('click', function(e){
			if(e.target.classList.contains('lal-remove-kw')){
				e.target.closest('tr').remove();
			}
		});
		// Group filter
		document.querySelectorAll('.lal-filter-group').forEach(function(a){
			a.addEventListener('click', function(e){
				e.preventDefault();
				var g = this.dataset.group;
				tbody.querySelectorAll('tr').forEach(function(tr){
					tr.style.display = (g==='all' || tr.dataset.group===g) ? '' : 'none';
				});
			});
		});
	})();
	</script>
	<?php
}

function lal_render_settings_tab( $settings, $post_types ) {
	?>
	<form method="post" action="options.php">
		<?php settings_fields( 'lal_settings_group' ); ?>

		<table class="form-table">
			<tr>
				<th>Motor activo</th>
				<td><label><input type="checkbox" name="lal_settings[enabled]" value="1" <?php checked( $settings['enabled'] ); ?> /> Activar auto-linking</label></td>
			</tr>
			<tr>
				<th>Post types</th>
				<td>
					<?php
					$active_types = lal_get_active_post_types();
					foreach ( $post_types as $pt ) :
					?>
						<label style="display:block;margin-bottom:4px;">
							<input type="checkbox" name="lal_settings[post_types][]"
							       value="<?php echo esc_attr( $pt->name ); ?>"
							       <?php checked( in_array( $pt->name, $active_types, true ) ); ?> />
							<?php echo esc_html( $pt->labels->singular_name ); ?> (<code><?php echo esc_html( $pt->name ); ?></code>)
						</label>
					<?php endforeach; ?>
					<p class="description">Por defecto todos los post types públicos están activos.</p>
				</td>
			</tr>
			<tr>
				<th>Máx links por post</th>
				<td><input type="number" name="lal_settings[max_per_post]" value="<?php echo esc_attr( $settings['max_per_post'] ); ?>" min="1" max="100" class="small-text" /></td>
			</tr>
			<tr>
				<th>Máx por keyword</th>
				<td><input type="number" name="lal_settings[max_per_keyword]" value="<?php echo esc_attr( $settings['max_per_keyword'] ); ?>" min="1" max="10" class="small-text" />
				<p class="description">Cuántas veces puede linkearse el mismo keyword en un post.</p></td>
			</tr>
			<tr>
				<th>Largo mínimo de término</th>
				<td><input type="number" name="lal_settings[min_term_length]" value="<?php echo esc_attr( $settings['min_term_length'] ); ?>" min="1" max="20" class="small-text" /> caracteres</td>
			</tr>
			<tr>
				<th>Cache (horas)</th>
				<td><input type="number" name="lal_settings[cache_hours]" value="<?php echo esc_attr( $settings['cache_hours'] ); ?>" min="0" max="168" class="small-text" />
				<p class="description">0 = sin cache (para debug).</p></td>
			</tr>
			<tr>
				<th>CSS class</th>
				<td><input type="text" name="lal_settings[link_class]" value="<?php echo esc_attr( $settings['link_class'] ); ?>" class="regular-text" />
				<p class="description">Clase CSS en los links generados. Vacío = sin clase.</p></td>
			</tr>
		</table>

		<h3>Zonas protegidas</h3>
		<table class="form-table">
			<tr>
				<th>No linkear en:</th>
				<td>
					<label style="display:block;margin-bottom:6px;">
						<input type="checkbox" name="lal_settings[skip_headings]" value="1" <?php checked( $settings['skip_headings'] ); ?> />
						Headings (H1-H6)
					</label>
					<label style="display:block;margin-bottom:6px;">
						<input type="checkbox" name="lal_settings[skip_captions]" value="1" <?php checked( $settings['skip_captions'] ); ?> />
						Figure captions
					</label>
					<label style="display:block;margin-bottom:6px;">
						<input type="checkbox" name="lal_settings[skip_blockquotes]" value="1" <?php checked( $settings['skip_blockquotes'] ); ?> />
						Blockquotes
					</label>
					<label style="display:block;margin-bottom:6px;">
						<input type="checkbox" name="lal_settings[skip_title]" value="1" <?php checked( $settings['skip_title'] ); ?> />
						Propio título del post (si aparece en el contenido)
					</label>
					<p class="description">Links existentes, code, pre, script siempre están protegidos.</p>
				</td>
			</tr>
		</table>

		<h3>Links externos</h3>
		<table class="form-table">
			<tr>
				<th>Comportamiento</th>
				<td>
					<label style="display:block;margin-bottom:6px;">
						<input type="checkbox" name="lal_settings[external_new_tab]" value="1" <?php checked( $settings['external_new_tab'] ); ?> />
						Abrir links externos en nueva pestaña (<code>target="_blank"</code>)
					</label>
					<label style="display:block;margin-bottom:6px;">
						<input type="checkbox" name="lal_settings[default_nofollow_external]" value="1" <?php checked( $settings['default_nofollow_external'] ); ?> />
						<code>rel="nofollow"</code> por defecto en links externos
					</label>
					<p class="description">
						Links externos son <code>nofollow</code> por defecto. Marca <strong>DF</strong> (dofollow) en un keyword para overridear.<br/>
						<code>rel="sponsored"</code> se configura por keyword con la columna <strong>Sp</strong>.
					</p>
				</td>
			</tr>
		</table>

		<h3>Matching</h3>
		<table class="form-table">
			<tr>
				<th>Case sensitive</th>
				<td>
					<label>
						<input type="checkbox" name="lal_settings[case_sensitive]" value="1" <?php checked( $settings['case_sensitive'] ); ?> />
						Match case-sensitive (por defecto: case-insensitive)
					</label>
				</td>
			</tr>
		</table>

		<?php submit_button( 'Guardar settings' ); ?>
	</form>
	<?php
}

function lal_render_stats_tab( $settings, $keywords ) {
	$groups = array();
	$sponsored_count = 0;
	$dofollow_count = 0;
	$active_count = 0;

	foreach ( $keywords as $kw ) {
		$g = $kw['group'] ?? 'custom';
		$groups[ $g ] = ( $groups[ $g ] ?? 0 ) + 1;
		if ( ! empty( $kw['sponsored'] ) ) {
			$sponsored_count++;
		}
		if ( ! empty( $kw['dofollow'] ) ) {
			$dofollow_count++;
		}
		if ( ! isset( $kw['active'] ) || $kw['active'] ) {
			$active_count++;
		}
	}
	ksort( $groups );
	?>
	<h2>Resumen</h2>
	<table class="widefat" style="max-width:500px;">
		<tr><th>Motor</th><td><?php echo $settings['enabled'] ? '✅ Activo' : '❌ Desactivado'; ?></td></tr>
		<tr><th>Keywords totales</th><td><?php echo esc_html( count( $keywords ) ); ?></td></tr>
		<tr><th>Keywords activos</th><td><strong><?php echo esc_html( $active_count ); ?></strong></td></tr>
		<tr><th>Sponsored</th><td><?php echo esc_html( $sponsored_count ); ?></td></tr>
		<tr><th>Dofollow overrides</th><td><?php echo esc_html( $dofollow_count ); ?></td></tr>
		<tr><th>Nofollow global</th><td><?php echo $settings['default_nofollow_external'] ? '✅ Activo (externos)' : '❌ Desactivado'; ?></td></tr>
		<tr><th>Post types</th><td><code><?php echo esc_html( implode( ', ', lal_get_active_post_types() ) ); ?></code></td></tr>
		<tr><th>Máx links/post</th><td><?php echo esc_html( $settings['max_per_post'] ); ?></td></tr>
	</table>

	<?php if ( ! empty( $groups ) ) : ?>
	<h3 style="margin-top:1.5em;">Por grupo</h3>
	<table class="widefat" style="max-width:400px;">
		<thead><tr><th>Grupo</th><th>Keywords</th></tr></thead>
		<tbody>
		<?php foreach ( $groups as $g => $count ) : ?>
			<tr><td><?php echo esc_html( $g ); ?></td><td><?php echo esc_html( $count ); ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>

	<h3 style="margin-top:1.5em;">REST API</h3>
	<table class="widefat" style="max-width:700px;">
		<tr><th>GET keywords</th><td><code>GET /wp-json/lean-autolinks/v1/keywords</code></td></tr>
		<tr><th>Add keywords</th><td><code>POST /wp-json/lean-autolinks/v1/keywords</code></td></tr>
		<tr><th>Replace all</th><td><code>PUT /wp-json/lean-autolinks/v1/keywords</code></td></tr>
		<tr><th>Delete by group</th><td><code>DELETE /wp-json/lean-autolinks/v1/keywords?group=glosario</code></td></tr>
		<tr><th>Get settings</th><td><code>GET /wp-json/lean-autolinks/v1/settings</code></td></tr>
		<tr><th>Update settings</th><td><code>POST /wp-json/lean-autolinks/v1/settings</code></td></tr>
		<tr><th>Flush cache</th><td><code>POST /wp-json/lean-autolinks/v1/cache/flush</code></td></tr>
	</table>
	<p class="description">Auth: Application Password o cookie auth con capability <code>manage_options</code>.</p>
	<?php
}

/* =====================================================================
 * 5. REST API — Full CRUD
 * ===================================================================== */

add_action( 'rest_api_init', 'lal_register_rest_routes' );

function lal_register_rest_routes() {
	$ns = 'lean-autolinks/v1';

	// Keywords CRUD.
	register_rest_route( $ns, '/keywords', array(
		array(
			'methods'             => 'GET',
			'callback'            => 'lal_rest_get_keywords',
			'permission_callback' => 'lal_rest_can_manage',
			'args'                => array(
				'group' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
			),
		),
		array(
			'methods'             => 'POST',
			'callback'            => 'lal_rest_add_keywords',
			'permission_callback' => 'lal_rest_can_manage',
		),
		array(
			'methods'             => 'PUT',
			'callback'            => 'lal_rest_replace_keywords',
			'permission_callback' => 'lal_rest_can_manage',
		),
		array(
			'methods'             => 'DELETE',
			'callback'            => 'lal_rest_delete_keywords',
			'permission_callback' => 'lal_rest_can_manage',
			'args'                => array(
				'group' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
				'term'  => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
			),
		),
	) );

	// Settings.
	register_rest_route( $ns, '/settings', array(
		array(
			'methods'             => 'GET',
			'callback'            => 'lal_rest_get_settings',
			'permission_callback' => 'lal_rest_can_manage',
		),
		array(
			'methods'             => 'POST',
			'callback'            => 'lal_rest_update_settings',
			'permission_callback' => 'lal_rest_can_manage',
		),
	) );

	// Cache flush.
	register_rest_route( $ns, '/cache/flush', array(
		'methods'             => 'POST',
		'callback'            => function () {
			lal_bust_cache();
			return rest_ensure_response( array( 'flushed' => true ) );
		},
		'permission_callback' => 'lal_rest_can_manage',
	) );
}

function lal_rest_can_manage() {
	return current_user_can( 'manage_options' );
}

function lal_rest_get_keywords( $request ) {
	$keywords = get_option( 'lal_keywords', array() );
	$group    = $request->get_param( 'group' );

	if ( $group ) {
		$keywords = array_values( array_filter( $keywords, function ( $kw ) use ( $group ) {
			return ( $kw['group'] ?? 'custom' ) === $group;
		} ) );
	}

	return rest_ensure_response( array(
		'total'    => count( $keywords ),
		'keywords' => $keywords,
	) );
}

function lal_rest_add_keywords( $request ) {
	$new      = $request->get_json_params();
	$existing = get_option( 'lal_keywords', array() );

	if ( ! is_array( $new ) ) {
		return new WP_Error( 'invalid_body', 'Body must be a JSON array of keyword objects.', array( 'status' => 400 ) );
	}

	// If body is a single object, wrap it.
	if ( isset( $new['term'] ) ) {
		$new = array( $new );
	}

	$added = 0;
	foreach ( $new as $item ) {
		$term = sanitize_text_field( $item['term'] ?? '' );
		$url  = esc_url_raw( $item['url'] ?? '' );
		if ( '' === $term || '' === $url ) {
			continue;
		}

		// Check for duplicate (same term, case-insensitive).
		$lower = mb_strtolower( $term );
		$dupe  = false;
		foreach ( $existing as $ex ) {
			if ( mb_strtolower( $ex['term'] ) === $lower ) {
				$dupe = true;
				break;
			}
		}
		if ( $dupe ) {
			continue;
		}

		$existing[] = array(
			'term'      => $term,
			'url'       => $url,
			'sponsored' => ! empty( $item['sponsored'] ),
			'dofollow'  => ! empty( $item['dofollow'] ),
			'group'     => sanitize_key( $item['group'] ?? 'custom' ),
			'active'    => isset( $item['active'] ) ? ! empty( $item['active'] ) : true,
		);
		$added++;
	}

	update_option( 'lal_keywords', $existing );
	lal_bust_cache();

	return rest_ensure_response( array( 'added' => $added, 'total' => count( $existing ) ) );
}

function lal_rest_replace_keywords( $request ) {
	$new = $request->get_json_params();

	if ( ! is_array( $new ) ) {
		return new WP_Error( 'invalid_body', 'Body must be a JSON array.', array( 'status' => 400 ) );
	}

	$clean = lal_sanitize_keywords_input( $new );
	update_option( 'lal_keywords', $clean );
	lal_bust_cache();

	return rest_ensure_response( array( 'replaced' => true, 'total' => count( $clean ) ) );
}

function lal_rest_delete_keywords( $request ) {
	$group    = $request->get_param( 'group' );
	$term     = $request->get_param( 'term' );
	$existing = get_option( 'lal_keywords', array() );
	$before   = count( $existing );

	if ( $term ) {
		$lower    = mb_strtolower( $term );
		$existing = array_values( array_filter( $existing, function ( $kw ) use ( $lower ) {
			return mb_strtolower( $kw['term'] ) !== $lower;
		} ) );
	} elseif ( $group ) {
		$existing = array_values( array_filter( $existing, function ( $kw ) use ( $group ) {
			return ( $kw['group'] ?? 'custom' ) !== $group;
		} ) );
	} else {
		return new WP_Error( 'missing_param', 'Provide ?group= or ?term= to delete.', array( 'status' => 400 ) );
	}

	update_option( 'lal_keywords', $existing );
	lal_bust_cache();

	return rest_ensure_response( array( 'deleted' => $before - count( $existing ), 'remaining' => count( $existing ) ) );
}

function lal_rest_get_settings() {
	return rest_ensure_response( lal_get_settings() );
}

function lal_rest_update_settings( $request ) {
	$input    = $request->get_json_params();
	$current  = lal_get_settings();
	$merged   = wp_parse_args( $input, $current );
	$clean    = lal_sanitize_settings( $merged );

	update_option( 'lal_settings', $clean );
	lal_bust_cache();

	return rest_ensure_response( $clean );
}
