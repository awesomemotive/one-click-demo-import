<?php
/**
 * Guard rails for the data that comes from import files.
 *
 * @package ocdi
 */

namespace OCDI;

/**
 * Decides which option names, theme mods, meta keys and values an import file may write,
 * and authenticates the import state that is kept between the import AJAX calls.
 *
 * Import files are data. Some WordPress storage keys are not: they decide which code is
 * loaded, which files are touched, what runs on a schedule or what is printed without
 * escaping. An import file must never be able to write those.
 *
 * @since 3.4.2
 */
class ImportGuard {
	/**
	 * The key that holds the signature in the stored import state.
	 *
	 * @since 3.4.2
	 *
	 * @var string
	 */
	const STATE_SIGNATURE_KEY = 'ocdi_state_signature';

	/**
	 * How deep the imported values are checked for objects.
	 *
	 * @since 3.4.2
	 *
	 * @var int
	 */
	const MAX_DEPTH = 100;

	/**
	 * Can this option be written by the customizer import file?
	 *
	 * @since 3.4.2
	 *
	 * @param string|int $option_key   The option name (customizer setting ID) from the import file.
	 * @param mixed      $option_value The option value from the import file.
	 *
	 * @return bool
	 */
	public static function is_option_importable( $option_key, $option_value = null ) {
		$allowed = ! self::is_reserved_option_name( $option_key );

		/**
		 * Filter whether an option from the customizer import file can be imported.
		 *
		 * WordPress core options that control code loading, the filesystem layout, scheduled
		 * events, updates, users, roles and secrets, cached data (transients), widgets and
		 * theme mod storage are not importable by default.
		 *
		 * This filter can also be used to only import the options from a list (an allow-list).
		 *
		 * @since 3.4.2
		 *
		 * @param bool       $allowed      Whether the option can be imported.
		 * @param string|int $option_key   The option name (customizer setting ID).
		 * @param mixed      $option_value The option value.
		 */
		return (bool) Helpers::apply_filters( 'ocdi/customizer_import_option_allowed', $allowed, $option_key, $option_value );
	}

	/**
	 * Can this theme mod be written by the customizer import file?
	 *
	 * @since 3.4.2
	 *
	 * @param string|int $mod_key   The theme mod name from the import file.
	 * @param mixed      $mod_value The theme mod value from the import file.
	 *
	 * @return bool
	 */
	public static function is_theme_mod_importable( $mod_key, $mod_value = null ) {
		$allowed = true;

		// This mod is a pointer to the post that holds the "Additional CSS" of the site.
		// The ID in the import file belongs to the site the demo was exported from.
		if ( 'custom_css_post_id' === (string) $mod_key ) {
			$allowed = self::is_valid_custom_css_post_id( $mod_value );
		}

		/**
		 * Filter whether a theme mod from the customizer import file can be imported.
		 *
		 * @since 3.4.2
		 *
		 * @param bool       $allowed   Whether the theme mod can be imported.
		 * @param string|int $mod_key   The theme mod name.
		 * @param mixed      $mod_value The theme mod value.
		 */
		return (bool) Helpers::apply_filters( 'ocdi/customizer_import_theme_mod_allowed', $allowed, $mod_key, $mod_value );
	}

	/**
	 * Is the option name reserved, so that an import file must not write it?
	 *
	 * @since 3.4.2
	 *
	 * @param string|int $option_key The option name (customizer setting ID) from the import file.
	 *
	 * @return bool
	 */
	public static function is_reserved_option_name( $option_key ) {
		if ( ! is_string( $option_key ) && ! is_int( $option_key ) ) {
			return true;
		}

		$name = self::get_option_base_name( $option_key );

		// Option names are plain ASCII. Everything else is refused, because the database
		// compares the option names case-insensitively and, depending on its collation,
		// ignores accents and control characters. Such a name could address a reserved row.
		if ( '' === $name || ! preg_match( '/^[\x20-\x7e]+$/', $name ) ) {
			return true;
		}

		if ( in_array( $name, self::get_reserved_option_names(), true ) ) {
			return true;
		}

		foreach ( self::get_reserved_option_prefixes() as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}

		foreach ( self::get_reserved_option_suffixes() as $suffix ) {
			if ( substr( $name, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Is the value a valid pointer to the "Additional CSS" post of the active theme?
	 *
	 * @since 3.4.2
	 *
	 * @param mixed $post_id The `custom_css_post_id` theme mod value.
	 *
	 * @return bool
	 */
	public static function is_valid_custom_css_post_id( $post_id ) {
		if ( ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
			return false;
		}

		$post = get_post( (int) $post_id );

		return $post instanceof \WP_Post &&
			'custom_css' === $post->post_type &&
			sanitize_title( get_stylesheet() ) === $post->post_name;
	}

	/**
	 * Can this meta key be written by the content import file?
	 *
	 * The refused keys are WordPress internals: caches that are printed as they are stored,
	 * file paths that are deleted together with the post and the importer's own markers.
	 *
	 * @since 3.4.2
	 *
	 * @param string $meta_key  The meta key from the import file.
	 * @param string $meta_type The type of the object the meta belongs to: `post`, `term` or `comment`.
	 *
	 * @return bool
	 */
	public static function is_meta_key_importable( $meta_key, $meta_type = 'post' ) {
		$key     = strtolower( (string) $meta_key );
		$allowed = ! in_array( $key, array( '_wp_attachment_backup_sizes', '_wp_font_face_file' ), true );

		if ( $allowed ) {
			foreach ( array( '_oembed_', '_wp_trash_meta_', '_wp_suggested_', '_wxr_import_' ) as $prefix ) {
				if ( 0 === strpos( $key, $prefix ) ) {
					$allowed = false;
					break;
				}
			}
		}

		/**
		 * Filter whether a meta key from the content import file can be imported.
		 *
		 * @since 3.4.2
		 *
		 * @param bool   $allowed   Whether the meta key can be imported.
		 * @param string $meta_key  The meta key.
		 * @param string $meta_type The type of the object the meta belongs to: `post`, `term` or `comment`.
		 */
		return (bool) Helpers::apply_filters( 'ocdi/import_meta_key_allowed', $allowed, $meta_key, $meta_type );
	}

	/**
	 * Is the raw meta value safe to be unserialized by the content importer?
	 *
	 * The content importer unserializes the meta values. Only values made of scalars,
	 * arrays and `stdClass` objects are let through.
	 *
	 * @since 3.4.2
	 *
	 * @param mixed $meta_value The raw meta value from the import file.
	 *
	 * @return bool
	 */
	public static function is_meta_value_importable( $meta_value ) {
		if ( ! is_string( $meta_value ) || ! is_serialized( $meta_value ) ) {
			return true;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		$value = @unserialize( trim( $meta_value ), array( 'allowed_classes' => array( 'stdClass' ) ) );

		return ! self::contains_disallowed_object( $value );
	}

	/**
	 * Does the value hold an object that is not a plain `stdClass` object?
	 *
	 * This includes the `__PHP_Incomplete_Class` placeholders that `unserialize()` creates
	 * for refused classes. PHP stores them back under their original class name.
	 *
	 * @since 3.4.2
	 *
	 * @param mixed $value The value to check.
	 * @param int   $depth The current nesting level. Used internally.
	 *
	 * @return bool
	 */
	public static function contains_disallowed_object( $value, $depth = 0 ) {
		// Values that are nested this deep (or reference themselves) are not checked any further.
		if ( $depth > self::MAX_DEPTH ) {
			return true;
		}

		if ( is_object( $value ) ) {
			if ( 'stdClass' !== get_class( $value ) ) {
				return true;
			}

			$value = get_object_vars( $value );
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::contains_disallowed_object( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Does the value hold any object?
	 *
	 * @since 3.4.2
	 *
	 * @param mixed $value The value to check.
	 * @param int   $depth The current nesting level. Used internally.
	 *
	 * @return bool
	 */
	public static function contains_object( $value, $depth = 0 ) {
		// Values that are nested this deep (or reference themselves) are not checked any further.
		if ( is_object( $value ) || $depth > self::MAX_DEPTH ) {
			return true;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::contains_object( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Remove the items that hold objects other than plain `stdClass` objects.
	 *
	 * @since 3.4.2
	 *
	 * @param array $values  The values to check.
	 * @param array $removed The keys of the removed items are added to this array.
	 *
	 * @return array
	 */
	public static function remove_values_with_disallowed_objects( $values, &$removed = array() ) {
		foreach ( $values as $key => $value ) {
			if ( self::contains_disallowed_object( $value ) ) {
				$removed[] = $key;
				unset( $values[ $key ] );
			}
		}

		return $values;
	}

	/**
	 * Create the signature for the import state.
	 *
	 * The import state is stored in a transient between the AJAX calls. The signature proves
	 * that the state was written by this plugin, and not planted in the database.
	 *
	 * @since 3.4.2
	 *
	 * @param array $data The import state.
	 *
	 * @return string
	 */
	public static function sign_import_state( $data ) {
		unset( $data[ self::STATE_SIGNATURE_KEY ] );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		return hash_hmac( 'sha256', serialize( $data ), wp_salt( 'nonce' ) );
	}

	/**
	 * Was the import state written by this plugin?
	 *
	 * @since 3.4.2
	 *
	 * @param mixed $data The import state, as read from the transient.
	 *
	 * @return bool
	 */
	public static function is_import_state_authentic( $data ) {
		if (
			! is_array( $data ) ||
			empty( $data[ self::STATE_SIGNATURE_KEY ] ) ||
			! is_string( $data[ self::STATE_SIGNATURE_KEY ] )
		) {
			return false;
		}

		return hash_equals( self::sign_import_state( $data ), $data[ self::STATE_SIGNATURE_KEY ] );
	}

	/**
	 * Can the plugin write its log and import files to this path?
	 *
	 * The plugin only writes logs and downloaded import files (txt, xml, json, dat). It never
	 * needs to write through a stream wrapper, to a hidden file or to a script.
	 *
	 * @since 3.4.2
	 *
	 * @param mixed $file_path The path of the file to write.
	 *
	 * @return bool
	 */
	public static function is_safe_write_path( $file_path ) {
		if ( ! is_string( $file_path ) || '' === $file_path ) {
			return false;
		}

		if ( false !== strpos( $file_path, "\0" ) ) {
			return false;
		}

		// Stream wrappers are only used, if the uploads directory itself is on one (like s3://).
		if ( false !== strpos( $file_path, '://' ) && ! self::is_in_uploads_stream( $file_path ) ) {
			return false;
		}

		$file_name = strtolower( wp_basename( $file_path ) );

		if ( '' === $file_name || '.' === $file_name[0] ) {
			return false;
		}

		// Check all extensions, not only the last one (file.php.txt).
		$extensions = explode( '.', $file_name );
		array_shift( $extensions );

		foreach ( $extensions as $extension ) {
			// Only the leading letters and numbers count (file.php::$DATA, "file.php ").
			$extension = preg_replace( '/[^a-z0-9].*$/', '', $extension );

			if ( preg_match( '/^(?:php\d*|phtml?|pht|phps|phar|shtml|cgi|pl|py|rb|sh|bash|asp|aspx|jsp|htaccess|htpasswd|ini)$/', $extension ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Is the path inside of an uploads directory that is on a stream wrapper?
	 *
	 * @since 3.4.2
	 *
	 * @param string $file_path The path of the file to write.
	 *
	 * @return bool
	 */
	private static function is_in_uploads_stream( $file_path ) {
		$upload_dir  = wp_upload_dir( null, false );
		$directories = array(
			$upload_dir['basedir'],
			Helpers::apply_filters( 'ocdi/upload_file_path', trailingslashit( $upload_dir['path'] ) ),
		);

		foreach ( $directories as $directory ) {
			if (
				is_string( $directory ) &&
				false !== strpos( $directory, '://' ) &&
				0 === strpos( $file_path, trailingslashit( $directory ) )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Is this an existing post that any visitor of the site is allowed to see?
	 *
	 * @since 3.4.2
	 *
	 * @param int|\WP_Post $post The post ID or the post object.
	 *
	 * @return bool
	 */
	public static function is_publicly_viewable_post( $post ) {
		// An empty ID would make `get_post()` fall back to the current global post.
		if ( ! $post instanceof \WP_Post ) {
			$post = (int) $post > 0 ? get_post( (int) $post ) : null;
		}

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		if ( function_exists( 'is_post_publicly_viewable' ) ) {
			return is_post_publicly_viewable( $post );
		}

		// WordPress < 5.7.
		return is_post_type_viewable( $post->post_type ) && 'publish' === get_post_status( $post );
	}

	/**
	 * Is this an existing term of a taxonomy that any visitor of the site is allowed to see?
	 *
	 * @since 3.4.2
	 *
	 * @param int $term_id The term ID.
	 *
	 * @return bool
	 */
	public static function is_publicly_viewable_term( $term_id ) {
		$term = get_term( (int) $term_id );

		return $term instanceof \WP_Term && is_taxonomy_viewable( $term->taxonomy );
	}

	/**
	 * Get the name of the option that a customizer setting ID writes to.
	 *
	 * A setting ID like `name[key]` writes to the `name` option. This mirrors how the
	 * `WP_Customize_Setting` class parses the ID and how `update_option()` trims the name.
	 *
	 * @since 3.4.2
	 *
	 * @param string|int $setting_id The customizer setting ID.
	 *
	 * @return string Lowercase option name.
	 */
	private static function get_option_base_name( $setting_id ) {
		$parts = explode( '[', str_replace( ']', '', (string) $setting_id ) );

		return strtolower( trim( $parts[0] ) );
	}

	/**
	 * Get the option names that an import file must not write (lowercase).
	 *
	 * @since 3.4.2
	 *
	 * @return array
	 */
	private static function get_reserved_option_names() {
		static $names = null;

		if ( null !== $names ) {
			return $names;
		}

		$names = array(
			// Which code is loaded.
			'active_plugins',
			'active_sitewide_plugins',
			'recently_activated',
			'uninstall_plugins',
			'wp_force_deactivated_plugins',
			'template',
			'stylesheet',
			'current_theme',
			'template_root',
			'stylesheet_root',
			'allowedthemes',
			'theme_switched',
			'recently_edited',
			'hack_file',
			'wplang',

			// The filesystem layout.
			'upload_path',
			'upload_url_path',
			'uploads_use_yearmonth_folders',
			'upload_filetypes',
			'blog_upload_space',
			'fileupload_maxk',

			// Scheduled events, updates and the upgrade state.
			'cron',
			'auto_update_plugins',
			'auto_update_themes',
			'auto_update_core_dev',
			'auto_update_core_minor',
			'auto_update_core_major',
			'auto_core_update_failed',
			'auto_core_update_notified',
			'auto_plugin_theme_update_emails',
			'dismissed_update_core',
			'db_version',
			'initial_db_version',
			'db_upgraded',
			'fresh_site',
			'rewrite_rules',

			// Site address, mail, users, roles and secrets.
			'siteurl',
			'home',
			'admin_email',
			'new_admin_email',
			'adminhash',
			'admin_email_lifespan',
			'mailserver_url',
			'mailserver_login',
			'mailserver_pass',
			'mailserver_port',
			'users_can_register',
			'default_role',
			'auth_key',
			'secure_auth_key',
			'logged_in_key',
			'nonce_key',
			'auth_salt',
			'secure_auth_salt',
			'logged_in_salt',
			'nonce_salt',
			'secret_key',
			'recovery_keys',
			'recovery_mode_email_last_sent',

			// Widget placement (widgets have their own importer) and the privacy policy page.
			'sidebars_widgets',
			'wp_page_for_privacy_policy',
		);

		// The user roles and their capabilities.
		$names[] = strtolower( $GLOBALS['wpdb']->get_blog_prefix() . 'user_roles' );

		// The deprecated storage of the theme mods.
		$names[] = strtolower( 'mods_' . get_option( 'current_theme' ) );
		$names[] = strtolower( 'mods_' . wp_get_theme()->get( 'Name' ) );

		return $names;
	}

	/**
	 * Get the option name prefixes that an import file must not write (lowercase).
	 *
	 * @since 3.4.2
	 *
	 * @return array
	 */
	private static function get_reserved_option_prefixes() {
		return array(
			// Cached data, including the state of this plugin and the WordPress update data.
			'_transient_',
			'_site_transient_',
			// Theme mods are imported from the `mods` part of the import file.
			'theme_mods_',
			// Widgets have their own importer.
			'widget_',
		);
	}

	/**
	 * Get the option name suffixes that an import file must not write (lowercase).
	 *
	 * @since 3.4.2
	 *
	 * @return array
	 */
	private static function get_reserved_option_suffixes() {
		return array(
			// WordPress update locks, like `core_updater.lock`.
			'.lock',
		);
	}
}
