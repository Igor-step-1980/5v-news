<?php
defined( 'ABSPATH' ) || exit;

/**
 * Підписка на новини електроніки + розсилка дайджесту (за замовчуванням вівторок і п'ятниця о 10:00).
 * Форма під кожною новиною, у рубриці, шорткод [fvn_subscribe] і галочка при оформленні замовлення.
 * Подвійне підтвердження e-mail, відписка в один клік, відправка порціями (щоб не впертися в ліміти пошти).
 */
class FVN_Mail {
	const DBV   = '1';
	const QUEUE = 'fvn_digest_queue';
	const LAST  = 'fvn_digest_last';

	private static function t() {
		global $wpdb;
		return $wpdb->prefix . 'fvn_subs';
	}

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'install' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		add_action( 'template_redirect', array( __CLASS__, 'links' ), 2 );
		add_shortcode( 'fvn_subscribe', array( __CLASS__, 'form' ) );
		add_action( 'wp_footer', array( __CLASS__, 'strip' ), 0 );
		add_action( 'wp_head', array( __CLASS__, 'hide_rows' ), 99 );
		add_action( FVN::HOOK, array( __CLASS__, 'tick' ), 20 );
		// Чекаут.
		add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'checkout_box' ), 5 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'checkout_save' ), 20, 3 );
		add_action( 'admin_post_fvn_mail', array( __CLASS__, 'admin_action' ) );
	}

	public static function opt( $k ) {
		$d = array( 'days' => array( 2, 5 ), 'hour' => 10, 'products' => 4, 'checkout' => 1, 'from_name' => '5V — новини електроніки' );
		$o = wp_parse_args( (array) get_option( 'fvn_mail', array() ), $d );
		return $o[ $k ] ?? null;
	}

	public static function install() {
		if ( get_option( 'fvn_mail_dbv' ) === self::DBV ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::t() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			name varchar(100) NOT NULL DEFAULT '',
			status varchar(12) NOT NULL DEFAULT 'pending',
			token varchar(40) NOT NULL,
			source varchar(20) NOT NULL DEFAULT '',
			ip varchar(45) NOT NULL DEFAULT '',
			created datetime NOT NULL,
			confirmed datetime NULL,
			last_sent datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			KEY status (status)
		) $c;" );
		update_option( 'fvn_mail_dbv', self::DBV, false );
	}

	/* ---------------- Підписка ---------------- */

	/** Додати/оновити підписника. $active=true — без листа-підтвердження (галочка на чекауті). */
	public static function add( $email, $name = '', $source = 'form', $active = false ) {
		global $wpdb;
		self::install();
		$email = strtolower( trim( sanitize_email( $email ) ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'email', 'Перевірте адресу e-mail.' );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE email=%s', $email ) ); // phpcs:ignore
		if ( $row && 'active' === $row->status ) {
			return 'already';
		}
		$token = $row ? $row->token : wp_generate_password( 32, false );
		$data  = array( 'email' => $email, 'name' => sanitize_text_field( $name ), 'status' => $active ? 'active' : 'pending', 'token' => $token, 'source' => $source, 'ip' => self::ip(), 'created' => current_time( 'mysql' ) );
		if ( $active ) {
			$data['confirmed'] = current_time( 'mysql' );
		}
		if ( $row ) {
			unset( $data['created'] );
			$wpdb->update( self::t(), $data, array( 'id' => $row->id ) );
		} else {
			$wpdb->insert( self::t(), $data );
		}
		if ( ! $active ) {
			self::send_confirm( $email, $token );
		}
		return $active ? 'active' : 'pending';
	}

	private static function ip() {
		$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''; // phpcs:ignore
		return substr( sanitize_text_field( wp_unslash( $ip ) ), 0, 45 );
	}

	public static function rest() {
		register_rest_route( 'fv-news/v1', '/subscribe', array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => function ( WP_REST_Request $r ) {
				if ( '' !== (string) $r->get_param( 'website' ) || (int) $r->get_param( 'dt' ) < 2500 ) {
					return array( 'ok' => true, 'msg' => 'Перевірте пошту, щоб підтвердити підписку.' ); // бот — мовчки
				}
				$k = 'fvn_rl_' . md5( self::ip() );
				$n = (int) get_transient( $k );
				if ( $n >= 5 ) {
					return new WP_REST_Response( array( 'ok' => false, 'msg' => 'Забагато спроб, спробуйте пізніше.' ), 429 );
				}
				set_transient( $k, $n + 1, HOUR_IN_SECONDS );
				$res = self::add( (string) $r->get_param( 'email' ), '', sanitize_key( (string) $r->get_param( 'src' ) ) ?: 'form' );
				if ( is_wp_error( $res ) ) {
					return new WP_REST_Response( array( 'ok' => false, 'msg' => $res->get_error_message() ), 400 );
				}
				return array( 'ok' => true, 'msg' => 'already' === $res ? 'Ви вже підписані — дякуємо!' : 'Майже готово! Ми надіслали лист — натисніть у ньому «Підтвердити підписку».' );
			},
		) );
	}

	private static function url( $arg, $token ) {
		return add_query_arg( $arg, $token, home_url( '/' ) );
	}

	private static function send_confirm( $email, $token ) {
		$b = self::wrap(
			'<h1 style="font-size:22px;margin:0 0 12px;color:#0b1f3a">Підтвердіть підписку</h1>'
			. '<p style="font-size:15px;line-height:1.6;margin:0 0 20px">Ви (або хтось за вас) підписали цю адресу на новини електроніки від магазину 5V. Двічі на тиждень — головні новини, нові чипи й інструменти та добірки товарів.</p>'
			. '<p style="margin:0 0 22px"><a href="' . esc_url( self::url( 'fvn_confirm', $token ) ) . '" style="display:inline-block;background:#ff6a00;color:#fff;text-decoration:none;font-weight:700;font-size:15px;padding:12px 22px;border-radius:10px">Підтвердити підписку</a></p>'
			. '<p style="font-size:13px;color:#6b7280;margin:0">Якщо ви не підписувалися — просто проігноруйте цей лист.</p>',
			''
		);
		return self::mail( $email, 'Підтвердіть підписку на новини 5V', $b, '' );
	}

	public static function links() {
		global $wpdb;
		foreach ( array( 'fvn_confirm' => 'active', 'fvn_unsub' => 'unsub' ) as $arg => $st ) {
			if ( empty( $_GET[ $arg ] ) ) { // phpcs:ignore
				continue;
			}
			$tok = sanitize_text_field( wp_unslash( $_GET[ $arg ] ) ); // phpcs:ignore
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE token=%s', $tok ) ); // phpcs:ignore
			if ( $row ) {
				$wpdb->update( self::t(), array_filter( array( 'status' => $st, 'confirmed' => 'active' === $st ? current_time( 'mysql' ) : null ) ), array( 'id' => $row->id ) );
			}
			nocache_headers();
			$cat = get_category_link( FVN::cat_id() );
			$msg = ! $row ? 'Посилання застаріле або неправильне.' : ( 'active' === $st ? '✅ Підписку підтверджено! Перший дайджест прийде найближчого вівторка або п\'ятниці.' : 'Ви відписалися від новин 5V. Шкода, що йдете — повертайтеся будь-коли.' );
			wp_die( '<p style="font-size:17px">' . esc_html( $msg ) . '</p><p><a href="' . esc_url( $cat ) . '">Новини електроніки</a> · <a href="' . esc_url( home_url( '/' ) ) . '">Магазин 5V</a></p>', '5V', array( 'response' => 200 ) );
		}
	}

	/** Тонка смужка підписки над підвалом на всіх сторінках магазину (крім кошика/оформлення/кабінету й самих новин, де є велика форма). */
	public static function strip() {
		if ( is_admin() || ( function_exists( 'is_checkout' ) && ( is_checkout() || is_cart() || is_account_page() ) ) ) {
			return;
		}
		if ( is_category( FVN::cat_id() ) || ( is_singular( 'post' ) && get_post_meta( get_the_ID(), '_fvn_path', true ) ) ) {
			return;
		}
		echo self::form( array( 'src' => 'strip', 'strip' => 1 ) ); // phpcs:ignore
		// Гарантовано ставимо смужку перед підвалом магазину, де б той не виводився.
		echo '<script>(function(){function mv(){var s=document.querySelector(".fvn-sub.is-strip"),f=document.querySelector(".fvsf-ft");if(s&&f&&f.previousElementSibling!==s)f.parentNode.insertBefore(s,f);}mv();document.addEventListener("DOMContentLoaded",mv);})();</script>';
	}

	/** Прибрати з головної добірки окремих категорій (за замовчуванням «Монети»). */
	public static function hide_rows() {
		if ( ! is_front_page() ) {
			return;
		}
		$css = '';
		foreach ( (array) apply_filters( 'fvn_home_hide_cats', array( 'Монети' ) ) as $name ) {
			$t = get_term_by( 'name', $name, 'product_cat' );
			if ( $t ) {
				$l = get_term_link( $t );
				if ( ! is_wp_error( $l ) ) {
					$css .= '.fvsf-sec:has(a[href^="' . esc_url( $l ) . '"]){display:none!important}';
				}
			}
		}
		if ( $css ) {
			echo '<style id="fvn-hide-rows">' . $css . '</style>'; // phpcs:ignore
		}
	}

	/** Форма підписки (шорткод і автоматично під новинами). */
	public static function form( $atts = array() ) {
		$a  = shortcode_atts( array( 'src' => 'form', 'compact' => '', 'strip' => '' ), $atts );
		$news = get_category_link( FVN::cat_id() );
		$id = 'fvn-sub-' . wp_rand( 1000, 9999 );
		ob_start();
		?>
<div class="fvn-sub<?php echo $a['compact'] ? ' is-compact' : ''; ?><?php echo $a['strip'] ? ' is-strip' : ''; ?>" id="<?php echo esc_attr( $id ); ?>">
	<?php if ( $a['strip'] ) : ?>
	<div class="fvn-sub-t"><b>📬 Новини електроніки — двічі на тиждень на пошту</b><span>Нові чипи, модулі, інструменти й новинки 5V. <a href="<?php echo esc_url( $news ); ?>">Подивитися, що ми пишемо →</a></span></div>
	<?php else : ?>
	<div class="fvn-sub-t"><b>📬 Новини електроніки на пошту</b><span>Двічі на тиждень: головне зі світу чипів, модулів та інструментів + добірка новинок 5V. Без спаму, відписка в один клік. <a href="<?php echo esc_url( $news ); ?>">Усі новини →</a></span></div>
	<?php endif; ?>
	<form class="fvn-sub-f" novalidate>
		<input type="email" name="email" placeholder="ваш e-mail" required autocomplete="email" aria-label="E-mail">
		<input type="text" name="website" tabindex="-1" autocomplete="off" class="fvn-hp" aria-hidden="true">
		<button type="submit">Підписатися</button>
	</form>
	<div class="fvn-sub-m" role="status"></div>
</div>
<script>(function(){var w=document.getElementById(<?php echo wp_json_encode( $id ); ?>),f=w.querySelector('form'),m=w.querySelector('.fvn-sub-m'),t0=Date.now();
f.addEventListener('submit',function(e){e.preventDefault();var b=f.querySelector('button');b.disabled=true;m.textContent='Надсилаю…';
fetch(<?php echo wp_json_encode( rest_url( 'fv-news/v1/subscribe' ) ); ?>,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({email:f.email.value,website:f.website.value,dt:Date.now()-t0,src:<?php echo wp_json_encode( $a['src'] ); ?>})})
.then(function(r){return r.json()}).then(function(j){m.textContent=j.msg||'Помилка';m.className='fvn-sub-m '+(j.ok?'ok':'err');if(j.ok)f.style.display='none';b.disabled=false;})
.catch(function(){m.textContent='Немає зв\'язку, спробуйте ще раз.';m.className='fvn-sub-m err';b.disabled=false;});});})();</script>
		<?php
		return ob_get_clean();
	}

	/* ---------------- Чекаут ---------------- */

	public static function checkout_box() {
		if ( ! self::opt( 'checkout' ) ) {
			return;
		}
		echo '<p class="form-row fvn-co"><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox"><input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="fvn_subscribe" value="1"> <span>Надсилати мені новини електроніки та добірки новинок 5V (2 рази на тиждень, можна відписатися будь-коли)</span></label></p>';
	}

	public static function checkout_save( $order_id, $data, $order ) {
		if ( empty( $_POST['fvn_subscribe'] ) || ! $order ) { // phpcs:ignore
			return;
		}
		self::add( $order->get_billing_email(), $order->get_billing_first_name(), 'checkout', true );
	}

	/* ---------------- Дайджест ---------------- */

	public static function tick() {
		self::install();
		$q = get_option( self::QUEUE );
		if ( is_array( $q ) && ! empty( $q['ids'] ) ) {
			self::send_batch( $q );
			return;
		}
		$now  = new DateTime( 'now', wp_timezone() );
		$days = array_map( 'intval', (array) self::opt( 'days' ) );
		if ( ! in_array( (int) $now->format( 'N' ), $days, true ) || (int) $now->format( 'G' ) < (int) self::opt( 'hour' ) ) {
			return;
		}
		if ( get_option( self::LAST . '_day' ) === $now->format( 'Y-m-d' ) ) {
			return;
		}
		self::start( false );
	}

	/** Зібрати дайджест і поставити в чергу. $force — з адмінки. */
	public static function start( $force, $only = '' ) {
		global $wpdb;
		$since = (int) get_option( self::LAST, time() - 7 * DAY_IN_SECONDS );
		$posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'cat' => FVN::cat_id(), 'posts_per_page' => 6, 'date_query' => array( array( 'after' => gmdate( 'Y-m-d H:i:s', $since ), 'column' => 'post_date_gmt' ) ) ) );
		if ( ! $posts && ! $force ) {
			update_option( self::LAST . '_day', wp_date( 'Y-m-d' ), false ); // нема нових статей — пропускаємо цей день
			return 'Нових статей немає';
		}
		if ( ! $posts ) {
			$posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'cat' => FVN::cat_id(), 'posts_per_page' => 4 ) );
		}
		if ( ! $posts ) {
			return 'Статей немає';
		}
		$html = self::digest_html( $posts );
		$subj = '⚡ ' . wp_strip_all_tags( get_the_title( $posts[0] ) ) . ( count( $posts ) > 1 ? ' та ще ' . ( count( $posts ) - 1 ) . ' новини' : '' );
		$ids  = $only ? array( $only ) : array_map( 'intval', $wpdb->get_col( 'SELECT id FROM ' . self::t() . " WHERE status='active' ORDER BY id" ) ); // phpcs:ignore
		update_option( self::QUEUE, array( 'ids' => $ids, 'html' => $html, 'subj' => mb_substr( $subj, 0, 120 ), 'total' => count( $ids ), 'sent' => 0, 'test' => (bool) $only ), false );
		if ( ! $only ) {
			update_option( self::LAST, time(), false );
			update_option( self::LAST . '_day', wp_date( 'Y-m-d' ), false );
		}
		self::send_batch( get_option( self::QUEUE ) );
		return 'У черзі: ' . count( $ids );
	}

	private static function send_batch( $q ) {
		global $wpdb;
		$batch = array_splice( $q['ids'], 0, 40 );
		foreach ( $batch as $id ) {
			if ( is_string( $id ) && is_email( $id ) ) { // тестовий лист на адресу
				self::mail( $id, '[Тест] ' . $q['subj'], str_replace( '{{UNSUB}}', esc_url( home_url( '/' ) ), $q['html'] ), '' );
				$q['sent']++;
				continue;
			}
			$s = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE id=%d AND status='active'", $id ) ); // phpcs:ignore
			if ( ! $s ) {
				continue;
			}
			$u = self::url( 'fvn_unsub', $s->token );
			if ( self::mail( $s->email, $q['subj'], str_replace( '{{UNSUB}}', esc_url( $u ), $q['html'] ), $u ) ) {
				$wpdb->update( self::t(), array( 'last_sent' => current_time( 'mysql' ) ), array( 'id' => $s->id ) );
				$q['sent']++;
			}
		}
		if ( $q['ids'] ) {
			update_option( self::QUEUE, $q, false );
		} else {
			delete_option( self::QUEUE );
			update_option( 'fvn_digest_report', array( time(), $q['sent'], $q['total'], $q['subj'], ! empty( $q['test'] ) ), false );
		}
	}

	private static function utm( $url ) {
		return add_query_arg( array( 'utm_source' => 'newsletter', 'utm_medium' => 'email', 'utm_campaign' => 'digest-' . wp_date( 'Ymd' ) ), $url );
	}

	private static function digest_html( $posts ) {
		$h = '<p style="font-size:15px;line-height:1.6;margin:0 0 18px;color:#374151">Привіт! Ось що важливого сталося у світі електроніки за останні дні — коротко й українською.</p>';
		foreach ( $posts as $i => $p ) {
			$img = get_the_post_thumbnail_url( $p, 'medium_large' );
			$url = self::utm( get_permalink( $p ) );
			$ex  = has_excerpt( $p ) ? get_the_excerpt( $p ) : wp_trim_words( wp_strip_all_tags( $p->post_content ), 32 );
			$h  .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;border:1px solid #e5e7eb;border-radius:14px;overflow:hidden;background:#fff">'
				. ( $img ? '<tr><td><a href="' . esc_url( $url ) . '"><img src="' . esc_url( $img ) . '" width="560" alt="" style="display:block;width:100%;max-width:560px;height:auto;border:0"></a></td></tr>' : '' )
				. '<tr><td style="padding:16px 18px 18px"><div style="font-size:12px;color:#6b7280;margin-bottom:4px">' . esc_html( get_the_date( 'j F', $p ) ) . '</div>'
				. '<a href="' . esc_url( $url ) . '" style="font-size:' . ( 0 === $i ? '20' : '17' ) . 'px;font-weight:800;line-height:1.3;color:#0b1f3a;text-decoration:none">' . esc_html( get_the_title( $p ) ) . '</a>'
				. '<p style="font-size:14px;line-height:1.55;color:#374151;margin:8px 0 12px">' . esc_html( $ex ) . '</p>'
				. '<a href="' . esc_url( $url ) . '" style="font-size:14px;font-weight:700;color:#ff6a00;text-decoration:none">Читати повністю →</a></td></tr></table>';
		}
		// Товари: новинки в наявності (і знижки, якщо є).
		$n = max( 0, (int) self::opt( 'products' ) );
		if ( $n && function_exists( 'wc_get_products' ) ) {
			$prods = wc_get_products( array( 'status' => 'publish', 'stock_status' => 'instock', 'limit' => $n, 'orderby' => 'date', 'order' => 'DESC', 'visibility' => 'catalog' ) );
			if ( $prods ) {
				$h .= '<h2 style="font-size:18px;color:#0b1f3a;margin:26px 0 10px">Новинки в магазині 5V</h2><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>';
				foreach ( $prods as $k => $pr ) {
					if ( $k && 0 === $k % 2 ) {
						$h .= '</tr><tr>';
					}
					$url = self::utm( $pr->get_permalink() );
					$img = wp_get_attachment_image_url( $pr->get_image_id(), 'woocommerce_thumbnail' );
					$h  .= '<td width="50%" valign="top" style="padding:0 6px 12px"><a href="' . esc_url( $url ) . '" style="display:block;border:1px solid #e5e7eb;border-radius:12px;padding:10px;text-decoration:none;color:#111827;background:#fff">'
						. ( $img ? '<img src="' . esc_url( $img ) . '" width="240" alt="" style="display:block;width:100%;max-width:240px;height:auto;border:0;margin:0 auto 8px">' : '' )
						. '<div style="font-size:13px;line-height:1.35;height:36px;overflow:hidden">' . esc_html( $pr->get_name() ) . '</div>'
						. '<div style="font-size:16px;font-weight:800;margin-top:6px;color:#0b1f3a">' . wp_strip_all_tags( wc_price( $pr->get_price() ) ) . '</div></a></td>';
				}
				$h .= '</tr></table>';
			}
		}
		return self::wrap( $h, '{{UNSUB}}' );
	}

	private static function wrap( $body, $unsub ) {
		$logo = '<span style="font-size:26px;font-weight:900;color:#fff">5V</span><span style="font-size:14px;font-weight:700;color:#93c5fd"> .com.ua</span>';
		return '<!doctype html><html><body style="margin:0;background:#f4f7fb;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f7fb"><tr><td align="center" style="padding:20px 10px">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%">'
			. '<tr><td style="background:#0b1f3a;border-radius:14px 14px 0 0;padding:16px 20px">' . $logo . '<span style="float:right;color:#cbd5e1;font-size:13px;line-height:30px">Новини електроніки</span></td></tr>'
			. '<tr><td style="background:#f8fafc;padding:22px 20px">' . $body . '</td></tr>'
			. '<tr><td style="background:#0b1f3a;border-radius:0 0 14px 14px;padding:16px 20px;color:#94a3b8;font-size:12px;line-height:1.6">'
			. 'Ви отримали цей лист, бо підписалися на новини магазину <a href="' . esc_url( home_url( '/' ) ) . '" style="color:#e2e8f0">5v.com.ua</a>.'
			. ( $unsub ? ' <a href="' . $unsub . '" style="color:#e2e8f0">Відписатися</a>.' : '' )
			. '</td></tr></table></td></tr></table></body></html>';
	}

	private static function mail( $to, $subj, $html, $unsub ) {
		$h = array( 'Content-Type: text/html; charset=UTF-8', 'From: ' . self::opt( 'from_name' ) . ' <' . get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) ) . '>' );
		if ( $unsub ) {
			$h[] = 'List-Unsubscribe: <' . $unsub . '>';
		}
		return wp_mail( $to, $subj, $html, $h );
	}

	/* ---------------- Адмінка ---------------- */

	public static function admin_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Немає прав' );
		}
		check_admin_referer( 'fvn_mail' );
		$do  = sanitize_key( $_POST['do'] ?? '' ); // phpcs:ignore
		$msg = '';
		if ( 'save' === $do ) {
			$days = array_map( 'intval', (array) ( $_POST['days'] ?? array() ) ); // phpcs:ignore
			update_option( 'fvn_mail', array( 'days' => $days ?: array( 2, 5 ), 'hour' => max( 6, min( 22, (int) $_POST['hour'] ) ), 'products' => max( 0, min( 8, (int) $_POST['products'] ) ), 'checkout' => empty( $_POST['checkout'] ) ? 0 : 1, 'from_name' => sanitize_text_field( wp_unslash( $_POST['from_name'] ?? '' ) ) ), false ); // phpcs:ignore
			$msg = 'Збережено';
		} elseif ( 'test' === $do ) {
			$msg = self::start( true, wp_get_current_user()->user_email );
			$msg = 'Тестовий дайджест надіслано на ' . wp_get_current_user()->user_email;
		} elseif ( 'now' === $do ) {
			$msg = self::start( true );
		} elseif ( 'csv' === $do ) {
			global $wpdb;
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename=5v-subscribers.csv' );
			$out = fopen( 'php://output', 'w' );
			fputcsv( $out, array( 'email', 'name', 'status', 'source', 'created', 'confirmed' ) );
			foreach ( $wpdb->get_results( 'SELECT email,name,status,source,created,confirmed FROM ' . self::t(), ARRAY_N ) as $r ) { // phpcs:ignore
				fputcsv( $out, $r );
			}
			exit;
		}
		set_transient( 'fvn_msg', $msg, 60 );
		wp_safe_redirect( admin_url( 'edit.php?page=fv-news#fvn-mail' ) );
		exit;
	}

	public static function admin_box() {
		global $wpdb;
		self::install();
		$cnt = $wpdb->get_results( 'SELECT status, COUNT(*) n FROM ' . self::t() . ' GROUP BY status', OBJECT_K ); // phpcs:ignore
		$q   = get_option( self::QUEUE );
		$rep = get_option( 'fvn_digest_report' );
		$names = array( 1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Нд' );
		?>
<h2 id="fvn-mail">Підписка й розсилка</h2>
<p>Підписників: <b><?php echo (int) ( $cnt['active']->n ?? 0 ); ?></b> активних · <?php echo (int) ( $cnt['pending']->n ?? 0 ); ?> не підтвердили · <?php echo (int) ( $cnt['unsub']->n ?? 0 ); ?> відписалися.
<?php if ( is_array( $q ) ) : ?> · <b>Іде розсилка: <?php echo (int) $q['sent']; ?> / <?php echo (int) $q['total']; ?></b><?php endif; ?>
<?php if ( $rep ) : ?><br>Останній дайджест: <?php echo esc_html( wp_date( 'd.m H:i', $rep[0] ) . ' — ' . $rep[3] . ' (' . $rep[1] . '/' . $rep[2] . ( $rep[4] ? ', тест' : '' ) . ')' ); ?><?php endif; ?></p>
<p>Форма підписки є під кожною новиною й у рубриці. Шорткод <code>[fvn_subscribe]</code> — щоб поставити її будь-де (напр. на головну або в підвал).</p>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="fvn_mail"><?php wp_nonce_field( 'fvn_mail' ); ?>
	<table class="form-table" role="presentation">
		<tr><th>Дні розсилки</th><td><?php foreach ( $names as $d => $n ) : ?><label style="margin-right:10px"><input type="checkbox" name="days[]" value="<?php echo (int) $d; ?>" <?php checked( in_array( $d, (array) self::opt( 'days' ), false ) ); ?>> <?php echo esc_html( $n ); ?></label><?php endforeach; ?> о <input type="number" name="hour" min="6" max="22" value="<?php echo (int) self::opt( 'hour' ); ?>" style="width:60px">:00 <span class="description">(якщо з минулого дайджесту не було нових статей — лист не йде)</span></td></tr>
		<tr><th>Товари в листі</th><td><input type="number" name="products" min="0" max="8" value="<?php echo (int) self::opt( 'products' ); ?>" style="width:60px"> новинок магазину в наявності</td></tr>
		<tr><th>Чекаут</th><td><label><input type="checkbox" name="checkout" value="1" <?php checked( self::opt( 'checkout' ) ); ?>> галочка «Надсилати мені новини…» при оформленні замовлення</label></td></tr>
		<tr><th>Відправник</th><td><input name="from_name" value="<?php echo esc_attr( self::opt( 'from_name' ) ); ?>" class="regular-text"></td></tr>
	</table>
	<p><button class="button button-primary" name="do" value="save">Зберегти</button>
	<button class="button" name="do" value="test">Надіслати тест мені</button>
	<button class="button" name="do" value="now" onclick="return confirm('Надіслати дайджест усім активним підписникам зараз?')">Розіслати зараз</button>
	<button class="button" name="do" value="csv">Експорт CSV</button></p>
</form>
		<?php
	}
}
