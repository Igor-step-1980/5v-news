<?php
defined( 'ABSPATH' ) || exit;

/**
 * 5V Новини.
 * Потік: щоденна задача Claude кладе статті в GitHub (news/РРРР/ММ/slug.json) →
 * GitHub Actions одразу «смикає» /wp-json/fv-news/v1/pull (+ кожні 15 хв — запасний виклик і wp-cron) →
 * плагін забирає нові/змінені файли, створює запис у рубриці «Новини електроніки», малює обкладинку через Gemini,
 * додає блок товарів магазину й джерела, публікує (або лишає чернеткою — залежно від режиму).
 */
class FVN {
	const OPT   = 'fvn_settings';
	const ITEMS = 'fvn_items';
	const LOG   = 'fvn_log';
	const HOOK  = 'fvn_pull';

	/* ---------------- Налаштування ---------------- */

	public static function defaults() {
		return array(
			'repo'      => 'Igor-step-1980/5v-news',
			'branch'    => 'main',
			'token'     => '',
			'mode'      => 'draft',
			'cat'       => 'Новини електроніки',
			'author'    => 0,
			'gemini'    => '',
			'img_model' => 'gemini-2.5-flash-image',
			'img_style' => 'Editorial technology illustration for an electronics news article. Photorealistic product-style render or clean 3D illustration, high detail, sharp focus, soft studio lighting, shallow depth of field, modern composition with negative space. Palette: deep navy (#0b1f3a) background tones with warm orange (#ff6a00) accent light. Absolutely no text, no letters, no numbers, no logos, no brand marks, no watermarks, no real people. Wide 16:9.',
		);
	}

	public static function get( $k ) {
		$o = wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
		return $o[ $k ] ?? null;
	}

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'pull' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_fvn_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_fvn_pull', array( __CLASS__, 'admin_pull' ) );
		add_filter( 'the_content', array( __CLASS__, 'content' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'css' ) );
		add_shortcode( 'fvn_latest', array( __CLASS__, 'latest' ) );
		add_action( 'loop_start', array( __CLASS__, 'cat_form' ) );
		FVN_Mail::init();
		add_filter( 'excerpt_length', function ( $n ) { return is_category( self::cat_id() ) ? 24 : $n; }, 99 );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'fvn15', self::HOOK );
		}
	}

	public static function schedules( $s ) {
		$s['fvn15'] = array( 'interval' => 900, 'display' => 'Кожні 15 хвилин (5V Новини)' );
		return $s;
	}

	public static function activate() {
		self::cat_id();
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'fvn15', self::HOOK );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	private static function log( $msg, $type = 'info' ) {
		$l = (array) get_option( self::LOG, array() );
		array_unshift( $l, array( time(), $type, $msg ) );
		update_option( self::LOG, array_slice( $l, 0, 80 ), false );
	}

	public static function cat_id() {
		$name = (string) self::get( 'cat' );
		$t    = get_term_by( 'name', $name, 'category' );
		if ( $t ) {
			return (int) $t->term_id;
		}
		$r = wp_insert_term( $name, 'category', array( 'slug' => 'novyny-elektroniky', 'description' => 'Свіжі новини світу електроніки: нові чипи, модулі, гаджети, інструменти й технології — коротко, українською, з висновками для покупців і майстрів.' ) );
		return is_wp_error( $r ) ? (int) get_option( 'default_category' ) : (int) $r['term_id'];
	}

	/* ---------------- REST: «смикнути» імпорт ---------------- */

	public static function rest() {
		register_rest_route( 'fv-news/v1', '/pull', array(
			'methods'             => array( 'GET', 'POST' ),
			'permission_callback' => '__return_true', // лише запускає забирання з GitHub; захищено блокуванням на 45 с
			'callback'            => function () {
				if ( get_transient( 'fvn_rest_lock' ) ) {
					return array( 'ok' => true, 'skipped' => 'busy' );
				}
				set_transient( 'fvn_rest_lock', 1, 45 );
				$r = self::pull();
				return array( 'ok' => true, 'result' => $r );
			},
		) );
	}

	/* ---------------- GitHub ---------------- */

	private static function gh( $url, $raw = false ) {
		$h = array( 'User-Agent' => '5v-news-wp', 'Accept' => $raw ? 'application/vnd.github.raw' : 'application/vnd.github+json' );
		if ( '' !== trim( (string) self::get( 'token' ) ) ) {
			$h['Authorization'] = 'Bearer ' . trim( (string) self::get( 'token' ) );
		}
		$r = wp_remote_get( $url, array( 'timeout' => 25, 'headers' => $h ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$c = wp_remote_retrieve_response_code( $r );
		if ( $c >= 300 ) {
			return new WP_Error( 'gh', 'GitHub HTTP ' . $c );
		}
		return wp_remote_retrieve_body( $r );
	}

	/** Головне: забрати нові/змінені статті й доробити обкладинки. */
	public static function pull() {
		if ( get_transient( 'fvn_lock' ) ) {
			return 'locked';
		}
		set_transient( 'fvn_lock', 1, 5 * MINUTE_IN_SECONDS );
		$done = array();
		try {
			$repo = trim( (string) self::get( 'repo' ) );
			$br   = trim( (string) self::get( 'branch' ) ) ?: 'main';
			$tree = self::gh( 'https://api.github.com/repos/' . $repo . '/git/trees/' . rawurlencode( $br ) . '?recursive=1' );
			if ( is_wp_error( $tree ) ) {
				self::log( 'GitHub: ' . $tree->get_error_message(), 'error' );
				return $tree->get_error_message();
			}
			$tree  = json_decode( $tree, true );
			$items = (array) get_option( self::ITEMS, array() );
			$n     = 0;
			foreach ( (array) ( $tree['tree'] ?? array() ) as $f ) {
				if ( 'blob' !== ( $f['type'] ?? '' ) || ! preg_match( '#^news/.+\.json$#', $f['path'] ) ) {
					continue;
				}
				$cur = $items[ $f['path'] ] ?? null;
				if ( $cur && $cur['sha'] === $f['sha'] ) {
					continue;
				}
				if ( $n >= 3 ) {
					break; // решта — наступним викликом
				}
				$n++;
				$body = self::gh( 'https://api.github.com/repos/' . $repo . '/contents/' . str_replace( '%2F', '/', rawurlencode( $f['path'] ) ) . '?ref=' . rawurlencode( $br ), true );
				if ( is_wp_error( $body ) ) {
					self::log( $f['path'] . ': ' . $body->get_error_message(), 'error' );
					continue;
				}
				$a = json_decode( $body, true );
				if ( ! is_array( $a ) || empty( $a['title'] ) || empty( $a['html'] ) ) {
					self::log( $f['path'] . ': некоректний JSON', 'error' );
					$items[ $f['path'] ] = array( 'sha' => $f['sha'], 'post' => $cur['post'] ?? 0, 'img' => 9 );
					continue;
				}
				$pid                 = self::upsert( $a, $f['path'], (int) ( $cur['post'] ?? 0 ) );
				$items[ $f['path'] ] = array( 'sha' => $f['sha'], 'post' => $pid, 'img' => (int) ( $cur['img'] ?? 0 ) );
				$done[]              = $f['path'];
			}
			update_option( self::ITEMS, $items, false );
			// Обкладинки: не більше 2 за виклик (Gemini ~10–20 с на картинку).
			$m = 0;
			foreach ( $items as $path => $it ) {
				if ( $m >= 2 || empty( $it['post'] ) || has_post_thumbnail( $it['post'] ) || (int) $it['img'] >= 3 ) {
					continue;
				}
				$m++;
				$ok                         = self::image( (int) $it['post'] );
				$items[ $path ]['img']      = $ok ? 9 : (int) $it['img'] + 1;
				update_option( self::ITEMS, $items, false );
				self::finalize( (int) $it['post'], $ok || $items[ $path ]['img'] >= 3 );
			}
		} finally {
			delete_transient( 'fvn_lock' );
		}
		return $done;
	}

	/** Створити або оновити запис зі статті. */
	private static function upsert( array $a, $path, $pid ) {
		$html = wp_kses_post( (string) $a['html'] );
		$tags = array_slice( array_filter( array_map( 'sanitize_text_field', (array) ( $a['tags'] ?? array() ) ) ), 0, 8 );
		$post = array(
			'post_type'     => 'post',
			'post_title'    => sanitize_text_field( $a['title'] ),
			'post_content'  => $html,
			'post_excerpt'  => sanitize_textarea_field( (string) ( $a['excerpt'] ?? '' ) ),
			'post_category' => array( self::cat_id() ),
			'tags_input'    => $tags,
		);
		if ( (int) self::get( 'author' ) ) {
			$post['post_author'] = (int) self::get( 'author' );
		}
		if ( $pid && get_post( $pid ) ) {
			$post['ID'] = $pid;
			wp_update_post( $post );
			self::log( 'Оновлено: ' . $post['post_title'] );
		} else {
			$post['post_status'] = 'draft'; // остаточний статус — після обкладинки
			$post['post_name']   = sanitize_title( (string) ( $a['slug'] ?? $a['title'] ) );
			$pid                 = wp_insert_post( $post );
			if ( is_wp_error( $pid ) || ! $pid ) {
				self::log( 'Не вдалося створити: ' . $post['post_title'], 'error' );
				return 0;
			}
			self::log( 'Новий матеріал: ' . $post['post_title'] );
		}
		update_post_meta( $pid, '_fvn_path', $path );
		update_post_meta( $pid, '_fvn_sources', wp_json_encode( array_slice( (array) ( $a['sources'] ?? array() ), 0, 8 ), JSON_UNESCAPED_UNICODE ) );
		update_post_meta( $pid, '_fvn_products', self::find_products( (array) ( $a['products'] ?? array() ) ) );
		update_post_meta( $pid, '_fvn_img_prompt', sanitize_textarea_field( (string) ( $a['image_prompt'] ?? $a['title'] ) ) );
		update_post_meta( $pid, '_fvn_img_file', sanitize_text_field( (string) ( $a['image'] ?? '' ) ) );
		update_post_meta( $pid, '_fvn_img_alt', sanitize_text_field( (string) ( $a['image_alt'] ?? $a['title'] ) ) );
		update_post_meta( $pid, '_fvn_publish_at', sanitize_text_field( (string) ( $a['publish_at'] ?? '' ) ) );
		update_post_meta( $pid, '_fvn_want', ( 'draft' === ( $a['status'] ?? '' ) ) ? 'draft' : 'publish' );
		if ( ! empty( $a['seo_title'] ) ) {
			update_post_meta( $pid, '_yoast_wpseo_title', sanitize_text_field( $a['seo_title'] ) );
		}
		if ( ! empty( $a['meta_desc'] ) ) {
			update_post_meta( $pid, '_yoast_wpseo_metadesc', sanitize_text_field( $a['meta_desc'] ) );
		}
		if ( ! empty( $a['focus_kw'] ) ) {
			update_post_meta( $pid, '_yoast_wpseo_focuskw', sanitize_text_field( $a['focus_kw'] ) );
		}
		return (int) $pid;
	}

	/** Після обкладинки (або 3 невдалих спроб): опублікувати / запланувати / лишити чернеткою. */
	private static function finalize( $pid, $ready ) {
		$p = get_post( $pid );
		if ( ! $ready || ! $p || 'draft' !== $p->post_status ) {
			return;
		}
		if ( 'publish' !== self::get( 'mode' ) || 'draft' === get_post_meta( $pid, '_fvn_want', true ) ) {
			self::log( 'Чернетка готова до перевірки: ' . $p->post_title );
			return;
		}
		$at  = strtotime( (string) get_post_meta( $pid, '_fvn_publish_at', true ) );
		$upd = array( 'ID' => $pid, 'post_status' => 'publish' );
		if ( $at && $at > time() + 120 ) {
			$upd['post_status']   = 'future';
			$upd['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $at );
			$upd['post_date']     = get_date_from_gmt( $upd['post_date_gmt'] );
		}
		wp_update_post( $upd );
		self::log( ( 'future' === $upd['post_status'] ? 'Заплановано: ' : 'Опубліковано: ' ) . $p->post_title );
	}

	/* ---------------- Товари до статті ---------------- */

	private static function find_products( array $terms ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return array();
		}
		$ids = array();
		foreach ( array_slice( $terms, 0, 6 ) as $t ) {
			$t = sanitize_text_field( (string) $t );
			if ( '' === $t || count( $ids ) >= 4 ) {
				continue;
			}
			$q   = get_posts( array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				's'              => $t,
				'fields'         => 'ids',
				'posts_per_page' => 4 - count( $ids ),
				'post__not_in'   => $ids ?: array( 0 ),
				'meta_query'     => array( array( 'key' => '_stock_status', 'value' => 'instock' ) ), // phpcs:ignore
			) );
			$ids = array_merge( $ids, array_map( 'intval', $q ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/* ---------------- Обкладинка через Gemini ---------------- */

	private static function gemini_key() {
		$k = trim( (string) self::get( 'gemini' ) );
		if ( $k ) {
			return $k;
		}
		// Ключ, уже збережений у Marketplace Sync.
		if ( class_exists( 'MS_Settings' ) ) {
			// Marketplace Sync зберігає ключ у налаштуванні gemini_key (формат ключа може бути різним).
			$v = preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) MS_Settings::get( 'gemini_key' ) );
			if ( strlen( $v ) >= 20 ) {
				return $v;
			}
		}
		global $wpdb;
		$rows = $wpdb->get_col( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE 'ms\\_%' AND option_value LIKE '%AIza%' LIMIT 5" ); // phpcs:ignore
		foreach ( $rows as $r ) {
			if ( preg_match( '/AIza[0-9A-Za-z_\-]{30,}/', $r, $m ) ) {
				return $m[0];
			}
		}
		return '';
	}

	public static function image( $pid ) {
		$key = self::gemini_key();
		if ( ! $key ) {
			return self::image_from_repo( $pid );
		}
		$prompt = get_post_meta( $pid, '_fvn_img_prompt', true ) . "\n\nStyle: " . self::get( 'img_style' );
		$models = array_unique( array( (string) self::get( 'img_model' ), 'gemini-2.5-flash-image', 'gemini-2.0-flash-preview-image-generation' ) );
		$data   = '';
		$err    = '';
		foreach ( $models as $model ) {
			foreach ( array( array( 'IMAGE' ), array( 'TEXT', 'IMAGE' ) ) as $mod ) {
				$body = array(
					'contents'         => array( array( 'parts' => array( array( 'text' => $prompt ) ) ) ),
					'generationConfig' => array( 'responseModalities' => $mod ),
				);
				if ( 0 === strpos( $model, 'gemini-2.5' ) ) {
					$body['generationConfig']['imageConfig'] = array( 'aspectRatio' => '16:9' );
				}
				$r = wp_remote_post( 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent', array(
					'timeout' => 90,
					'headers' => array( 'Content-Type' => 'application/json', 'x-goog-api-key' => $key ),
					'body'    => wp_json_encode( $body ),
				) );
				if ( is_wp_error( $r ) ) {
					$err = $r->get_error_message();
					continue;
				}
				$j = json_decode( wp_remote_retrieve_body( $r ), true );
				foreach ( (array) ( $j['candidates'][0]['content']['parts'] ?? array() ) as $part ) {
					if ( ! empty( $part['inlineData']['data'] ) ) {
						$data = $part['inlineData']['data'];
						break 3;
					}
				}
				$err = (string) ( $j['error']['message'] ?? 'немає зображення у відповіді' );
			}
		}
		if ( ! $data ) {
			self::log( 'Gemini: ' . $err, 'error' );
			return self::image_from_repo( $pid );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = wp_tempnam( 'fvn' );
		file_put_contents( $tmp, base64_decode( $data ) ); // phpcs:ignore
		// 1600×900 WebP: легко, різко, підходить для Google Discover (≥1200 px).
		$ed   = wp_get_image_editor( $tmp );
		$file = $tmp;
		if ( ! is_wp_error( $ed ) ) {
			$ed->resize( 1600, 900, true );
			$ed->set_quality( 82 );
			$saved = $ed->save( $tmp . '.webp', 'image/webp' );
			if ( ! is_wp_error( $saved ) ) {
				$file = $saved['path'];
			} else {
				$saved = $ed->save( $tmp . '.jpg', 'image/jpeg' );
				$file  = is_wp_error( $saved ) ? $tmp : $saved['path'];
			}
		}
		$slug = get_post_field( 'post_name', $pid ) ?: 'news-' . $pid;
		$ext  = pathinfo( $file, PATHINFO_EXTENSION ) ?: 'png';
		$att  = media_handle_sideload( array( 'name' => $slug . '.' . $ext, 'tmp_name' => $file ), $pid, get_post_meta( $pid, '_fvn_img_alt', true ) );
		@unlink( $tmp ); // phpcs:ignore
		if ( is_wp_error( $att ) ) {
			self::log( 'Медіа: ' . $att->get_error_message(), 'error' );
			return false;
		}
		update_post_meta( $att, '_wp_attachment_image_alt', get_post_meta( $pid, '_fvn_img_alt', true ) );
		set_post_thumbnail( $pid, $att );
		self::log( 'Обкладинка: ' . get_the_title( $pid ) );
		return true;
	}

	/** Запасна обкладинка: готовий файл із репозиторію (поле image у JSON статті). */
	private static function image_from_repo( $pid ) {
		$f = ltrim( (string) get_post_meta( $pid, '_fvn_img_file', true ), '/' );
		if ( '' === $f || ! preg_match( '#^news/[\\w\\-/\\.]+\\.(webp|jpg|jpeg|png)$#i', $f ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = download_url( 'https://raw.githubusercontent.com/' . trim( (string) self::get( 'repo' ) ) . '/' . rawurlencode( (string) self::get( 'branch' ) ) . '/' . $f, 30 );
		if ( is_wp_error( $tmp ) ) {
			self::log( 'Обкладинка з GitHub: ' . $tmp->get_error_message(), 'error' );
			return false;
		}
		$att = media_handle_sideload( array( 'name' => basename( $f ), 'tmp_name' => $tmp ), $pid, get_post_meta( $pid, '_fvn_img_alt', true ) );
		if ( is_wp_error( $att ) ) {
			@unlink( $tmp ); // phpcs:ignore
			self::log( 'Медіа: ' . $att->get_error_message(), 'error' );
			return false;
		}
		update_post_meta( $att, '_wp_attachment_image_alt', get_post_meta( $pid, '_fvn_img_alt', true ) );
		set_post_thumbnail( $pid, $att );
		self::log( 'Обкладинка (з репозиторію): ' . get_the_title( $pid ) );
		return true;
	}

	/* ---------------- Вивід статті ---------------- */

	public static function content( $c ) {
		if ( ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
			return $c;
		}
		$pid = get_the_ID();
		if ( ! get_post_meta( $pid, '_fvn_path', true ) ) {
			return $c;
		}
		$out = $c;
		$ids = array_filter( array_map( 'intval', (array) get_post_meta( $pid, '_fvn_products', true ) ) );
		if ( $ids && function_exists( 'wc_get_product' ) ) {
			$ids = array_values( array_filter( $ids, function ( $id ) {
				$p = wc_get_product( $id );
				return $p && $p->is_in_stock() && 'publish' === $p->get_status();
			} ) );
			if ( $ids ) {
				$out .= '<section class="fvn-prods"><h2>Товари до теми в 5V</h2>' . do_shortcode( '[products ids="' . implode( ',', $ids ) . '" columns="4" orderby="post__in"]' ) . '</section>';
			}
		}
		$src = json_decode( (string) get_post_meta( $pid, '_fvn_sources', true ), true );
		if ( $src ) {
			$out .= '<div class="fvn-src"><b>Джерела:</b><ul>';
			foreach ( $src as $s ) {
				if ( ! empty( $s['url'] ) ) {
					$out .= '<li><a href="' . esc_url( $s['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $s['title'] ?? $s['url'] ) . '</a>' . ( ! empty( $s['site'] ) ? ' — ' . esc_html( $s['site'] ) : '' ) . '</li>';
				}
			}
			$out .= '</ul></div>';
		}
		return $out . FVN_Mail::form( array( 'src' => 'article' ) );
	}

	/** Форма підписки над списком новин (не через опис рубрики — тема вирізає з нього поля форми). */
	public static function cat_form( $q ) {
		static $done = false;
		if ( $done || ! $q->is_main_query() || ! is_category( self::cat_id() ) ) {
			return;
		}
		$done = true;
		$paged = is_paged();
		if ( ! $paged ) {
			echo FVN_Mail::form( array( 'src' => 'category', 'compact' => 1 ) ); // phpcs:ignore
		}
		// Власна сітка карток (тема не показує ні дату, ні анонс): перша новина — велика (лише на першій сторінці), решта — по три в ряд.
		echo '<div class="fvn-grid">';
		foreach ( (array) $q->posts as $i => $p ) {
			$lead = 0 === $i && ! $paged;
			$ex  = has_excerpt( $p ) ? get_the_excerpt( $p ) : wp_trim_words( wp_strip_all_tags( $p->post_content ), 26 );
			$img = get_the_post_thumbnail( $p, $lead ? 'large' : 'medium_large', array( 'loading' => 0 === $i ? 'eager' : 'lazy', 'alt' => get_the_title( $p ) ) );
			echo '<a class="fvn-gc' . ( $lead ? ' is-lead' : '' ) . '" href="' . esc_url( get_permalink( $p ) ) . '"><span class="fvn-gc-i">' . $img . '</span><span class="fvn-gc-b"><span class="fvn-gc-d">' . esc_html( get_the_date( 'j F Y', $p ) ) . '</span><b>' . esc_html( get_the_title( $p ) ) . '</b><span class="fvn-gc-e">' . esc_html( $ex ) . '</span><span class="fvn-gc-m">Читати →</span></span></a>'; // phpcs:ignore
		}
		echo '</div>';
	}

	public static function css() {
		
		wp_enqueue_style( 'fvn', FVN_URL . 'assets/news.css', array(), FVN_VER );
	}

	/** [fvn_latest n="3"] — останні новини (для головної чи будь-якої сторінки). */
	public static function latest( $atts ) {
		$a = shortcode_atts( array( 'n' => 3 ), $atts );
		$q = get_posts( array( 'post_type' => 'post', 'posts_per_page' => max( 1, min( 12, (int) $a['n'] ) ), 'cat' => self::cat_id() ) );
		if ( ! $q ) {
			return '';
		}
		$h = '<div class="fvn-latest">';
		foreach ( $q as $p ) {
			$h .= '<a class="fvn-card" href="' . esc_url( get_permalink( $p ) ) . '">' . get_the_post_thumbnail( $p, 'medium_large', array( 'loading' => 'lazy' ) ) . '<span class="fvn-d">' . esc_html( get_the_date( 'j F', $p ) ) . '</span><b>' . esc_html( get_the_title( $p ) ) . '</b></a>';
		}
		return $h . '</div><p class="fvn-all"><a href="' . esc_url( get_category_link( self::cat_id() ) ) . '">Усі новини електроніки →</a></p>';
	}

	/* ---------------- Адмінка ---------------- */

	public static function menu() {
		add_posts_page( '5V Новини', '5V Новини', 'manage_options', 'fv-news', array( __CLASS__, 'page' ) );
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Немає прав' );
		}
		check_admin_referer( 'fvn_save' );
		$p   = wp_unslash( $_POST ); // phpcs:ignore
		$old = wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
		$new = array(
			'repo'      => sanitize_text_field( $p['repo'] ?? $old['repo'] ),
			'branch'    => sanitize_text_field( $p['branch'] ?? 'main' ),
			'token'     => '' !== trim( $p['token'] ?? '' ) ? sanitize_text_field( $p['token'] ) : $old['token'],
			'mode'      => 'publish' === ( $p['mode'] ?? '' ) ? 'publish' : 'draft',
			'cat'       => sanitize_text_field( $p['cat'] ?? $old['cat'] ),
			'author'    => (int) ( $p['author'] ?? 0 ),
			'gemini'    => '' !== trim( $p['gemini'] ?? '' ) ? sanitize_text_field( $p['gemini'] ) : $old['gemini'],
			'img_model' => sanitize_text_field( $p['img_model'] ?? $old['img_model'] ),
			'img_style' => sanitize_textarea_field( $p['img_style'] ?? $old['img_style'] ),
		);
		update_option( self::OPT, $new, false );
		wp_safe_redirect( admin_url( 'edit.php?page=fv-news&saved=1' ) );
		exit;
	}

	public static function admin_pull() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Немає прав' );
		}
		check_admin_referer( 'fvn_pull' );
		delete_transient( 'fvn_lock' );
		$r = self::pull();
		set_transient( 'fvn_msg', is_array( $r ) ? 'Забрано: ' . count( $r ) : (string) $r, 60 );
		wp_safe_redirect( admin_url( 'edit.php?page=fv-news' ) );
		exit;
	}

	public static function page() {
		$o   = wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
		$msg = get_transient( 'fvn_msg' );
		delete_transient( 'fvn_msg' );
		$key = self::gemini_key();
		?>
<div class="wrap"><h1>5V Новини</h1>
<?php if ( $msg ) : ?><div class="notice notice-info"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
<p>Статті щодня готує Claude і кладе в GitHub <code><?php echo esc_html( $o['repo'] ); ?></code> → GitHub Actions одразу викликає <code><?php echo esc_html( rest_url( 'fv-news/v1/pull' ) ); ?></code> → плагін створює запис у рубриці «<?php echo esc_html( $o['cat'] ); ?>», малює обкладинку (Gemini), додає товари й джерела. Запасна перевірка — кожні 15 хв.</p>
<p>Ключ Gemini: <?php echo $key ? '✅ знайдено' . ( $o['gemini'] ? ' (свій)' : ' (з Marketplace Sync)' ) : '❌ немає — вкажіть нижче'; ?></p>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
<input type="hidden" name="action" value="fvn_save"><?php wp_nonce_field( 'fvn_save' ); ?>
<table class="form-table" role="presentation">
<tr><th>Режим</th><td><label><input type="radio" name="mode" value="draft" <?php checked( 'draft', $o['mode'] ); ?>> Чернетки — я переглядаю й публікую сам</label><br><label><input type="radio" name="mode" value="publish" <?php checked( 'publish', $o['mode'] ); ?>> Автопублікація</label></td></tr>
<tr><th>Рубрика</th><td><input name="cat" value="<?php echo esc_attr( $o['cat'] ); ?>" class="regular-text"></td></tr>
<tr><th>Автор</th><td><?php wp_dropdown_users( array( 'name' => 'author', 'selected' => (int) $o['author'], 'show_option_none' => '— поточний за замовчуванням —', 'option_none_value' => 0, 'capability' => array( 'edit_posts' ) ) ); ?></td></tr>
<tr><th>Репозиторій GitHub</th><td><input name="repo" value="<?php echo esc_attr( $o['repo'] ); ?>" class="regular-text"> гілка <input name="branch" value="<?php echo esc_attr( $o['branch'] ); ?>" style="width:90px"><br><input type="password" name="token" placeholder="<?php echo $o['token'] ? 'токен збережено' : 'токен (лише для приватного репозиторію)'; ?>" class="regular-text" autocomplete="off"></td></tr>
<tr><th>Ключ Gemini</th><td><input type="password" name="gemini" placeholder="<?php echo $o['gemini'] ? 'збережено' : 'порожньо — взяти з Marketplace Sync'; ?>" class="regular-text" autocomplete="off"> модель <input name="img_model" value="<?php echo esc_attr( $o['img_model'] ); ?>" style="width:240px"></td></tr>
<tr><th>Стиль обкладинок</th><td><textarea name="img_style" rows="4" class="large-text"><?php echo esc_textarea( $o['img_style'] ); ?></textarea></td></tr>
</table><p><button class="button button-primary">Зберегти</button></p></form>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="fvn_pull"><?php wp_nonce_field( 'fvn_pull' ); ?><button class="button">Забрати з GitHub зараз</button></form>
<?php FVN_Mail::admin_box(); ?>
<h2>Журнал</h2><table class="widefat striped"><tbody>
<?php foreach ( (array) get_option( self::LOG, array() ) as $l ) : ?>
<tr><td style="width:150px"><?php echo esc_html( wp_date( 'd.m H:i', $l[0] ) ); ?></td><td><?php echo 'error' === $l[1] ? '❌ ' : ''; ?><?php echo esc_html( $l[2] ); ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
		<?php
	}
}
