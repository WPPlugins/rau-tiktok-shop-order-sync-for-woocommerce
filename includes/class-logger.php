<?php
/**
 * Sync logger.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Log storage and queries.
 */
class Logger {

	const LEVEL_INFO    = 'info';
	const LEVEL_SUCCESS = 'success';
	const LEVEL_WARNING = 'warning';
	const LEVEL_ERROR   = 'error';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'rau_tos_log';
	}

	/**
	 * Install/upgrade the table.
	 *
	 * @return void
	 */
	public static function install_table() {
		global $wpdb;
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			level VARCHAR(20) NOT NULL DEFAULT 'info',
			context VARCHAR(40) NOT NULL DEFAULT '',
			message TEXT NULL,
			reference VARCHAR(100) NOT NULL DEFAULT '',
			order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			detail LONGTEXT NULL,
			PRIMARY KEY (id),
			KEY created_at (created_at),
			KEY level (level),
			KEY context (context),
			KEY reference (reference)
		) {$collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( 'rau_tos_db_version', RAU_TOS_VERSION, false );
	}

	/**
	 * Write an entry.
	 *
	 * @param string $level   Level.
	 * @param string $context Context.
	 * @param string $message Message.
	 * @param array  $args    Extra.
	 * @return void
	 */
	public static function log( $level, $context, $message, array $args = array() ) {
		global $wpdb;

		$detail = isset( $args['detail'] ) ? $args['detail'] : null;
		if ( is_array( $detail ) || is_object( $detail ) ) {
			$detail = wp_json_encode( self::redact( (array) $detail ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::table(),
			array(
				'created_at' => current_time( 'mysql' ),
				'level'      => substr( (string) $level, 0, 20 ),
				'context'    => substr( (string) $context, 0, 40 ),
				'message'    => (string) $message,
				'reference'  => isset( $args['reference'] ) ? substr( (string) $args['reference'], 0, 100 ) : '',
				'order_id'   => isset( $args['order_id'] ) ? (int) $args['order_id'] : 0,
				'detail'     => $detail,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
	}

	/** @see log() */
	public static function info( $context, $message, array $args = array() ) {
		self::log( self::LEVEL_INFO, $context, $message, $args );
	}

	/** @see log() */
	public static function success( $context, $message, array $args = array() ) {
		self::log( self::LEVEL_SUCCESS, $context, $message, $args );
	}

	/** @see log() */
	public static function warning( $context, $message, array $args = array() ) {
		self::log( self::LEVEL_WARNING, $context, $message, $args );
	}

	/** @see log() */
	public static function error( $context, $message, array $args = array() ) {
		self::log( self::LEVEL_ERROR, $context, $message, $args );
		Settings::update( array( 'last_error' => gmdate( 'c' ) . ' — ' . $message ) );
	}

	/**
	 * Keep secrets out of the log.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	protected static function redact( array $data ) {
		array_walk_recursive(
			$data,
			function ( &$value, $key ) {
				if ( is_string( $key ) && preg_match( '/(app_secret|access_token|refresh_token|sign|shop_cipher|secret)/i', $key ) ) {
					$value = '***redacted***';
				}
				if ( is_string( $value ) ) {
					$value = preg_replace( '/(app_secret|access_token|refresh_token|sign|shop_cipher)=[^&\s"]+/i', '$1=***redacted***', $value );
				}
			}
		);
		return $data;
	}

	/**
	 * Query entries.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$args = wp_parse_args(
			$args,
			array(
				'level'   => '',
				'context' => '',
				'limit'   => 50,
				'offset'  => 0,
			)
		);

		$level   = (string) $args['level'];
		$context = (string) $args['context'];
		$limit   = (int) $args['limit'];
		$offset  = (int) $args['offset'];

		// Each branch is a complete $wpdb->prepare() call with literal placeholders,
		// so no part of the statement is ever interpolated from user input.
		if ( '' !== $level && '' !== $context ) {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}rau_tos_log WHERE level = %s AND context = %s ORDER BY id DESC LIMIT %d OFFSET %d",
				$level,
				$context,
				$limit,
				$offset
			);
		} elseif ( '' !== $level ) {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}rau_tos_log WHERE level = %s ORDER BY id DESC LIMIT %d OFFSET %d",
				$level,
				$limit,
				$offset
			);
		} elseif ( '' !== $context ) {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}rau_tos_log WHERE context = %s ORDER BY id DESC LIMIT %d OFFSET %d",
				$context,
				$limit,
				$offset
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}rau_tos_log ORDER BY id DESC LIMIT %d OFFSET %d",
				$limit,
				$offset
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the return value of $wpdb->prepare() in every branch above; custom log table.
		return $wpdb->get_results( $sql );
	}

	/**
	 * Count by level.
	 *
	 * @param string $level Level.
	 * @param int    $days  Days.
	 * @return int
	 */
	public static function count_recent( $level, $days = 1 ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom log table; name is built from $wpdb->prefix, SQL fragments are literals defined above, and all values go through $wpdb->prepare().
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}rau_tos_log WHERE level = %s AND created_at >= %s", $level, $since ) );
	}

	/**
	 * Prune old rows.
	 *
	 * @return int
	 */
	public static function prune() {
		global $wpdb;
		/**
		 * Filter how many days of sync log to keep.
		 *
		 * @param int $days Retention in days.
		 */
		$days   = (int) apply_filters( 'rau_tos_log_retention_days', RAU_TOS_LOG_RETENTION_DAYS );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, $days ) * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom log table; name is built from $wpdb->prefix, SQL fragments are literals defined above, and all values go through $wpdb->prepare().
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}rau_tos_log WHERE created_at < %s", $cutoff ) );
	}

	/**
	 * Empty the log.
	 *
	 * @return void
	 */
	public static function clear() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom log table; name is built from $wpdb->prefix, SQL fragments are literals defined above, and all values go through $wpdb->prepare().
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}rau_tos_log" );
	}
}
