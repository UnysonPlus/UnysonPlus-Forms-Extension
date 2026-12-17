<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * A steady id for every Contact Form on a page, and a clean-up of the rows left by the unsteady ones.
 *
 * A form's settings are stored under its id each time it is shown, so the submission can find them. The builder gives a
 * form its id when the page is saved there, but a page written by a script or an import may have none (or the same id
 * twice). The `unique` option then made up a new one on every page view: one more row in the options table per view, and
 * entries, entry limits and the "sent" message that could not be matched to the form.
 *
 * Here such a form gets `page-<post id>-<n>` as the page's layout is read: the same id on every view, kept for good the
 * next time the page is saved. n counts the forms of that page that need one, so changing a form does not change its id.
 */
class FW_Forms_Steady_Ids {
	const ROW_PREFIX = 'fw:ext:cf:fd:';
	const CRON_HOOK  = 'fw_forms_stale_settings_cleanup';
	const SEEN       = 'fw_forms_stale_settings';
	/** How long a leftover row waits: a cached copy of a page may still post to it. */
	const KEEP_DAYS  = 30;

	public static function init() {
		add_filter( 'fw:ext:page-builder:stored-json', array( __CLASS__, '_filter_stored_json' ), 10, 2 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'clean_up' ) );
		add_action( 'admin_init', array( __CLASS__, '_action_schedule' ) );
	}

	/** @internal */
	public static function _action_schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * @internal
	 * @param string $json    The page's saved layout.
	 * @param int    $post_id
	 * @return string
	 */
	public static function _filter_stored_json( $json, $post_id ) {
		if ( ! is_string( $json ) || ( false === strpos( $json, 'contact_form' ) && false === strpos( $json, 'contact-form' ) ) ) {
			return $json;
		}
		$items = json_decode( $json, true );
		if ( ! is_array( $items ) ) {
			return $json;
		}
		$parent = wp_is_post_revision( $post_id ); // a preview or autosave is the same form

		return self::fill( $items, 'page-' . (int) ( $parent ? $parent : $post_id ) . '-' ) ? wp_json_encode( $items ) : $json;
	}

	/**
	 * Give every form without an id, or with one already used earlier in the tree, its own.
	 *
	 * @param array  $items  Builder items, changed in place.
	 * @param string $prefix
	 * @return bool Whether anything changed.
	 */
	public static function fill( array &$items, $prefix ) {
		$taken = array();
		self::collect( $items, $taken );
		$used = array();

		return self::walk( $items, (string) $prefix, $taken, $used );
	}

	private static function form_id( $item ) {
		return isset( $item['atts'] ) && is_array( $item['atts'] ) && isset( $item['atts']['id'] ) && is_string( $item['atts']['id'] ) ? $item['atts']['id'] : '';
	}

	private static function is_form( $item ) {
		return 'contact_form' === ( $item['shortcode'] ?? '' ) || 'contact-form' === ( $item['type'] ?? '' );
	}

	/** Every form id already in the tree, so a new one never repeats it. */
	private static function collect( array $items, array &$taken ) {
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( self::is_form( $item ) ) {
				$taken[ self::form_id( $item ) ] = true;
			}
			if ( ! empty( $item['_items'] ) && is_array( $item['_items'] ) ) {
				self::collect( $item['_items'], $taken );
			}
		}
	}

	private static function walk( array &$items, $prefix, array &$taken, array &$used ) {
		$changed = false;
		foreach ( $items as &$item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( self::is_form( $item ) ) {
				$id = self::form_id( $item );
				if ( '' === $id || isset( $used[ $id ] ) ) {
					$n = 1;
					while ( isset( $taken[ $prefix . $n ] ) ) {
						++$n;
					}
					$id           = $prefix . $n;
					$taken[ $id ] = true;
					$item['atts'] = isset( $item['atts'] ) && is_array( $item['atts'] ) ? $item['atts'] : array();
					$item['atts']['id'] = $id;
					$changed      = true;
				}
				$used[ $id ] = true;
			}
			if ( ! empty( $item['_items'] ) && is_array( $item['_items'] ) ) {
				$changed = self::walk( $item['_items'], $prefix, $taken, $used ) || $changed;
			}
		}
		unset( $item );

		return $changed;
	}

	/**
	 * Whether showing a form should store its settings. Not on an admin screen (saving a page renders it once), on the
	 * Live Editor's Edit canvas, nor when that redraws an element: nobody can submit the form there, and the visitors'
	 * copy must not change before the page is saved.
	 *
	 * @return bool
	 */
	public static function store_on_render() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['fw-live-editor-frame'] ) || isset( $_GET['fw-live-editor'] ) ) {
			return ! current_user_can( 'edit_posts' );
		}
		$action = wp_doing_ajax() && isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
		// phpcs:enable

		return 0 !== strpos( $action, 'fw_live_editor_' );
	}

	/**
	 * Remove the rows the made-up ids left behind. Only rows named by a 32-character random id that no page, setting,
	 * entry or saved draft mentions, and only after they have stayed unmentioned for KEEP_DAYS. A row removed by
	 * mistake does no harm: the form writes it again the next time it is shown.
	 *
	 * @param int|null $now For tests.
	 * @return array { found, waiting, deleted }
	 */
	public static function clean_up( $now = null ) {
		global $wpdb;
		$now  = is_int( $now ) ? $now : time();
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::ROW_PREFIX ) . '%' ) );
		$left = array();
		foreach ( $rows as $name ) {
			$id = substr( $name, strlen( self::ROW_PREFIX ) );
			if ( preg_match( '/^[0-9a-f]{32}$/', $id ) ) {
				$left[ $id ] = true;
			}
		}
		$found = count( $left );
		if ( $found ) {
			self::drop_mentioned( $left );
		}

		$seen    = (array) get_option( self::SEEN, array() );
		$keep    = array();
		$deleted = 0;
		foreach ( array_keys( $left ) as $id ) {
			$id    = (string) $id;
			$since = isset( $seen[ $id ] ) ? (int) $seen[ $id ] : $now;
			if ( $now - $since >= self::KEEP_DAYS * DAY_IN_SECONDS ) {
				delete_option( self::ROW_PREFIX . $id );
				++$deleted;
			} else {
				$keep[ $id ] = $since;
			}
		}
		if ( $keep ) {
			update_option( self::SEEN, $keep, false );
		} else {
			delete_option( self::SEEN );
		}

		return array( 'found' => $found, 'waiting' => count( $keep ), 'deleted' => $deleted );
	}

	/** Take every id that something still refers to out of $left. */
	private static function drop_mentioned( array &$left ) {
		global $wpdb;
		$drop = function ( $text ) use ( &$left ) {
			if ( preg_match_all( '/(?<![0-9a-f])[0-9a-f]{32}(?![0-9a-f])/', (string) $text, $m ) ) {
				foreach ( $m[0] as $id ) {
					unset( $left[ $id ] );
				}
			}
		};

		// Where a form element can be saved: page content, page settings and site settings. One row at a time (pages are big).
		$sources = array(
			array( $wpdb->posts, 'ID', 'post_content', '' ),
			array( $wpdb->postmeta, 'meta_id', 'meta_value', '' ),
			array( $wpdb->options, 'option_id', 'option_value', $wpdb->prepare( ' AND option_name NOT LIKE %s AND option_name <> %s', $wpdb->esc_like( self::ROW_PREFIX ) . '%', self::SEEN ) ),
		);
		foreach ( $sources as list( $table, $key, $column, $and ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL -- table and column names are fixed above, $and is prepared
			$ids = $wpdb->get_col( "SELECT {$key} FROM {$table} WHERE ( {$column} LIKE '%contact\\_form%' OR {$column} LIKE '%contact-form%' ){$and}" );
			foreach ( $ids as $row ) {
				if ( ! $left ) {
					return;
				}
				$drop( $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE {$key} = %d", $row ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}

		// Entries and saved drafts are shown with the form's own labels, which live in the row.
		foreach ( array( 'fw_form_entries', 'fw_form_drafts' ) as $name ) {
			$table = $wpdb->prefix . $name;
			if ( $left && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				foreach ( $wpdb->get_col( "SELECT DISTINCT form_id FROM {$table}" ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL
					unset( $left[ $id ] );
				}
			}
		}
	}
}

FW_Forms_Steady_Ids::init();
