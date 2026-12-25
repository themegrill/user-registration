<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Handles log entries by writing to a file.
 *
 * @class           UR_Log_Handler_File
 * @since           1.0.5
 * @package         UserRegistration/Classes/Log_Handlers
 */
class UR_Log_Handler_File extends UR_Log_Handler {

	/**
	 * First line of every log file. Stops the web server printing it and PHP parsing what follows.
	 *
	 * @var string
	 */
	const GUARD = "<?php exit; __halt_compiler();\n";

	/**
	 * Stores open file handles.
	 *
	 * @var array
	 */
	protected $handles = array();

	/**
	 * File size limit for log files in bytes.
	 *
	 * @var int
	 */
	protected $log_size_limit;

	/**
	 * Cache logs that could not be written.
	 *
	 * If a log is written too early in the request, pluggable functions may be unavailable. These
	 * logs will be cached and written on 'plugins_loaded' action.
	 *
	 * @var array
	 */
	protected $cached_logs = array();

	/**
	 * Constructor for the logger.
	 *
	 * @param int $log_size_limit Optional. Size limit for log files. Default 5mb.
	 */
	public function __construct( $log_size_limit = null ) {

		if ( null === $log_size_limit ) {
			$log_size_limit = 5 * 1024 * 1024;
		}

		$this->log_size_limit = $log_size_limit;

		add_action( 'plugins_loaded', array( $this, 'write_cached_logs' ) );
	}

	/**
	 * Destructor.
	 *
	 * Cleans up open file handles.
	 */
	public function __destruct() {
		foreach ( $this->handles as $handle ) {
			if ( is_resource( $handle ) ) {
				fclose( $handle );
			}
		}
	}

	/**
	 * Handle a log entry.
	 *
	 * @param int    $timestamp Log timestamp.
	 * @param string $level     emergency|alert|critical|error|warning|notice|info|debug
	 * @param string $message   Log message.
	 * @param array  $context   {
	 *                          Additional information for log handlers.
	 *
	 * @type string  $source    Optional. Determines log file to write to. Default 'log'.
	 * @type bool    $_legacy   Optional. Default false. True to use outdated log format
	 *         originally used in deprecated UR_Logger::add calls.
	 * }
	 *
	 * @return bool False if value was not handled and true if value was handled.
	 */
	public function handle( $timestamp, $level, $message, $context ) {

		if ( isset( $context['source'] ) && $context['source'] ) {
			$handle = $context['source'];
		} else {
			$handle = 'log';
		}

		$entry = self::mask_emails( self::format_entry( $timestamp, $level, $message, $context ) );

		return $this->add( $entry, $handle );
	}

	/**
	 * Builds a log entry text from timestamp, level and message.
	 *
	 * @param int    $timestamp Log timestamp.
	 * @param string $level     emergency|alert|critical|error|warning|notice|info|debug
	 * @param string $message   Log message.
	 * @param array  $context   Additional information for log handlers.
	 *
	 * @return string Formatted log entry.
	 */
	protected static function format_entry( $timestamp, $level, $message, $context ) {

		if ( isset( $context['_legacy'] ) && true === $context['_legacy'] ) {
			if ( isset( $context['source'] ) && $context['source'] ) {
				$handle = $context['source'];
			} else {
				$handle = 'log';
			}
			$message = apply_filters( 'user_registration_logger_add_message', $message, $handle );
			$time    = date_i18n( 'm-d-Y @ H:i:s' );
			$entry   = "{$time} - {$message}";
		} else {
			$entry = parent::format_entry( $timestamp, $level, $message, $context );
		}

		return $entry;
	}

	/**
	 * Open log file for writing.
	 *
	 * @param string $handle Log handle.
	 * @param string $mode   Optional. File mode. Default 'a'.
	 *
	 * @return bool Success.
	 */
	protected function open( $handle, $mode = 'a' ) {
		if ( $this->is_open( $handle ) ) {
			return true;
		}

		$file = self::get_log_file_path( $handle );

		if ( $file ) {
			if ( ! file_exists( $file ) ) {
				$temphandle = @fopen( $file, 'w+' );
				if ($temphandle !== false) {
					@fclose( $temphandle );

					if ( defined( 'FS_CHMOD_FILE' ) ) {
						@chmod( $file, FS_CHMOD_FILE );
					}
				}
			}

			if ( $resource = @fopen( $file, $mode ) ) {
				$this->handles[ $handle ] = $resource;

				$stat = fstat( $resource );
				if ( 0 === $stat['size'] && 'r' !== $mode ) {
					fwrite( $resource, self::GUARD ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fwrite
				}

				return true;
			}
		}

		return false;
	}

	/**
	 * Check if a handle is open.
	 *
	 * @param string $handle Log handle.
	 *
	 * @return bool True if $handle is open.
	 */
	protected function is_open( $handle ) {
		return array_key_exists( $handle, $this->handles ) && is_resource( $this->handles[ $handle ] );
	}

	/**
	 * Close a handle.
	 *
	 * @param string $handle Handle.
	 *
	 * @return bool success
	 */
	protected function close( $handle ) {
		$result = false;

		if ( $this->is_open( $handle ) ) {
			$result = fclose( $this->handles[ $handle ] );
			unset( $this->handles[ $handle ] );
		}

		return $result;
	}

	/**
	 * Add a log entry to chosen file.
	 *
	 * @param string $entry  Log entry text.
	 * @param string $handle Log entry handle.
	 *
	 * @return bool True if write was successful.
	 */
	protected function add( $entry, $handle ) {
		$result = false;

		if ( $this->should_rotate( $handle ) ) {
			$this->log_rotate( $handle );
		}

		if ( $this->open( $handle ) && is_resource( $this->handles[ $handle ] ) ) {
			$result = fwrite( $this->handles[ $handle ], $entry . PHP_EOL );
		} else {
			$this->cache_log( $entry, $handle );
		}

		return false !== $result;
	}

	/**
	 * Clear entries from chosen file.
	 *
	 * @param string $handle Handle.
	 *
	 * @return bool
	 */
	public function clear( $handle ) {
		$result = false;

		// Close the file if it's already open.
		$this->close( $handle );

		/**
		 * $this->open( $handle, 'w' ) == Open the file for writing only. Place the file pointer at
		 * the beginning of the file, and truncate the file to zero length.
		 */
		if ( $this->open( $handle, 'w' ) && is_resource( $this->handles[ $handle ] ) ) {
			$result = true;
		}

		do_action( 'user_registration_log_clear', $handle );

		return $result;
	}

	/**
	 * Remove/delete the chosen file.
	 *
	 * @param string $handle Handle.
	 *
	 * @return bool
	 */
	public function remove( $handle ) {
		$removed = false;
		$logs    = $this->get_log_files();
		$handle  = sanitize_title( $handle );

		if ( isset( $logs[ $handle ] ) && $logs[ $handle ] ) {
			$file = realpath( trailingslashit( UR_LOG_DIR ) . $logs[ $handle ] );
			if ( 0 === stripos( $file, realpath( trailingslashit( UR_LOG_DIR ) ) ) && is_file( $file ) && is_writable( $file ) ) { // phpcs:ignore WordPress.VIP.FileSystemWritesDisallow.file_ops_is_writable
				$this->close( $file ); // Close first to be certain no processes keep it alive after it is unlinked.
				$removed = unlink( $file ); // phpcs:ignore WordPress.VIP.FileSystemWritesDisallow.file_ops_unlink
			}
			do_action( 'user_registration_log_remove', $handle, $removed );
		}
		return $removed;
	}

	/**
	 * Remove/delete all log files.
	 *
	 * @return bool
	 */
	public function remove_all() {
		$removed = false;
		$logs    = $this->get_log_files();

		if ( count( $logs ) ) {
			foreach ( $logs as $key => $log ) {
				$file = realpath( trailingslashit( UR_LOG_DIR ) . $log );
				if ( 0 === stripos( $file, realpath( trailingslashit( UR_LOG_DIR ) ) ) && is_file( $file ) && is_writable( $file ) ) { // phpcs:ignore WordPress.VIP.FileSystemWritesDisallow.file_ops_is_writable
					$this->close( $file ); // Close first to be certain no processes keep it alive after it is unlinked.
					$removed = unlink( $file ); // phpcs:ignore WordPress.VIP.FileSystemWritesDisallow.file_ops_unlink
				}
			}
		}
		return $removed;
	}

	/**
	 * Get all log files in the log directory.
	 *
	 * @since 1.6.2
	 * @return array
	 */
	public static function get_log_files() {
		$files  = @scandir( UR_LOG_DIR ); // @codingStandardsIgnoreLine.
		$result = array();

		if ( ! empty( $files ) ) {
			foreach ( $files as $key => $value ) {
				if ( ! in_array( $value, array( '.', '..' ), true ) ) {
					if ( ! is_dir( $value ) && strstr( $value, '.log' ) ) {
						$result[ sanitize_title( $value ) ] = $value;
					}
				}
			}
		}

		return $result;
	}

	/**
	 * Check if log file should be rotated.
	 *
	 * Compares the size of the log file to determine whether it is over the size limit.
	 *
	 * @param string $handle Log handle.
	 *
	 * @return bool True if if should be rotated.
	 */
	protected function should_rotate( $handle ) {
		$file = self::get_log_file_path( $handle );
		if ( $file ) {
			if ( $this->is_open( $handle ) ) {
				$file_stat = fstat( $this->handles[ $handle ] );

				return $file_stat['size'] > $this->log_size_limit;
			} elseif ( file_exists( $file ) ) {
				return filesize( $file ) > $this->log_size_limit;
			} else {
				return false;
			}
		} else {
			return false;
		}
	}

	/**
	 * Rotate log files.
	 *
	 * Logs are rotatated by prepending '.x' to the '.log' suffix.
	 * The current log plus 10 historical logs are maintained.
	 * For example:
	 *     base.9.log -> [ REMOVED ]
	 *     base.8.log -> base.9.log
	 *     ...
	 *     base.0.log -> base.1.log
	 *     base.log   -> base.0.log
	 *
	 * @param string $handle Log handle.
	 */
	protected function log_rotate( $handle ) {
		for ( $i = 8; $i >= 0; $i-- ) {
			$this->increment_log_infix( $handle, $i );
		}
		$this->increment_log_infix( $handle );
	}

	/**
	 * Increment a log file suffix.
	 *
	 * @param string   $handle Log handle.
	 * @param null|int $number Optional. Default null. Log suffix number to be incremented.
	 *
	 * @return bool True if increment was successful, otherwise false.
	 */
	protected function increment_log_infix( $handle, $number = null ) {
		if ( null === $number ) {
			$suffix      = '';
			$next_suffix = '.0';
		} else {
			$suffix      = '.' . $number;
			$next_suffix = '.' . ( $number + 1 );
		}

		$rename_from = self::get_log_file_path( "{$handle}{$suffix}" );
		$rename_to   = self::get_log_file_path( "{$handle}{$next_suffix}" );

		if ( $this->is_open( $rename_from ) ) {
			$this->close( $rename_from );
		}

		if ( is_writable( $rename_from ) ) {
			return rename( $rename_from, $rename_to );
		} else {
			return false;
		}
	}

	/**
	 * Get a log file path.
	 *
	 * @param string $handle Log name.
	 *
	 * @return bool|string The log file path or false if path cannot be determined.
	 */
	public static function get_log_file_path( $handle ) {
		if ( function_exists( 'wp_hash' ) ) {
			return trailingslashit( UR_LOG_DIR ) . sanitize_file_name( $handle . '-' . wp_hash( $handle ) . '.log' ) . '.php';
		} else {
			ur_doing_it_wrong( __METHOD__, __( 'This method should not be called before plugins_loaded.', 'user-registration' ), '3.0' );

			return false;
		}
	}

	/**
	 * Hide all but the first character of the name in any email address.
	 *
	 * @since x.x.x
	 *
	 * @param string $entry Log entry text.
	 *
	 * @return string
	 */
	public static function mask_emails( $entry ) {
		/**
		 * Filters whether email addresses are masked in log files.
		 *
		 * @since x.x.x
		 *
		 * @param bool $mask Default true.
		 */
		if ( ! apply_filters( 'user_registration_log_mask_emails', true ) ) {
			return $entry;
		}

		$masked = preg_replace( '/([a-z0-9])(?:[a-z0-9._+\-]|%[0-9a-f]{2})*(@|%40)([a-z0-9\-]+(?:\.[a-z0-9\-]+)*\.[a-z]{2,})/i', '$1***$2$3', $entry );

		return null === $masked ? $entry : $masked;
	}

	/**
	 * Move plain .log files left by earlier versions behind the PHP guard.
	 *
	 * @since x.x.x
	 */
	public static function protect_existing_logs() {
		if ( get_option( 'user_registration_log_files_protected' ) ) {
			return;
		}

		$files = is_dir( UR_LOG_DIR ) ? scandir( UR_LOG_DIR ) : array();
		$done  = true;

		foreach ( (array) $files as $file ) {
			if ( preg_match( '/-[0-9a-f]{32}\.log$/', $file ) && ! self::move_behind_guard( trailingslashit( UR_LOG_DIR ) . $file ) ) {
				$done = false;
			}
		}

		if ( $done ) {
			update_option( 'user_registration_log_files_protected', 1 );
		}
	}

	/**
	 * Append a plain log to its guarded file, then delete it.
	 *
	 * @since x.x.x
	 *
	 * @param string $old Path of the plain log file.
	 *
	 * @return bool False when it should be tried again.
	 */
	private static function move_behind_guard( $old ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Locking and appending have no WP_Filesystem equivalent.
		$source = @fopen( $old, 'r+' );

		if ( ! $source ) {
			return ! file_exists( $old );
		}

		// One request moves a file, so its entries are not added twice.
		if ( ! flock( $source, LOCK_EX | LOCK_NB ) ) {
			fclose( $source );
			return false;
		}

		clearstatcache( true, $old );
		$moved = ! file_exists( $old );

		if ( ! $moved ) {
			$content = stream_get_contents( $source );
			// Append mode never overwrites what other requests are writing to the new file.
			$target = false === $content ? false : @fopen( $old . '.php', 'a' );

			if ( $target ) {
				$stat = fstat( $target );

				if ( 0 === $stat['size'] ) {
					$content = self::GUARD . $content;
				}

				$moved = strlen( $content ) === fwrite( $target, $content );
				fclose( $target );
			}

			if ( $moved ) {
				wp_delete_file( $old );
			}
		}

		flock( $source, LOCK_UN );
		fclose( $source );
		// phpcs:enable

		return $moved;
	}

	/**
	 * Cache log to write later.
	 *
	 * @param string $entry  Log entry text.
	 * @param string $handle Log entry handle.
	 */
	protected function cache_log( $entry, $handle ) {
		$this->cached_logs[] = array(
			'entry'  => $entry,
			'handle' => $handle,
		);
	}

	/**
	 * Write cached logs.
	 */
	public function write_cached_logs() {
		foreach ( $this->cached_logs as $log ) {
			$this->add( $log['entry'], $log['handle'] );
		}
	}


	/**
	 * Delete all logs older than a defined timestamp.
	 *
	 * @since 1.6.2
	 * @param integer $timestamp Timestamp to delete logs before.
	 */
	public static function delete_logs_before_timestamp( $timestamp = 0 ) {
		if ( ! $timestamp ) {
			return;
		}

		$log_files = self::get_log_files();

		foreach ( $log_files as $log_file ) {
			$last_modified = filemtime( trailingslashit( UR_LOG_DIR ) . $log_file );

			if ( $last_modified < $timestamp ) {
				@unlink( trailingslashit( EVF_LOG_DIR ) . $log_file ); // @codingStandardsIgnoreLine.
			}
		}
	}
}
