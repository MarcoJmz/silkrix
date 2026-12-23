<?php
/**
 * Tests for the filters and rows of "wp silkrix list".
 *
 * @package Silkrix
 */

use Silkrix\Cli;
use Silkrix\Data\LinkRepository;
use Silkrix\Data\ReportQuery;
use Silkrix\Installer;

/**
 * The parts of the command that do not need WP-CLI.
 */
class CliTest extends WP_UnitTestCase {

	/**
	 * Two posts: a redirect that ends in a 404, used twice, and a domain that is gone.
	 */
	public function set_up() {
		parent::set_up();

		Installer::reset_data();

		self::factory()->post->create( array( 'post_content' => '<p><a href="https://a.test/old">1</a> <a href="https://a.test/old#x">2</a></p>' ) );
		self::factory()->post->create( array( 'post_content' => '<p><a href="https://b.test/">3</a> <a href="https://c.test/">4</a></p>' ) );

		$chain = wp_json_encode(
			array(
				array(
					'url'  => 'https://a.test/old',
					'code' => 301,
				),
			)
		);

		$this->save(
			'https://a.test/old',
			array(
				'status'         => 'broken',
				'http_code'      => 404,
				'final_url'      => 'https://a.test/new',
				'redirect_chain' => $chain,
			)
		);
		$this->save(
			'https://b.test/',
			array(
				'status'     => 'broken',
				'error_code' => 'dns',
			)
		);
		$this->save(
			'https://c.test/',
			array(
				'status'    => 'ok',
				'http_code' => 200,
			)
		);
	}

	/**
	 * Saves the result of a check.
	 *
	 * @param string $url URL.
	 * @param array  $row Columns.
	 */
	private function save( $url, array $row ) {
		$links = new LinkRepository();
		$links->save_check( (int) $links->get_by_url( $url )->id, $row );
	}

	/**
	 * Rows for some arguments.
	 *
	 * @param array $assoc_args Named arguments.
	 * @param bool  $by_url     One row per URL.
	 * @param int   $limit      Maximum rows.
	 * @return array
	 */
	private function rows( array $assoc_args = array(), $by_url = false, $limit = 0 ) {
		return Cli::list_rows( Cli::list_filters( $assoc_args ), $by_url, $limit );
	}

	/**
	 * Without arguments, one row per broken link, with its IDs and path.
	 */
	public function test_broken_links_by_default() {
		$rows = $this->rows();

		$this->assertSame( array( 'https://a.test/old', 'https://a.test/old', 'https://b.test/' ), wp_list_pluck( $rows, 'url' ) );
		$this->assertSame( array( '301 > 404', '301 > 404', 'dns' ), wp_list_pluck( $rows, 'path' ) );
		$this->assertCount( 3, array_unique( wp_list_pluck( $rows, 'id' ) ) );
		$this->assertSame( $rows[0]['link_id'], $rows[1]['link_id'] );
	}

	/**
	 * One row per URL has the link ID and the counts.
	 */
	public function test_by_url() {
		$rows = $this->rows( array(), true );

		$this->assertSame( array( 'https://a.test/old', 'https://b.test/' ), wp_list_pluck( $rows, 'url' ) );
		$this->assertSame( (string) ( new LinkRepository() )->get_by_url( 'https://a.test/old' )->id, (string) $rows[0]['link_id'] );
		$this->assertSame( '2', $rows[0]['instances'] );
		$this->assertSame( '1', $rows[0]['posts'] );
	}

	/**
	 * Filters and limit.
	 */
	public function test_filters_and_limit() {
		$this->assertCount( 4, $this->rows( array( 'status' => 'all' ) ) );
		$this->assertCount( 4, $this->rows( array( 'status' => 'broken,ok' ) ) );
		$this->assertCount( 1, $this->rows( array( 'host' => 'b.test' ) ) );
		$this->assertCount( 0, $this->rows( array( 'scope' => 'internal' ) ) );
		$this->assertCount( 0, $this->rows( array( 'post-type' => 'page' ) ) );
		$this->assertCount( 0, $this->rows( array( 'element' => 'image,button' ) ) );
		$this->assertCount( 2, $this->rows( array( 'search' => '/old' ) ) );
		$this->assertCount( 2, $this->rows( array( 'status' => 'all' ), false, 2 ) );
	}

	/**
	 * A value that is not valid is an error, not a longer list.
	 */
	public function test_unknown_values_are_errors() {
		$bad = array(
			array( 'status' => 'brokn' ),
			array( 'status' => 'broken,404' ),
			array( 'status' => '' ),
			array( 'status' => 'ignored,ok' ),
			array( 'element' => 'links' ),
			array( 'post-type' => 'nope' ),
		);

		foreach ( $bad as $assoc_args ) {
			$this->assertWPError( Cli::list_filters( $assoc_args ), wp_json_encode( $assoc_args ) );
		}

		$this->assertSame( ReportQuery::STATUSES, Cli::list_filters( array( 'status' => 'all' ) )['status'] );
	}
}
