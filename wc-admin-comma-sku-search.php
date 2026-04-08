<?php
/**
 * Plugin Name: WooCommerce Admin Comma SKU Search
 * Description: Adds comma-separated SKU search support in the WooCommerce admin products list.
 * Version: 1.3.1
 * Author: Mehul Gohil
 * License: GPL-2.0-or-later
 * Text Domain: wc-admin-comma-sku-search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'pre_get_posts', 'wcacss_handle_comma_separated_sku_search', 20 );

/**
 * Convert comma-separated product admin searches into exact SKU matching.
 *
 * @param WP_Query $query The main admin query.
 */
function wcacss_handle_comma_separated_sku_search( WP_Query $query ) {
	global $pagenow;

	if ( ! is_admin() || ! $query->is_main_query() ) {
		return;
	}

	// Never interfere with AJAX/REST product searches that may power frontend flows.
	if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}

	if ( 'edit.php' !== $pagenow ) {
		return;
	}

	$post_type = $query->get( 'post_type' );

	if ( empty( $post_type ) && isset( $_GET['post_type'] ) ) {
		$post_type = sanitize_key( wp_unslash( $_GET['post_type'] ) );
	}

	if ( is_array( $post_type ) && ! in_array( 'product', $post_type, true ) ) {
		return;
	}

	if ( is_array( $post_type ) ) {
		// Already validated above.
	} elseif ( empty( $post_type ) || 'product' !== $post_type ) {
		return;
	}

	$search = (string) $query->get( 's' );

	if ( '' === trim( $search ) && isset( $_GET['s'] ) ) {
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ) );
	}

	if ( '' === trim( $search ) || false === strpos( $search, ',' ) ) {
		return;
	}

	$skus = array_values(
		array_filter(
			array_unique(
				array_map( 'trim', explode( ',', $search ) )
			),
			static function( $sku ) {
				return '' !== $sku;
			}
		)
	);

	if ( empty( $skus ) ) {
		return;
	}

	global $wpdb;
	$matched_product_ids = array();
	$placeholders       = implode( ',', array_fill( 0, count( $skus ), '%s' ) );
	$rows               = array();
	$lookup_table       = $wpdb->prefix . 'wc_product_meta_lookup';
	static $has_lookup_table = null;

	if ( null === $has_lookup_table ) {
		$has_lookup_table = ( $lookup_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lookup_table ) ) );
	}

	if ( $has_lookup_table ) {
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT posts.ID, posts.post_parent, posts.post_type
				FROM {$wpdb->posts} AS posts
				INNER JOIN {$lookup_table} AS lookup_table ON posts.ID = lookup_table.product_id
				WHERE lookup_table.sku IN ({$placeholders})
					AND posts.post_type IN ('product', 'product_variation')
					AND posts.post_status NOT IN ('trash', 'auto-draft')",
				$skus
			)
		);
	}

	// Fallback for older WooCommerce installs without the lookup table.
	if ( empty( $rows ) ) {
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT posts.ID, posts.post_parent, posts.post_type
				FROM {$wpdb->posts} AS posts
				INNER JOIN {$wpdb->postmeta} AS postmeta ON posts.ID = postmeta.post_id
				WHERE postmeta.meta_key = '_sku'
					AND postmeta.meta_value IN ({$placeholders})
					AND posts.post_type IN ('product', 'product_variation')
					AND posts.post_status NOT IN ('trash', 'auto-draft')",
				$skus
			)
		);
	}

	foreach ( $rows as $row ) {
		if ( empty( $row->ID ) ) {
			continue;
		}

		$product_id = (int) $row->ID;

		if ( 'product_variation' === $row->post_type ) {
			$parent_id = (int) $row->post_parent;

			if ( $parent_id > 0 ) {
				$product_id = $parent_id;
			}
		}

		$matched_product_ids[ $product_id ] = $product_id;
	}

	$query->set( 'post__in', ! empty( $matched_product_ids ) ? array_values( $matched_product_ids ) : array( 0 ) );
	$query->set( 'orderby', 'post__in' );

	// Prevent default text search from conflicting with SKU-based matching.
	$query->set( 's', '' );
}
