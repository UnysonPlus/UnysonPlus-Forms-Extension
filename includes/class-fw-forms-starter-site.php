<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * The form currency in a Starter Site: a template whose pages take money through a form (a donation
 * form, a booking deposit, a product order) brings its currency, so "£3" stays "£3" and does not
 * become "$3" on the new site.
 *
 * Carried only when a page in the package (or a saved form one of them uses) takes a payment or has
 * a money field: Product, Amount or Calculated. Importing sets it only on a site that has taken no
 * form payments yet; a site that already has payments keeps its own currency, and the import says so.
 * Payment keys and the payments themselves never travel.
 */
class FW_Forms_Starter_Site {

	const PAGE_META = 'fw:opt:ext:pb:page-builder:json';

	/** A form that takes money: the payment action switched on, or a money field. */
	const MONEY = '/\\\\*"action_payment\\\\*"\s*:\s*\\\\*"yes|\\\\*"type\\\\*"\s*:\s*\\\\*"(?:amount|product|calculation)\\\\*"/';

	public static function init() {
		add_filter( 'fw_starter_site_parts', array( __CLASS__, '_part' ) );
	}

	/** @internal */
	public static function _part( $parts ) {
		$parts['forms'] = array(
			'extension' => 'forms',
			'label'     => __( 'the form currency', 'fw' ),
			'export'    => array( __CLASS__, 'export' ),
			'import'    => array( __CLASS__, 'import' ),
			'describe'  => array( __CLASS__, 'describe' ),
			'terms'     => array(),
		);
		return $parts;
	}

	/**
	 * @param array $ctx { page: fn( $id ) => key, need: fn( $slug ) }
	 *
	 * @return array [] when no page in the package takes money through a form.
	 */
	public static function export( array $ctx ) {
		return self::package_takes_money( $ctx ) ? array( 'currency' => FW_Forms_Money::currency() ) : array();
	}

	/** Does a page in the package, or a saved form it uses, take money? */
	private static function package_takes_money( array $ctx ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND ( meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s )",
			self::PAGE_META, '%action_payment%', '%amount%', '%product%', '%library_form%'
		) );
		foreach ( (array) $rows as $r ) {
			if ( '' === (string) call_user_func( $ctx['page'], (int) $r->post_id ) ) {
				continue;
			}
			if ( preg_match( self::MONEY, (string) $r->meta_value ) ) {
				return true;
			}
			// A saved form placed on the page: look inside it.
			if ( preg_match_all( '/\\\\*"library_form\\\\*"\s*:\s*\\\\*"?(\d+)/', (string) $r->meta_value, $m ) ) {
				foreach ( array_unique( array_map( 'intval', $m[1] ) ) as $fid ) {
					if ( $fid && self::form_takes_money( $fid ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	private static function form_takes_money( $id ) {
		if ( ! class_exists( 'FW_Forms_Library' ) || FW_Forms_Library::POST_TYPE !== get_post_type( $id ) ) {
			return false;
		}
		$text = (string) get_post_field( 'post_content', $id );
		foreach ( (array) get_post_meta( $id ) as $values ) {
			foreach ( (array) $values as $v ) {
				$text .= "\n" . (string) $v;
			}
		}
		return (bool) preg_match( self::MONEY, $text );
	}

	/** A currency code Forms offers, or ''. */
	private static function code( $c ) {
		$c = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $c ) );
		return isset( FW_Forms_Money::SYMBOLS[ $c ] ) ? $c : '';
	}

	/** Has this site taken any form payment (any status)? */
	private static function has_payments() {
		global $wpdb;
		$t = FW_Forms_Payments::table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return false;
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** "the form currency (GBP)", with a word when this site keeps its own. */
	public static function describe( array $data ) {
		$code = self::code( $data['currency'] ?? '' );
		if ( '' === $code ) {
			return __( 'the form currency', 'fw' );
		}
		$here = FW_Forms_Money::currency();
		if ( $code !== $here && self::has_payments() ) {
			/* translators: 1: the template's currency, 2: this site's currency */
			return sprintf( __( 'its form currency (%1$s; this site keeps %2$s, as it has taken form payments already)', 'fw' ), $code, $here );
		}
		/* translators: %s: currency code */
		return sprintf( __( 'the form currency (%s)', 'fw' ), $code );
	}

	/**
	 * @return array { options: { name: value before }, warnings }
	 */
	public static function import( array $data, array $ctx ) {
		$code = self::code( $data['currency'] ?? '' );
		$here = FW_Forms_Money::currency();
		if ( '' === $code || $code === $here ) {
			return array();
		}
		if ( self::has_payments() ) {
			return array(
				'warnings' => array(
					/* translators: 1: this site's currency, 2: the template's currency */
					sprintf( __( 'Forms: this site has taken form payments already, so it keeps its currency (%1$s). The template\'s forms were made for %2$s: change it in Forms Settings > Payments if you want.', 'fw' ), $here, $code ),
				),
			);
		}
		$option = 'fw_ext_settings_options:forms';
		$before = get_option( $option, false );
		fw_set_db_ext_settings_option( 'forms', 'payments_currency', $code );
		return array( 'options' => array( $option => $before ) );
	}
}
