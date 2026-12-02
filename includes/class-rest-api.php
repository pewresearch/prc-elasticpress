<?php
/**
 * REST API class.
 *
 * @package    PRC\Platform\ElasticPress
 */

namespace PRC\Platform\ElasticPress;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Register REST API endpoints for facet templating.
 */
class Rest_API {
	/**
	 * Constructor.
	 *
	 * @param Loader $loader The loader.
	 */
	public function __construct( $loader ) {
		$loader->add_action( 'rest_api_init', $this, 'register_endpoints' );
	}

	/**
	 * Register the facets REST routes.
	 *
	 * @hook rest_api_init
	 */
	public function register_endpoints() {
		register_rest_route(
			'prc-api/v3',
			'/facets/get-settings',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restfully_get_facet_settings' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'templateSlug' => array(
						'description' => 'The slug of the site-editor template. This is used to determine which facets middleware should be enabled.',
						'type'        => 'string',
						'required'    => true,
						'default'     => 'archive',
					),
				),
			)
		);
		register_rest_route(
			'prc-api/v3',
			Facet_Counts::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restfully_get_facet_counts' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'query_context' => array(
						'description' => 'Signed page context from the facets context provider.',
						'type'        => 'string',
						'required'    => true,
					),
					'signature'     => array(
						'description' => 'Signature of query_context.',
						'type'        => 'string',
						'required'    => true,
					),
				),
			)
		);
	}

	/**
	 * Get facet counts for a signed page context. Facet selections come from the
	 * page's own query string, which the browser forwards.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restfully_get_facet_counts( WP_REST_Request $request ) {
		$context = Facet_Counts::verify( $request->get_param( 'query_context' ), $request->get_param( 'signature' ) );
		if ( null === $context ) {
			return new WP_Error( 'prc_facets_invalid_context', 'Invalid facets context.', array( 'status' => 403 ) );
		}

		$counts = Facet_Counts::get( $context );
		if ( null === $counts ) {
			$response = new WP_REST_Response( array( 'code' => 'prc_facets_pending' ), 503 );
			$response->header( 'Retry-After', '1' );
			$response->header( 'Cache-Control', 'no-store' );
			return $response;
		}

		$response = new WP_REST_Response( $counts );
		$response->header( 'Cache-Control', $counts['isDisabled'] ? 'no-store' : 'public, max-age=300' );
		return $response;
	}

	/**
	 * Get the facet settings for the required provider based on template.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array The facet settings.
	 */
	public function restfully_get_facet_settings( WP_REST_Request $request ) {
		unset( $request );
		return ElasticPress_Middleware::get_facets_settings();
	}
}
