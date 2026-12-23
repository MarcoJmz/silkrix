<?php
/**
 * Resolves internal links without HTTP.
 *
 * @package Silkrix
 */

namespace Silkrix;

/**
 * Checks whether an internal URL points to existing content, using the database.
 *
 * Only a URL written exactly like the site's own address for that content
 * resolves. Any other form of it (http on an https site, a missing trailing
 * slash, `?p=123`) usually redirects, and a URL that matches no content may
 * belong to another plugin's route, so the Checker requests both over HTTP. A
 * 404 from that request is broken at once, with no confirmation wait.
 */
class InternalResolver {

	/**
	 * No content found for the URL.
	 */
	const UNKNOWN = 'unknown';

	/**
	 * The content exists, but the URL is not its own address.
	 */
	const VARIANT = 'variant';

	/**
	 * The content exists and the URL is its own address.
	 */
	const CANONICAL = 'canonical';

	/**
	 * Whether an internal URL is known to work without a redirect.
	 *
	 * @param string $url Normalized internal URL.
	 * @return bool True when it is the address of existing content; false when HTTP must decide.
	 */
	public function resolves( $url ) {
		return self::CANONICAL === $this->lookup( $url );
	}

	/**
	 * Looks up the content behind an internal URL.
	 *
	 * @param string $url Normalized internal URL.
	 * @return string UNKNOWN, VARIANT or CANONICAL.
	 */
	public function lookup( $url ) {
		$parts = wp_parse_url( $url );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
		$query = isset( $parts['query'] ) ? $parts['query'] : '';
		$home  = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home  = is_string( $home ) ? $home : '/';

		// From the option: home_url() answers https on any https request.
		$same_scheme = wp_parse_url( $url, PHP_URL_SCHEME ) === wp_parse_url( get_option( 'home' ), PHP_URL_SCHEME );

		if ( '' === $query && untrailingslashit( $path ) === untrailingslashit( $home ) ) {
			return $this->found( $same_scheme && $path === $home );
		}

		$post_id = url_to_postid( $url );

		if ( $post_id ) {
			$status = get_post_status( $post_id );

			// Private and draft content gives visitors a 404: let HTTP decide.
			if ( 'publish' === $status || ( 'attachment' === get_post_type( $post_id ) && 'inherit' === $status ) ) {
				// Attachment pages redirect to the file unless the site turned them on.
				return $this->found( $same_scheme && 'publish' === $status && $this->same_path( $path, get_permalink( $post_id ) ) );
			}
		}

		if ( $this->upload_exists( $url ) ) {
			return $this->found( $same_scheme );
		}

		$term_path = '' === $query ? $this->term_path( $path ) : null;

		return null === $term_path ? self::UNKNOWN : $this->found( $same_scheme && $this->same_path( $path, $term_path ) );
	}

	/**
	 * Answer for a URL whose content exists.
	 *
	 * @param bool $canonical Whether the URL is the content's own address.
	 * @return string
	 */
	private function found( $canonical ) {
		return $canonical ? self::CANONICAL : self::VARIANT;
	}

	/**
	 * Whether a path is the path of a URL, however its characters are encoded.
	 *
	 * @param string       $path Path.
	 * @param string|false $url  URL or path to compare with.
	 * @return bool
	 */
	private function same_path( $path, $url ) {
		$other = is_string( $url ) ? wp_parse_url( $url, PHP_URL_PATH ) : null;

		return rawurldecode( $path ) === rawurldecode( is_string( $other ) ? $other : '/' );
	}

	/**
	 * Whether a URL inside the uploads folder is a file on disk.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function upload_exists( $url ) {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return false;
		}

		$base = set_url_scheme( trailingslashit( $uploads['baseurl'] ), 'https' );
		$url  = set_url_scheme( strtok( $url, '?' ), 'https' );

		if ( 0 !== strpos( $url, $base ) ) {
			return false;
		}

		$relative = rawurldecode( substr( $url, strlen( $base ) ) );

		if ( '' === $relative || false !== strpos( $relative, '..' ) ) {
			return false;
		}

		return is_file( trailingslashit( $uploads['basedir'] ) . $relative );
	}

	/**
	 * Own path of the term archive that a path points to, like /category/news/.
	 *
	 * @param string $path URL path.
	 * @return string|null Path, with the same page number; null when no term matches.
	 */
	private function term_path( $path ) {
		$home     = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home     = is_string( $home ) ? trailingslashit( $home ) : '/';
		$path     = '/' . ltrim( 0 === strpos( $path, $home ) ? substr( $path, strlen( $home ) ) : $path, '/' );
		$segments = array_values( array_filter( explode( '/', trim( $path, '/' ) ), 'strlen' ) );

		if ( count( $segments ) < 2 ) {
			return null;
		}

		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$slug = is_array( $taxonomy->rewrite ) && ! empty( $taxonomy->rewrite['slug'] ) ? trim( $taxonomy->rewrite['slug'], '/' ) : '';

			if ( '' === $slug ) {
				continue;
			}

			$slug_parts = explode( '/', $slug );

			if ( array_slice( $segments, 0, count( $slug_parts ) ) !== $slug_parts ) {
				continue;
			}

			$rest = array_slice( $segments, count( $slug_parts ) );

			$paged = '';

			// Skip pagination: /category/news/page/2/.
			if ( count( $rest ) >= 2 && 'page' === $rest[ count( $rest ) - 2 ] ) {
				$paged = 'page/' . end( $rest );
				$rest  = array_slice( $rest, 0, -2 );
			}

			if ( empty( $rest ) ) {
				continue;
			}

			$term = get_term_by( 'slug', sanitize_title( rawurldecode( end( $rest ) ) ), $taxonomy->name );

			if ( $term ) {
				$link = get_term_link( $term );
				$own  = is_wp_error( $link ) ? null : wp_parse_url( $link, PHP_URL_PATH );
				$own  = is_string( $own ) ? $own : '/';

				return '' === $paged ? $own : user_trailingslashit( trailingslashit( $own ) . $paged, 'paged' );
			}
		}

		return null;
	}
}
