<?php
/**
 *  Object that handle importing content from:
 *  - Surfer
 *  - Google Docs
 *
 * @package SurferSEO
 * @link https://surferseo.com
 */

namespace SurferSEO\Surfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SurferSEO\Surferseo;
use SurferSEO\Surfer\Content_Parsers\Parsers_Controller;


/**
 * Object that imports data from different sources into WordPress.
 */
class Content_Importer {

	/**
	 * Object to manager content parsing for different editors.
	 *
	 * @var Parsers_Controller
	 */
	protected $content_parser = null;

	/**
	 * Object to manage image processing.
	 *
	 * @var Surfer_Image_Processor
	 */
	protected $image_processor = null;

	/**
	 * Basic construct.
	 */
	public function __construct() {

		$this->image_processor = new Surfer_Image_Processor();
		$this->content_parser  = new Parsers_Controller();
	}

	/**
	 * Save imported data in database.
	 *
	 * @param string $content - post content.
	 * @param array  $args    - array of optional params.
	 * @return int|\WP_Error
	 */
	public function save_data_into_database( $content, $args = array() ) {

		$provided_post_id = isset( $args['post_id'] ) ? absint( $args['post_id'] ) : 0;

		// Checked before the content is parsed, so nothing (e.g. images) is saved for a refused update.
		if ( $provided_post_id > 0 && ! $this->post_is_connected_with_draft( $provided_post_id, $args['draft_id'] ?? 0 ) ) {
			return new \WP_Error( 403, 'The post is not connected with this Surfer draft.' );
		}

		$this->increase_limits_for_import();

		// Images left for the background download by the previous import must not be
		// queued for this post, and their number does not count towards this import.
		$this->content_parser->clear_pending_images();
		$this->content_parser->reset_image_limit();

		try {
			$image_count = (int) preg_match_all( '/<img/i', (string) $content );
			$this->content_parser->set_image_processing_mode( $image_count );
			$content = $this->content_parser->parse_content( $content );
			$content = $this->sanitize_content_for_database( $content );
			$title   = isset( $args['post_title'] ) && strlen( $args['post_title'] ) > 0 ? $args['post_title'] : $this->content_parser->return_title();
			$title   = $this->sanitize_content_for_database( $title );

			$data = array(
				'post_title'   => $title,
				'post_content' => $content,
			);

			if ( $provided_post_id > 0 ) {
				$data['ID'] = $provided_post_id;
				$post       = (array) get_post( $provided_post_id );
			}

			// Post type first - the author is checked against it.
			$this->resolve_post_type( $args, $data );
			$this->resolve_post_author( $args, $data );
			$this->resolve_post_status( $args, $data );
			$this->resolve_post_permalink( $args, $data );
			$this->resolve_post_category( $args, $data );
			$this->resolve_post_tags( $args, $data );
			$this->resolve_post_meta_details( $args, $data );

			if ( isset( $post ) && 'publish' === $post['post_status'] ) {
				// WordPress set current date as default and we do not want to change publication date.
				$data['post_date']     = $post['post_date'];
				$data['post_date_gmt'] = $post['post_date_gmt'];
			} else {
				$this->resolve_post_date( $args, $data );
			}

			$post_id = wp_insert_post( $data, true );

			// Nothing is queued and no parser action runs for a post that was not saved -
			// `absint()` of the error would point them at post 1.
			if ( is_wp_error( $post_id ) ) {
				$this->content_parser->clear_pending_images();
				return $post_id;
			}

			if ( isset( $data['meta_input']['_aioseo_title'] ) ) {
				$this->update_aioseo_table( $data['meta_input']['_aioseo_title'], $data['meta_input']['_aioseo_description'], $post_id );
			}

			if ( isset( $args['custom_fields'] ) && is_array( $args['custom_fields'] ) ) {
				$this->save_custom_fields( $post_id, $args['custom_fields'], isset( $data['post_type'] ) ? $data['post_type'] : '' );
			}

			if ( isset( $args['draft_id'] ) ) {
				update_post_meta( $post_id, 'surfer_draft_id', $args['draft_id'] );
				update_post_meta( $post_id, 'surfer_permalink_hash', isset( $args['permalink_hash'] ) ? $args['permalink_hash'] : '' );
				update_post_meta( $post_id, 'surfer_keywords', $args['keywords'] );
				update_post_meta( $post_id, 'surfer_location', $args['location'] );
				update_post_meta( $post_id, 'surfer_scrape_ready', true );
				update_post_meta( $post_id, 'surfer_last_post_update', round( microtime( true ) * 1000 ) );
				update_post_meta( $post_id, 'surfer_last_post_update_direction', 'from Surfer to WordPress' );
			}

			$this->content_parser->run_after_post_insert_actions( $post_id );

			// Queued only now, with the post ID - the worker changes only this post. Elementor
			// finds its images in `run_after_post_insert_actions()`, so it has to run first.
			$this->image_processor->queue_images( $this->content_parser->get_pending_images(), $post_id );
			$this->content_parser->clear_pending_images();

			return $post_id;

		} catch ( \Exception $e ) {
			return new \WP_Error( 500, 'Surfer import failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Save imported custom fields into ACF.
	 *
	 * Only ACF fields of the post type are saved - any other key (plain post meta, meta of other
	 * plugins like `_elementor_data`) is skipped, and so is an ACF field whose meta key is protected.
	 *
	 * @param int    $post_id - post ID.
	 * @param array  $custom_fields - fields in format field key => value.
	 * @param string $post_type - post type.
	 * @return void
	 */
	private function save_custom_fields( $post_id, $custom_fields, $post_type = '' ) {
		if ( empty( $custom_fields ) || ! function_exists( 'update_field' ) ) {
			return;
		}

		$acf_fields_by_key = $this->get_acf_fields_by_post_type( $post_type );

		foreach ( $custom_fields as $identifier => $value ) {
			if ( ! is_string( $identifier ) || ! isset( $acf_fields_by_key[ $identifier ] ) ) {
				continue;
			}

			// ACF saves the value under the field name, which is the meta key.
			if ( is_protected_meta( $acf_fields_by_key[ $identifier ]['name'], 'post' ) ) {
				continue;
			}

			update_field( $identifier, $this->unslash_custom_field_value( $value ), $post_id );
		}
	}

	/**
	 * Return ACF fields keyed by unique ACF field key.
	 *
	 * @param string $post_type - post type.
	 * @return array
	 */
	private function get_acf_fields_by_post_type( $post_type = '' ) {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return array();
		}

		$field_groups = array();
		if ( ! empty( $post_type ) ) {
			$field_groups = acf_get_field_groups( array( 'post_type' => $post_type ) );
		}

		if ( empty( $field_groups ) ) {
			return array();
		}

		$fields = array();
		foreach ( $field_groups as $group ) {
			if ( ! isset( $group['key'] ) ) {
				continue;
			}

			$group_fields = acf_get_fields( $group['key'] );
			if ( ! is_array( $group_fields ) ) {
				continue;
			}

			$this->flatten_acf_fields_by_key( $group_fields, $fields );
		}

		return $fields;
	}

	/**
	 * Flatten nested ACF structures into key => field map.
	 *
	 * @param array $source_fields - source fields.
	 * @param array $flattened_fields - flattened map.
	 * @return void
	 */
	private function flatten_acf_fields_by_key( $source_fields, &$flattened_fields ) {
		foreach ( $source_fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['name'] ) || empty( $field['key'] ) ) {
				continue;
			}

			$flattened_fields[ $field['key'] ] = $field;

			if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$this->flatten_acf_fields_by_key( $field['sub_fields'], $flattened_fields );
			}
		}
	}

	/**
	 * Remove escaped slashes from imported custom field values.
	 *
	 * @param mixed $value - field value.
	 * @return mixed
	 */
	private function unslash_custom_field_value( $value ) {
		if ( is_string( $value ) ) {
			return wp_unslash( $value );
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $nested_value ) {
				$value[ $key ] = $this->unslash_custom_field_value( $nested_value );
			}
		}

		return $value;
	}

	/**
	 * Increase PHP limits for import operations.
	 *
	 * @return void
	 */
	private function increase_limits_for_import() {
		$current_limit = ini_get( 'memory_limit' );
		if ( $current_limit && '-1' !== $current_limit ) {
			$current_bytes  = $this->convert_to_bytes( $current_limit );
			$required_bytes = 512 * 1024 * 1024;

			if ( $current_bytes < $required_bytes ) {
				wp_raise_memory_limit( '512M' );
			}
		}

		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
	}

	/**
	 * Convert memory limit string to bytes.
	 *
	 * @param string $limit - Memory limit string.
	 * @return int
	 */
	private function convert_to_bytes( $limit ) {
		$limit  = trim( $limit );
		$last   = strtolower( $limit[ strlen( $limit ) - 1 ] );
		$number = (int) $limit;

		switch ( $last ) {
			case 'g':
				$number *= 1024 * 1024 * 1024;
				break;
			case 'm':
				$number *= 1024 * 1024;
				break;
			case 'k':
				$number *= 1024;
				break;
		}

		return $number;
	}

	/**
	 * Sanitizes content to prevent emoji-related database issues.
	 *
	 * @param string $content Content to sanitize.
	 * @return string Sanitized content.
	 */
	private function sanitize_content_for_database( $content ) {
		$content = wp_encode_emoji( $content );

		$content = preg_replace_callback(
			'/[\x{1F000}-\x{1F9FF}]/u',
			function ( $match_unicode_emoji ) {
				return '&#x' . dechex( ord( $match_unicode_emoji[0] ) ) . ';';
			},
			$content
		);

		return $content;
	}

	/**
	 * Fill $data array with proper attribute for post_author or leave empty to fill default.
	 *
	 * @param array $args - array of arguments pasted to request.
	 * @param array $data - pointer to array where we store data to put into post.
	 * @return void
	 */
	private function resolve_post_author( $args, &$data ) {

		$author_id = 0;

		if ( isset( $args['post_author'] ) && '' !== $args['post_author'] ) {

			$value = $args['post_author'];

			if ( is_numeric( $value ) && $value > 0 ) {
				$author_id = (int) $value;
			} else {
				$author_id = (int) $this->get_user_id_by_login( $value );
			}
		}

		// An author that does not exist or cannot write posts of this type is replaced with the default one.
		if ( $author_id > 0 && $this->user_can_author_post_type( $author_id, $data['post_type'] ?? 'post' ) ) {
			$data['post_author'] = $author_id;
			return;
		}

		$default = Surfer()->get_surfer_settings()->get_option( 'content-importer', 'default_post_author', false );

		if ( false !== $default ) {
			$data['post_author'] = $default;
		}
	}

	/**
	 * Checks if the user exists and can write posts of the post type.
	 *
	 * @param int    $user_id - ID of the user.
	 * @param string $post_type - post type.
	 * @return bool
	 */
	private function user_can_author_post_type( $user_id, $post_type ) {

		$post_type_object = get_post_type_object( $post_type );

		if ( null === $post_type_object || false === get_userdata( $user_id ) ) {
			return false;
		}

		return user_can( $user_id, $post_type_object->cap->edit_posts );
	}

	/**
	 * Checks if the post is connected with the Surfer draft.
	 *
	 * Surfer can update only a post that is connected with the draft it sends - never
	 * any other post of the site.
	 *
	 * @param int        $post_id - ID of the post.
	 * @param int|string $draft_id - ID of the Surfer draft from the request.
	 * @return bool
	 */
	private function post_is_connected_with_draft( $post_id, $draft_id ) {

		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, surfer_return_supported_post_types(), true ) ) {
			return false;
		}

		$connected_draft_id = intval( get_post_meta( $post_id, 'surfer_draft_id', true ) );

		return $connected_draft_id > 0 && intval( $draft_id ) === $connected_draft_id;
	}

	/**
	 * Fill $data array with proper attribute for post_status or leave empty to fill default.
	 *
	 * @param array $args - array of arguments pasted to request.
	 * @param array $data - pointer to array where we store data to put into post.
	 * @return void
	 */
	private function resolve_post_status( $args, &$data ) {

		$allowed_statuses = array( 'publish', 'draft', 'pending', 'future', 'private' );

		if ( isset( $args['post_status'] ) && '' !== $args['post_status'] && in_array( $args['post_status'], $allowed_statuses, true ) ) {
			$data['post_status'] = $args['post_status'];
		} else {
			$default = Surferseo::get_instance()->get_surfer_settings()->get_option( 'content-importer', 'default_post_status', false );

			if ( false !== $default ) {
				$data['post_status'] = $default;
			}
		}
	}

	/**
	 * Fill $data array with proper attribute for post_type or leave empty to fill default.
	 *
	 * @param array $args - array of arguments pasted to request.
	 * @param array $data - pointer to array where we store data to put into post.
	 * @return void
	 */
	private function resolve_post_type( $args, &$data ) {

		$allowed_post_types = surfer_return_supported_post_types();

		if ( isset( $args['post_type'] ) && '' !== $args['post_type'] && in_array( $args['post_type'], $allowed_post_types, true ) ) {
			$data['post_type'] = $args['post_type'];
		} else {
			$data['post_type'] = 'post';
		}
	}

	/**
	 * Fill $data array with proper attribute for post_date or leave empty to fill default.
	 *
	 * @param array $args - array of arguments pasted to request.
	 * @param array $data - pointer to array where we store data to put into post.
	 * @return void
	 */
	private function resolve_post_date( $args, &$data ) {

		if ( isset( $args['post_date'] ) && strtotime( $args['post_date'] ) > time() ) {
			$data['post_date'] = gmdate( 'Y-m-d H:i:s', strtotime( $args['post_date'] ) );
		}
	}

	/**
	 * Fill $data array with proper attribute for post_name or leave empty to fill default.
	 *
	 * @param array $args - array of arguments pasted to request.
	 * @param array $data - pointer to array where we store data to put into post.
	 * @return void
	 */
	private function resolve_post_permalink( $args, &$data ) {

		if ( isset( $args['post_name'] ) && '' !== $args['post_name'] ) {
			$data['post_name'] = $args['post_name'];
		}
	}

	/**
	 * Fill $data array with proper attribute for post_category or leave empty to fill default.
	 *
	 * @param array $args - array of arguments pasted to request.
	 * @param array $data - pointer to array where we store data to put into post.
	 * @return void
	 */
	private function resolve_post_category( $args, &$data ) {

		if ( isset( $args['post_category'] ) && is_array( $args['post_category'] ) && ! empty( $args['post_category'] ) ) {

			$categories = array();
			foreach ( $args['post_category'] as $category ) {
				$categories[] = $category['value'];
			}

			$data['post_category'] = $categories;
		} else {
			$default = Surferseo::get_instance()->get_surfer_settings()->get_option( 'content-importer', 'default_category', false );

			if ( false !== $default ) {
				$data['post_category'] = array( $default );
			}
		}
	}

	/**
	 * Fill $data array with proper attribute for tags_input or leave empty to fill default.
	 *
	 * @param array $args - array of arguments pasted to request.
	 * @param array $data - pointer to array where we store data to put into post.
	 * @return void
	 */
	private function resolve_post_tags( $args, &$data ) {

		if ( isset( $args['post_tags'] ) && is_array( $args['post_tags'] ) && count( $args['post_tags'] ) > 0 ) {

			$tags = array();
			foreach ( $args['post_tags'] as $tag ) {
				$tags[] = $tag['value'];
			}

			$data['tags_input'] = $tags;
		} else {
			$default = Surferseo::get_instance()->get_surfer_settings()->get_option( 'content-importer', 'default_tags', false );

			if ( false !== $default ) {
				$data['tags_input'] = $default;
			}
		}
	}

	/**
	 * Fill the meta_title and meta_description if any SEO plugin is active.
	 *
	 * @param array $args - array of arguments pasted to request.
	 * @param array $data - pointer to array where we store data to put into post.
	 * @return void
	 */
	private function resolve_post_meta_details( $args, &$data ) {

		$chosen_seo_plugin = surfer_get_seo_meta_target();

		if ( ! isset( $data['meta_input'] ) ) {
			$data['meta_input'] = array();
		}

		// Yoast SEO is active.
		if ( 'yoast' === $chosen_seo_plugin ) {

			if ( isset( $args['meta_title'] ) && '' !== $args['meta_title'] ) {
				$data['meta_input']['_yoast_wpseo_title'] = $args['meta_title'];
			}

			if ( isset( $args['meta_description'] ) && '' !== $args['meta_description'] ) {
				$data['meta_input']['_yoast_wpseo_metadesc'] = $args['meta_description'];
			}
		}

		// All in One SEO is active.
		if ( 'aioseo' === $chosen_seo_plugin ) {

			if ( isset( $args['meta_title'] ) && '' !== $args['meta_title'] ) {
				$data['meta_input']['_aioseo_title'] = $args['meta_title'];
			}

			if ( isset( $args['meta_description'] ) && '' !== $args['meta_description'] ) {
				$data['meta_input']['_aioseo_description'] = $args['meta_description'];
			}
		}

		// Rank Math SEO.
		if ( 'rank_math' === $chosen_seo_plugin ) {

			if ( isset( $args['meta_title'] ) && '' !== $args['meta_title'] ) {
				$data['meta_input']['rank_math_title'] = $args['meta_title'];
			}

			if ( isset( $args['meta_description'] ) && '' !== $args['meta_description'] ) {
				$data['meta_input']['rank_math_description'] = $args['meta_description'];
			}
		}

		// Save in Surfer Meta to display.
		if ( 'surfer' === $chosen_seo_plugin ) {

			if ( isset( $args['meta_title'] ) && '' !== $args['meta_title'] ) {
				$data['meta_input']['_surferseo_title'] = $args['meta_title'];
			}

			if ( isset( $args['meta_description'] ) && '' !== $args['meta_description'] ) {
				$data['meta_input']['_surferseo_description'] = $args['meta_description'];
			}
		}
	}

	/**
	 * Returns ID of the user with given name.
	 *
	 * @param string|false $login - login of the user.
	 * @return int
	 */
	private function get_user_id_by_login( $login = false ) {

		$user_id = 0;
		$user    = get_user_by( 'login', $login );

		if ( false !== $user ) {
			$user_id = get_option( 'surfer_auth_user', 0 );
		}

		return $user_id;
	}


	/**
	 * Checks if plugin is active even if default function is not loaded.
	 *
	 * @param string $plugin - plugin name to check.
	 * @return bool
	 */
	public function check_if_plugins_is_active( $plugin ) {

		if ( ! function_exists( 'is_plugin_active' ) ) {
			return in_array( $plugin, (array) get_option( 'active_plugins', array() ), true );
		} else {
			return is_plugin_active( $plugin );
		}
	}

	/**
	 * Update All in One SEO table with new values.
	 *
	 * @param string $meta_title - title to update.
	 * @param string $meta_description - description to update.
	 * @param int    $post_id - post ID.
	 */
	private function update_aioseo_table( $meta_title, $meta_description, $post_id ) {

		$chosen_seo_plugin = surfer_get_seo_meta_target();

		if ( 'aioseo' !== $chosen_seo_plugin ) {
			return;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'aioseo_posts';

		$have_field = $wpdb->query( $wpdb->prepare( 'SELECT * FROM %s WHERE post_id = %d', $table, $post_id ) );

		if ( $have_field ) {
			$wpdb->update(
				$table,
				array(
					'title'       => $meta_title,
					'description' => $meta_description,
				),
				array( 'post_id' => $post_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		} else {
			$wpdb->insert(
				$table,
				array(
					'post_id'     => $post_id,
					'title'       => $meta_title,
					'description' => $meta_description,
				),
				array( '%d', '%s', '%s' )
			);
		}
	}
}
