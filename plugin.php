<?php
/**
 * Plugin Name:  Turn Comments Off
 * Description:  Turn comments off everywhere in WordPress.
 * Version:      2.0.2
 * Plugin URI:   https://github.com/happyprime/turn-comments-off/
 * Author:       Happy Prime
 * Author URI:   https://happyprime.co
 * License:      GPL v2 or later
 * License URI:  https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:  turn-comments-off
 * Requires PHP: 7.4
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * @package turn-comments-off
 */

namespace TurnCommentsOff;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * The comment types the plugin turns off, with the aliases WP_Comment_Query
 * accepts for them. Other types, such as editor notes, keep working.
 */
const COMMENT_TYPES = [ 'comment', 'comments', 'pings', 'pingback', 'trackback' ];

// Comments are never open.
add_filter( 'comments_open', '__return_false' );

// And pings are a form of comments.
add_filter( 'pings_open', '__return_false' );

// No content has an existing comment.
add_filter( 'get_comments_number', '__return_zero' );

// So return an empty set or count for any query that can return comments.
add_filter( 'comments_pre_query', __NAMESPACE__ . '\filter_comments_pre_query', 10, 2 );

// Except when the privacy tools export or erase a person's stored comments.
add_filter( 'wp_privacy_personal_data_exporters', __NAMESPACE__ . '\allow_privacy_comment_queries', 11 );
add_filter( 'wp_privacy_personal_data_erasers', __NAMESPACE__ . '\allow_privacy_comment_queries', 11 );

// And disable the comments feed.
add_filter( 'feed_links_show_comments_feed', '__return_false' );

// And remove comment rewrite rules.
add_filter( 'comments_rewrite_rules', '__return_empty_array' );

// Comment feeds still resolve without those rules, so block them outright.
add_action( 'template_redirect', __NAMESPACE__ . '\block_comment_feeds' );

// The REST API reads single comments without WP_Comment_Query, so block its comment requests.
add_filter( 'rest_request_before_callbacks', __NAMESPACE__ . '\block_comment_rest_requests', 10, 3 );

// Core links every post and page to its comments, whatever the post type supports.
add_filter( 'rest_prepare_post', __NAMESPACE__ . '\remove_rest_replies_link' );
add_filter( 'rest_prepare_page', __NAMESPACE__ . '\remove_rest_replies_link' );

// Then remove comment support from everything.
add_action( 'init', __NAMESPACE__ . '\remove_comment_support', 99 );
add_action( 'init', __NAMESPACE__ . '\remove_trackback_support', 99 );

// Remove comment blocks from the editor. (Twice to be sure!).
add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\unregister_comment_blocks_javascript' );
add_action( 'init', __NAMESPACE__ . '\unregister_comment_blocks', 99 );

// An unregistered block still renders its saved markup, so render nothing instead.
add_filter( 'pre_render_block', __NAMESPACE__ . '\skip_comment_block_render', 10, 2 );

// Remove the classic Recent Comments widget.
add_action( 'widgets_init', __NAMESPACE__ . '\unregister_recent_comments_widget' );

// And disable all comment related views in the admin.
add_filter( 'wp_count_comments', __NAMESPACE__ . '\filter_wp_count_comments' );
add_action( 'add_admin_bar_menus', __NAMESPACE__ . '\remove_admin_bar_comments_menu' );
add_action( 'admin_bar_menu', __NAMESPACE__ . '\remove_my_sites_comments_menu', 21 );
add_action( 'admin_menu', __NAMESPACE__ . '\remove_comments_menu_page' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\hide_discussion_comment_settings' );
add_action( 'load-edit-comments.php', __NAMESPACE__ . '\block_comments_admin_screen' );
add_action( 'load-comment.php', __NAMESPACE__ . '\block_comments_admin_screen' );

/**
 * Returns an empty set or count for a query that can return comments.
 *
 * A query that names only other types, such as `note` or WooCommerce's
 * `order_note`, runs as normal. A query for `all` types runs without the
 * types in COMMENT_TYPES. A query that names no type stays empty.
 *
 * @param array<int,\WP_Comment>|int|null $comments The comments to filter.
 * @param \WP_Comment_Query               $query    The query object.
 * @return array<int,\WP_Comment>|int|null The filtered comments.
 */
function filter_comments_pre_query( $comments, \WP_Comment_Query $query ) {
	$named = array_merge( (array) ( $query->query_vars['type'] ?? '' ), (array) ( $query->query_vars['type__in'] ?? '' ) );

	// An empty type and 'all' add no type constraint to the query.
	$types = array_diff( $named, [ '', 'all' ] );

	if ( [] !== $types && [] === array_intersect( $types, COMMENT_TYPES ) ) {
		return $comments;
	}

	// This filter runs before the query builds its SQL, so the exclusion applies.
	if ( [] === $types && in_array( 'all', $named, true ) ) {
		$query->query_vars['type__not_in'] = array_merge( (array) ( $query->query_vars['type__not_in'] ?? '' ), COMMENT_TYPES );

		return $comments;
	}

	if ( ! empty( $query->query_vars['count'] ) ) {
		return 0;
	}

	return [];
}

/**
 * Lets the core comment exporter or eraser query comments.
 *
 * Both find a person's comments with get_comments(). Without this, an export
 * leaves out every stored comment and an erasure reports success without
 * anonymizing them.
 *
 * @param array<string,mixed> $handlers Exporters or erasers, keyed by ID.
 * @return array<string,mixed> The handlers, with the comment callback wrapped.
 */
function allow_privacy_comment_queries( array $handlers ): array {
	$handler = $handlers['wordpress-comments'] ?? null;

	if ( ! is_array( $handler ) || ! is_callable( $handler['callback'] ?? null ) ) {
		return $handlers;
	}

	$callback = $handler['callback'];

	$handler['callback'] = static function ( string $email_address, int $page = 1 ) use ( $callback ) {
		remove_filter( 'comments_pre_query', __NAMESPACE__ . '\filter_comments_pre_query' );

		try {
			return $callback( $email_address, $page );
		} finally {
			add_filter( 'comments_pre_query', __NAMESPACE__ . '\filter_comments_pre_query', 10, 2 );
		}
	};

	$handlers['wordpress-comments'] = $handler;

	return $handlers;
}

/**
 * Sends a 410 Gone response for any comment feed request.
 *
 * WP_Query builds comment feeds with its own SQL rather than
 * WP_Comment_Query, so filter_comments_pre_query() never sees them. This
 * covers the site-wide feed, its `?feed=comments-rss2` query string form,
 * and the per-post `/<post>/feed/` variants.
 */
function block_comment_feeds(): void {
	if ( ! is_comment_feed() ) {
		return;
	}

	wp_die(
		esc_html__( 'Comments are turned off on this site.', 'turn-comments-off' ),
		esc_html__( 'Comments are turned off', 'turn-comments-off' ),
		array( 'response' => 410 )
	);
}

/**
 * Sends a 404 for REST requests that read or write comments.
 *
 * WP_REST_Comments_Controller reads a single comment with get_comment(),
 * which never runs a WP_Comment_Query, so filter_comments_pre_query() alone
 * leaves /wp/v2/comments/<id> open. Requests for other types, such as notes
 * and their reactions, run as normal.
 *
 * @param mixed               $response The response so far, or an error.
 * @param array<string,mixed> $handler  The route handler.
 * @param \WP_REST_Request    $request  The request.
 * @return mixed The response, or an error for a comment request.
 */
function block_comment_rest_requests( $response, array $handler, \WP_REST_Request $request ) {
	// WP_REST_Server matches routes without regard to case, so /wp/v2/Comments is this route too.
	if ( 1 !== preg_match( '#^/wp/v2/comments(/|$)#i', $request->get_route() ) ) {
		return $response;
	}

	$id = $request->get_url_params()['id'] ?? null;

	if ( is_numeric( $id ) ) {
		$comment = get_comment( (int) $id );

		// Core sends its own 404 for an unknown ID.
		if ( ! $comment instanceof \WP_Comment ) {
			return $response;
		}

		$type = $comment->comment_type;
	} else {
		$type = $request->get_param( 'type' );
	}

	// Requests without a type, and comments stored before WordPress 5.5, are comments.
	if ( ! is_string( $type ) || '' === $type ) {
		$type = 'comment';
	}

	if ( ! in_array( $type, COMMENT_TYPES, true ) ) {
		return $response;
	}

	return new \WP_Error(
		'rest_comments_disabled',
		__( 'Comments are turned off on this site.', 'turn-comments-off' ),
		array( 'status' => 404 )
	);
}

/**
 * Removes the link to a post's comments from its REST response.
 *
 * A request with `_embed` follows the link. Without this, `_embedded.replies`
 * holds the error from block_comment_rest_requests() and not a list.
 *
 * @param \WP_REST_Response $response The response for a post or page.
 * @return \WP_REST_Response The response without a `replies` link.
 */
function remove_rest_replies_link( \WP_REST_Response $response ): \WP_REST_Response {
	$response->remove_link( 'replies' );

	return $response;
}

/**
 * Remove comments support from all post types that have registered
 * it by priority 99 on init.
 */
function remove_comment_support(): void {
	$post_types = get_post_types_by_support( 'comments' );

	foreach ( $post_types as $post_type ) {
		remove_post_type_support( $post_type, 'comments' );
	}
}

/**
 * Remove trackbacks support from all post types that have registered
 * it by priority 99 on init.
 */
function remove_trackback_support(): void {
	$post_types = get_post_types_by_support( 'trackbacks' );

	foreach ( $post_types as $post_type ) {
		remove_post_type_support( $post_type, 'trackbacks' );
	}
}

/**
 * Enqueue a script to remove any client-side registration of WordPress
 * core comment blocks.
 *
 * @since 1.1.0
 */
function unregister_comment_blocks_javascript(): void {
	$asset_file = __DIR__ . '/build/index.asset.php';

	if ( ! file_exists( $asset_file ) ) {
		return;
	}

	$asset_data = include $asset_file;

	if ( ! is_array( $asset_data ) || empty( $asset_data['dependencies'] ) ) {
		return;
	}

	wp_enqueue_script(
		'turn-comments-off',
		plugin_dir_url( __FILE__ ) . 'build/index.js',
		$asset_data['dependencies'],
		$asset_data['version'] ?? false,
		true
	);
}

/**
 * Returns the names of the core comment blocks.
 *
 * @see src/index.js for the same list on the client.
 *
 * @return string[] Block names.
 */
function get_comment_block_names(): array {
	return [
		'core/comments',
		'core/comments-query-loop', // Replaced by core/comments in Gutenberg 13.7.

		'core/comment-author-avatar',
		'core/comment-author-name',
		'core/comment-content',
		'core/comment-date',
		'core/comment-edit-link',
		'core/comment-reply-link',
		'core/comment-template',

		'core/comments-pagination',
		'core/comments-pagination-next',
		'core/comments-pagination-numbers',
		'core/comments-pagination-previous',
		'core/comments-title',

		'core/latest-comments',

		'core/post-comment',
		'core/post-comments-count',
		'core/post-comments-form',
		'core/post-comments-link',
	];
}

/**
 * Remove any server-side registration of WordPress core comment blocks.
 *
 * @see unregister_comment_blocks_javascript() for client-side removal.
 *
 * @since 1.1.0
 */
function unregister_comment_blocks(): void {

	// Retrieve all registered blocks.
	$registered_blocks = \WP_Block_Type_Registry::get_instance()->get_all_registered();

	foreach ( get_comment_block_names() as $block ) {
		if ( isset( $registered_blocks[ $block ] ) ) {
			unregister_block_type( $block );
		}
	}
}

/**
 * Renders core comment blocks as an empty string.
 *
 * WordPress renders a block it does not know as its saved markup. Without
 * this, a theme's Comments block still prints its "Comments" heading.
 *
 * @param string|null          $pre_render   The content to use instead of rendering the block.
 * @param array<string, mixed> $parsed_block The block being rendered.
 * @return string|null An empty string for a comment block, or $pre_render.
 */
function skip_comment_block_render( $pre_render, array $parsed_block ) {
	if ( in_array( $parsed_block['blockName'] ?? null, get_comment_block_names(), true ) ) {
		return '';
	}

	return $pre_render;
}

/**
 * Unregisters the classic Recent Comments widget.
 *
 * A sidebar skips placements of an unregistered widget, so existing ones stop
 * rendering.
 */
function unregister_recent_comments_widget(): void {
	unregister_widget( 'WP_Widget_Recent_Comments' );
}

/**
 * Remove the "Comments" menu from the side menu in the dashboard.
 */
function remove_comments_menu_page(): void {
	remove_menu_page( 'edit-comments.php' );
}

/**
 * Hides the comment settings on Settings → Discussion.
 *
 * The screen stays for the note email setting, avatar settings, and settings
 * other plugins add there. Hidden fields still submit, so saving the screen
 * keeps their values.
 *
 * @param string $hook_suffix The current admin screen.
 */
function hide_discussion_comment_settings( string $hook_suffix ): void {
	if ( 'options-discussion.php' !== $hook_suffix ) {
		return;
	}

	// Each row is matched by a field only it contains.
	$rows = '#default_comment_status, #require_name_email, #page_comments, #comment_moderation, #comment_max_links, #disallowed_keys';

	$css = '.form-table tr:has(' . $rows . ') { display: none; }'
		. '.form-table label:is([for="comments_notify"], [for="moderation_notify"]), .form-table label:is([for="comments_notify"], [for="moderation_notify"]) + br { display: none; }'
		// Before WordPress 6.9, the email row has no note setting to keep.
		. '.form-table tr:has(#comments_notify):not(:has(#wp_notes_notify)) { display: none; }';

	wp_add_inline_style( 'common', $css );
}

/**
 * Remove the comments menu from the admin bar.
 */
function remove_admin_bar_comments_menu(): void {
	remove_action( 'admin_bar_menu', 'wp_admin_bar_comments_menu', 60 );
}

/**
 * Remove the "Manage Comments" node from each site's menu under My Sites.
 *
 * @since 1.3.0
 *
 * @param \WP_Admin_Bar $wp_admin_bar The admin bar instance.
 */
function remove_my_sites_comments_menu( \WP_Admin_Bar $wp_admin_bar ): void {
	// Only parse for the menu if it's going to be there, part 1.
	if ( ! is_multisite() || ! is_user_logged_in() ) {
		return;
	}

	// Only parse for the menu if it's going to be there, part 2.
	if ( empty( $wp_admin_bar->user->blogs ) || ! is_array( $wp_admin_bar->user->blogs ) ) {
		return;
	}

	// The plugin API is not always available on the front-end.
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . '/wp-admin/includes/plugin.php';
	}

	// We can't accurately remove the menu item if the plugin is not network activated.
	if ( ! is_plugin_active_for_network( plugin_basename( __FILE__ ) ) ) {
		return;
	}

	foreach ( $wp_admin_bar->user->blogs as $blog ) {
		// Check for data expected to be attached to the user via `get_blogs_of_user()`.
		if ( ! is_object( $blog ) || ! is_scalar( $blog->userblog_id ) ) {
			continue;
		}

		$wp_admin_bar->remove_menu( 'blog-' . $blog->userblog_id . '-c' );
	}
}

/**
 * Filter wp_count_comments() so that it always returns 0.
 *
 * This hides Recent Comments from the dashboard activity widget.
 *
 * @return \stdClass An object with expected count properties.
 */
function filter_wp_count_comments(): \stdClass {
	return (object) array(
		'approved'       => 0,
		'moderated'      => 0,
		'spam'           => 0,
		'trash'          => 0,
		'post-trashed'   => 0,
		'total_comments' => 0,
		'all'            => 0,
	);
}

/**
 * Block access to the Comments and Edit Comment screens in the admin.
 */
function block_comments_admin_screen(): void {
	wp_die(
		esc_html__( 'This screen is disabled by the Turn Comments Off plugin.', 'turn-comments-off' ),
		'',
		array( 'response' => 403 )
	);
}
