<?php
/**
 * Hide protected attachments from the core REST media endpoints for logged-out requests (Lite).
 *
 * Active only when PDA Gold is absent or unlicensed; otherwise Gold's guard handles it.
 * Scope: anonymous requests to /wp/v2/media and /wp/v2/media/{id}. Logged-in users and
 * unprotected files are unaffected. File serving and rewrite rules are untouched.
 *
 * Kill switch: define( 'PDA_DISABLE_REST_MEDIA_FILTER', true ) or
 * add_filter( 'pda_enable_rest_media_filter', '__return_false' ).
 * Exemptions:  add_filter( 'pda_rest_media_exempt_ids', function ( $ids ) { $ids[] = 123; return $ids; } ).
 *
 * @package prevent-direct-access
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'PDA_Lite_REST_Media_Guard' ) ) :

    class PDA_Lite_REST_Media_Guard
    {
        const QUERY_VAR       = 'pda_rest_hide_protected';
        const FILTER_ENABLE   = 'pda_enable_rest_media_filter';
        const FILTER_EXEMPT   = 'pda_rest_media_exempt_ids';
        const META_PROTECTION = '_pda_protection';

        /**
         * @var bool
         */
        private static $registered = false;

        /**
         * Register hooks unless Gold is licensed or the guard is disabled.
         *
         * @return bool
         */
        public static function maybe_register()
        {
            if ( self::$registered ) {
                return true;
            }
            if ( defined( 'PDA_GOLD_V3_VERSION' ) && get_option( 'pda_is_licensed' ) ) {
                return false;
            }
            if ( class_exists( 'PDA_REST_Media_Guard' ) && PDA_REST_Media_Guard::is_registered() ) {
                return false;
            }

            $default = ! ( defined( 'PDA_DISABLE_REST_MEDIA_FILTER' ) && PDA_DISABLE_REST_MEDIA_FILTER );
            if ( ! apply_filters( self::FILTER_ENABLE, $default ) ) {
                return false;
            }

            add_filter( 'rest_attachment_query', array( __CLASS__, 'flag_rest_query' ), 10, 2 );
            add_filter( 'posts_where', array( __CLASS__, 'posts_where' ), 10, 2 );
            add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'guard_single_item' ), 10, 3 );

            self::$registered = true;

            return true;
        }

        /**
         * @return bool
         */
        public static function is_registered()
        {
            return self::$registered;
        }

        /**
         * @param array           $args    WP_Query args.
         * @param WP_REST_Request $request Request.
         *
         * @return array
         */
        public static function flag_rest_query( $args, $request )
        {
            if ( is_array( $args ) && ! is_user_logged_in() ) {
                $args[ self::QUERY_VAR ] = 1;
            }

            return $args;
        }

        /**
         * @param string   $where WHERE clause.
         * @param WP_Query $query Query.
         *
         * @return string
         */
        public static function posts_where( $where, $query )
        {
            global $wpdb;

            if ( ! is_string( $where ) || ! ( $query instanceof WP_Query ) || ! $query->get( self::QUERY_VAR ) ) {
                return $where;
            }
            if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
                return $where;
            }

            $sql = " AND {$wpdb->posts}.ID NOT IN ( SELECT pda_guard_pm.post_id FROM {$wpdb->postmeta} AS pda_guard_pm WHERE pda_guard_pm.meta_key = '" . esc_sql( self::META_PROTECTION ) . "' AND pda_guard_pm.meta_value = '1'";
            $exempt = self::exempt_ids();
            if ( ! empty( $exempt ) ) {
                $sql .= ' AND pda_guard_pm.post_id NOT IN (' . implode( ',', $exempt ) . ')';
            }
            $sql .= ' )';

            return $where . $sql;
        }

        /**
         * @param mixed           $response Existing response or null.
         * @param array           $handler  Handler.
         * @param WP_REST_Request $request  Request.
         *
         * @return mixed
         */
        public static function guard_single_item( $response, $handler, $request )
        {
            // HEAD is routed by core to the GET handler while keeping its method name, so both are checked.
            if ( null !== $response || ! ( $request instanceof WP_REST_Request ) || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
                return $response;
            }

            $callback = ( is_array( $handler ) && isset( $handler['callback'] ) ) ? $handler['callback'] : null;
            if ( ! is_array( $callback ) || ! isset( $callback[0], $callback[1] ) || 'get_item' !== $callback[1] || ! ( $callback[0] instanceof WP_REST_Attachments_Controller ) ) {
                return $response;
            }

            if ( is_user_logged_in() ) {
                return $response;
            }

            $id = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
            if ( $id && self::is_hidden( $id ) ) {
                return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.' ), array( 'status' => 404 ) );
            }

            return $response;
        }

        /**
         * @param int $id Attachment ID.
         *
         * @return bool
         */
        public static function is_hidden( $id )
        {
            $id = absint( $id );
            if ( ! $id || '1' !== (string) get_post_meta( $id, self::META_PROTECTION, true ) ) {
                return false;
            }

            return ! in_array( $id, self::exempt_ids(), true );
        }

        /**
         * @return int[]
         */
        private static function exempt_ids()
        {
            $ids = apply_filters( self::FILTER_EXEMPT, array() );
            if ( ! is_array( $ids ) ) {
                return array();
            }

            return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
        }
    }

endif;
