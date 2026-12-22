<?php
defined( 'ABSPATH' ) || exit;

/** Дрібні SEO-виправлення магазину, знайдені під час аудиту 22.12 (тимчасово тут; згодом переїдуть у 5V Storefront). */
class FVN_Fixes {
	public static function init() {
		add_filter( 'wpseo_robots', array( __CLASS__, 'robots' ), 30 );
		add_filter( 'wpseo_title', array( __CLASS__, 'title' ), 60 );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'title' ), 120 );
		add_filter( 'wpseo_metadesc', array( __CLASS__, 'desc' ), 40 );
		add_filter( 'gettext', array( __CLASS__, 'text' ), 30, 2 );
	}

	/** Кошик, оформлення, кабінет і порожні старі записи — не для Google. */
	public static function robots( $r ) {
		if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
			return 'noindex, follow';
		}
		if ( is_singular( 'post' ) && ! get_post_meta( get_the_ID(), '_fvn_path', true ) && mb_strlen( wp_strip_all_tags( (string) get_post_field( 'post_content', get_the_ID() ) ) ) < 300 ) {
			return 'noindex, follow';
		}
		return $r;
	}

	public static function title( $t ) {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return 'Кошик | 5V';
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return 'Оформлення замовлення | 5V';
		}
		if ( is_category( FVN::cat_id() ) ) {
			return 'Новини електроніки — чипи, модулі, інструменти, гаджети | 5V' . ( is_paged() ? ' — стор. ' . (int) get_query_var( 'paged' ) : '' );
		}
		return $t;
	}

	public static function desc( $d ) {
		if ( '' !== trim( (string) $d ) ) {
			return $d;
		}
		if ( is_front_page() ) {
			return '5 вольт — інтернет-магазин електроніки: модулі ESP32 та Arduino, DC-DC перетворювачі, мультиметри, паяльники, запчастини для ремонту ТВ. Доставка Новою Поштою по Україні.';
		}
		if ( is_category( FVN::cat_id() ) ) {
			return 'Щоденні новини електроніки українською: нові мікроконтролери й модулі, зарядки та акумулятори, інструменти для ремонту. Розбори з висновками для майстрів і покупців.';
		}
		if ( is_page() ) {
			$m = array(
				'kontakty'           => 'Контакти магазину 5V: телефон, Viber, Telegram, e-mail і графік роботи. Допоможемо підібрати модуль чи запчастину й швидко відправимо Новою Поштою.',
				'dostavka-i-oplata'  => 'Доставка й оплата в 5V: Нова Пошта (відділення, поштомат, кур\'єр), Укрпошта, оплата при отриманні, карткою онлайн або на рахунок. Відправка протягом доби.',
				'povernennya-ta-obmin' => 'Повернення та обмін товарів у 5V: 14 днів за законом, просте повернення Новою Поштою. Умови, строки та порядок дій.',
			);
			$s = get_post_field( 'post_name', get_queried_object_id() );
			if ( isset( $m[ $s ] ) ) {
				return $m[ $s ];
			}
		}
		return $d;
	}

	public static function text( $t, $text ) {
		if ( $t === $text && ( 'Brand' === $text || 'Brands' === $text ) && ! is_admin() ) {
			return 'Brand' === $text ? 'Бренд' : 'Бренди';
		}
		return $t;
	}
}
