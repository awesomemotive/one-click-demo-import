<?php
/**
 * WXR importer class used in the One Click Demo Import plugin.
 * Needed to extend the WXR_Importer class to get/set the importer protected variables,
 * for use in the multiple AJAX calls.
 *
 * @package ocdi
 */

namespace OCDI;

class WXRImporter extends \AwesomeMotive\WPContentImporter2\WXRImporter {
	/**
	 * Constructor method.
	 *
	 * @param array $options Importer options.
	 */
	public function __construct( $options = array() ) {
		parent::__construct( $options );

		// Set current user to $mapping variable.
		// Fixes the [WARNING] Could not find the author for ... log warning messages.
		$current_user_obj = wp_get_current_user();
		$this->mapping['user_slug'][ $current_user_obj->user_login ] = $current_user_obj->ID;

		// WooCommerce product attributes registration.
		if ( class_exists( 'WooCommerce' ) ) {
			add_filter( 'wxr_importer.pre_process.term', array( $this, 'woocommerce_product_attributes_registration' ), 10, 1 );
		}
	}

	/**
	 * Get all protected variables from the WXR_Importer needed for continuing the import.
	 */
	public function get_importer_data() {
		return array(
			'mapping'            => $this->mapping,
			'requires_remapping' => $this->requires_remapping,
			'exists'             => $this->exists,
			'user_slug_override' => $this->user_slug_override,
			'url_remap'          => $this->url_remap,
			'featured_images'    => $this->featured_images,
		);
	}

	/**
	 * Sets all protected variables from the WXR_Importer needed for continuing the import.
	 *
	 * @since 3.4.2 Only arrays of plain values are accepted.
	 *
	 * @param array $data with set variables.
	 */
	public function set_importer_data( $data ) {
		$keys = array( 'mapping', 'requires_remapping', 'exists', 'user_slug_override', 'url_remap', 'featured_images' );

		foreach ( $keys as $key ) {
			$value = ( ! empty( $data[ $key ] ) && is_array( $data[ $key ] ) ) ? $data[ $key ] : array();

			// The importer data only holds IDs, slugs and URLs.
			$this->$key = ImportGuard::contains_object( $value ) ? array() : $value;
		}
	}

	/**
	 * Parse a post node into post data.
	 *
	 * The meta of the post and of its comments, that an import file is not allowed to
	 * set, is removed right after the import file is parsed.
	 *
	 * @since 3.4.2
	 *
	 * @param \DOMNode $node Parent node of post data (typically `item`).
	 *
	 * @return array|\WP_Error Post data array on success, error otherwise.
	 */
	protected function parse_post_node( $node ) {
		$parsed = parent::parse_post_node( $node );

		if ( ! is_array( $parsed ) ) {
			return $parsed;
		}

		if ( ! empty( $parsed['meta'] ) && is_array( $parsed['meta'] ) ) {
			$parsed['meta'] = $this->get_importable_meta( $parsed['meta'], 'post' );
		}

		if ( ! empty( $parsed['comments'] ) && is_array( $parsed['comments'] ) ) {
			foreach ( $parsed['comments'] as $index => $comment ) {
				if ( ! empty( $comment['commentmeta'] ) && is_array( $comment['commentmeta'] ) ) {
					$parsed['comments'][ $index ]['commentmeta'] = $this->get_importable_meta( $comment['commentmeta'], 'comment' );
				}
			}
		}

		return $parsed;
	}

	/**
	 * Parse a term node into term data.
	 *
	 * The term meta, that an import file is not allowed to set, is removed right after
	 * the import file is parsed.
	 *
	 * @since 3.4.2
	 *
	 * @param \DOMNode $node Parent node of term data.
	 * @param string   $type The type of the term node: `term`, `category` or `tag`.
	 *
	 * @return array|\WP_Error Term data array on success, error otherwise.
	 */
	protected function parse_term_node( $node, $type = 'term' ) {
		$parsed = parent::parse_term_node( $node, $type );

		if ( is_array( $parsed ) && ! empty( $parsed['meta'] ) && is_array( $parsed['meta'] ) ) {
			$parsed['meta'] = $this->get_importable_meta( $parsed['meta'], 'term' );
		}

		return $parsed;
	}

	/**
	 * Get the meta items from the import file, that are allowed to be imported.
	 *
	 * This runs on the meta that was parsed from the import file, before the importer adds
	 * its own (`_wxr_import_*`) meta items to it.
	 *
	 * @since 3.4.2
	 *
	 * @param array  $meta      List of meta items (arrays with the `key` and `value` items).
	 * @param string $meta_type The type of the object the meta belongs to: `post`, `term` or `comment`.
	 *
	 * @return array
	 */
	private function get_importable_meta( $meta, $meta_type ) {
		$importable = array();

		foreach ( $meta as $meta_item ) {
			if ( ! is_array( $meta_item ) || ! isset( $meta_item['key'] ) ) {
				$importable[] = $meta_item;

				continue;
			}

			$meta_value = isset( $meta_item['value'] ) ? $meta_item['value'] : '';

			if (
				! ImportGuard::is_meta_key_importable( $meta_item['key'], $meta_type ) ||
				! ImportGuard::is_meta_value_importable( $meta_value )
			) {
				if ( ! empty( $this->logger ) ) {
					$this->logger->notice( sprintf( /* translators: %1$s - meta key, %2$s - object type (post, term or comment) */
						__( 'Skipped the "%1$s" %2$s meta, because it is not allowed in an import file.', 'one-click-demo-import' ),
						sanitize_text_field( substr( (string) $meta_item['key'], 0, 100 ) ),
						$meta_type
					) );
				}

				continue;
			}

			$importable[] = $meta_item;
		}

		return $importable;
	}

	/**
	 * Process and import post meta items.
	 *
	 * The featured image of the post is stored as the attachment ID from the site the
	 * demo was exported from. That ID can belong to any attachment on this site, or to
	 * one that will be uploaded later, so it is not kept as it is.
	 *
	 * @since 3.4.2
	 *
	 * @param array $meta    List of meta data arrays.
	 * @param int   $post_id Post to associate with.
	 * @param array $post    Post data.
	 *
	 * @return int|bool Number of meta items imported on success, false otherwise.
	 */
	protected function process_post_meta( $meta, $post_id, $post ) {
		$result = parent::process_post_meta( $meta, $post_id, $post );

		if ( isset( $this->featured_images[ $post_id ] ) ) {
			$original_id = (int) $this->featured_images[ $post_id ];

			// Start clean, the import file could have set this meta more than once.
			delete_post_meta( $post_id, '_thumbnail_id' );

			if ( isset( $this->mapping['post'][ $original_id ] ) ) {
				// The attachment was already imported.
				update_post_meta( $post_id, '_thumbnail_id', (int) $this->mapping['post'][ $original_id ] );
			} elseif ( $original_id > 0 && 'attachment' === get_post_type( $original_id ) && ImportGuard::is_publicly_viewable_post( $original_id ) ) {
				// Not imported (yet). Keep the ID only if it is an attachment that visitors can see anyway.
				update_post_meta( $post_id, '_thumbnail_id', $original_id );
			}
		}

		return $result;
	}

	/**
	 * Attempt to create a new menu item from import data.
	 *
	 * A menu item can point to a post or a term that was not imported (yet). In that case
	 * the menu item holds the ID from the site the demo was exported from, which can
	 * belong to any post or term on this site. The ID is only kept if visitors can see
	 * that post or term anyway, otherwise the menu item is made invalid. The importer sets
	 * the correct ID at the end of the import, if the post or term is imported later.
	 *
	 * @since 3.4.2
	 *
	 * @param int   $post_id Menu item post ID.
	 * @param array $data    Menu item details from WXR file.
	 * @param array $meta    Menu item meta details.
	 */
	protected function process_menu_item_meta( $post_id, $data, $meta ) {
		parent::process_menu_item_meta( $post_id, $data, $meta );

		// This meta is only set, if the menu item points to something that was not imported (yet).
		$original_object_id = get_post_meta( $post_id, '_wxr_import_menu_item', true );

		if ( '' === $original_object_id || false === $original_object_id ) {
			return;
		}

		$is_publicly_viewable = 'taxonomy' === get_post_meta( $post_id, '_menu_item_type', true ) ?
			ImportGuard::is_publicly_viewable_term( $original_object_id ) :
			ImportGuard::is_publicly_viewable_post( (int) $original_object_id );

		if ( ! $is_publicly_viewable ) {
			// An ID that never exists. WordPress hides such a menu item from the visitors and marks it as invalid
			// in the admin, the same as any menu item that points to a deleted post. An empty ID (0) would make
			// WordPress use the currently displayed post instead.
			update_post_meta( $post_id, '_menu_item_object_id', -1 );
		}
	}

	/**
	 * If fetching attachments is enabled then attempt to create a new attachment.
	 *
	 * The posts that were waiting for this attachment get their featured image right
	 * away, so they have it even if the import does not run to the end.
	 *
	 * @since 3.4.2
	 *
	 * @param array  $post       Attachment post details from WXR.
	 * @param array  $meta       Attachment post meta details.
	 * @param string $remote_url URL to fetch attachment from.
	 *
	 * @return int|\WP_Error Post ID on success, WP_Error otherwise.
	 */
	protected function process_attachment( $post, $meta, $remote_url ) {
		$post_id = parent::process_attachment( $post, $meta, $remote_url );

		if ( is_wp_error( $post_id ) || empty( $post_id ) || empty( $post['import_id'] ) || empty( $this->featured_images ) ) {
			return $post_id;
		}

		foreach ( array_keys( $this->featured_images, (int) $post['import_id'], true ) as $featured_post_id ) {
			update_post_meta( $featured_post_id, '_thumbnail_id', (int) $post_id );
		}

		return $post_id;
	}

	/**
	 * Update _thumbnail_id meta to new, imported attachment IDs.
	 *
	 * The featured image is always set here, if its attachment was imported. The parent
	 * method only updates it if the attachment ID changed, but the original ID might not
	 * have been kept when the post was imported (see the `process_post_meta` method).
	 *
	 * @since 3.4.2
	 */
	public function remap_featured_images() {
		if ( empty( $this->featured_images ) ) {
			return;
		}

		foreach ( $this->featured_images as $post_id => $original_id ) {
			if ( isset( $this->mapping['post'][ $original_id ] ) ) {
				update_post_meta( $post_id, '_thumbnail_id', (int) $this->mapping['post'][ $original_id ] );
			}
		}
	}

	/**
	 * Hook into the pre-process term filter of the content import and register the
	 * custom WooCommerce product attributes, so that the terms can then be imported normally.
	 *
	 * This should probably be removed once the WP importer 2.0 support is added in WooCommerce.
	 *
	 * Fixes: [WARNING] Failed to import pa_size L warnings in content import.
	 * Code from: woocommerce/includes/admin/class-wc-admin-importers.php (ver 2.6.9).
	 *
	 * Github issue: https://github.com/awesomemotive/one-click-demo-import/issues/71
	 *
	 * @param  array $date The term data to import.
	 * @return array       The unchanged term data.
	 */
	public function woocommerce_product_attributes_registration( $data ) {
		global $wpdb;

		if ( strstr( $data['taxonomy'], 'pa_' ) ) {
			if ( ! taxonomy_exists( $data['taxonomy'] ) ) {
				$attribute_name = wc_sanitize_taxonomy_name( str_replace( 'pa_', '', $data['taxonomy'] ) );

				// Create the taxonomy
				if ( ! in_array( $attribute_name, wc_get_attribute_taxonomies() ) ) {
					$attribute = array(
						'attribute_label'   => $attribute_name,
						'attribute_name'    => $attribute_name,
						'attribute_type'    => 'select',
						'attribute_orderby' => 'menu_order',
						'attribute_public'  => 0
					);
					$wpdb->insert( $wpdb->prefix . 'woocommerce_attribute_taxonomies', $attribute );
					delete_transient( 'wc_attribute_taxonomies' );
				}

				// Register the taxonomy now so that the import works!
				register_taxonomy(
					$data['taxonomy'],
					apply_filters( 'woocommerce_taxonomy_objects_' . $data['taxonomy'], array( 'product' ) ),
					apply_filters( 'woocommerce_taxonomy_args_' . $data['taxonomy'], array(
						'hierarchical' => true,
						'show_ui'      => false,
						'query_var'    => true,
						'rewrite'      => false,
					) )
				);
			}
		}

		return $data;
	}
}
