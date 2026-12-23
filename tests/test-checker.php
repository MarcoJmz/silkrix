<?php
/**
 * Tests for Checker, InternalResolver, HostRules and WpHttpClient.
 *
 * @package Silkrix
 */

use Silkrix\Checker;
use Silkrix\Data\LinkRepository;
use Silkrix\HostRules;
use Silkrix\Http\WpHttpClient;
use Silkrix\Installer;
use Silkrix\InternalResolver;
use Silkrix\ScanController;
use Silkrix\Scheduler;
use Silkrix\UrlNormalizer;

/**
 * Checker tests with a scripted HTTP client and a fake clock.
 */
class CheckerTest extends WP_UnitTestCase {

	/**
	 * URL rows.
	 *
	 * @var LinkRepository
	 */
	private $links;

	/**
	 * Fake clock.
	 *
	 * @var Silkrix_Test_Clock
	 */
	private $clock;

	/**
	 * Sets up the repository and the clock, and empties the links table.
	 */
	public function set_up() {
		parent::set_up();

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::table( 'links' ) ) );

		$this->links = new LinkRepository();
		// A few seconds ahead, so URLs added during the test are already due.
		$this->clock = new Silkrix_Test_Clock( time() + 5 );
	}

	/**
	 * Adds a due URL and returns its row ID.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	private function add( $url ) {
		$normalizer = new UrlNormalizer();

		return $this->links->find_or_create( $url, sha1( $url ), UrlNormalizer::host( $url ), $normalizer->is_internal( $url ) );
	}

	/**
	 * Creates a checker with a scripted client.
	 *
	 * @param Silkrix_Test_Http_Client $client Client.
	 * @param HostRules|null           $rules  Host rules.
	 * @return Checker
	 */
	private function checker( $client, $rules = null ) {
		return new Checker(
			$client,
			$this->links,
			new InternalResolver(),
			$rules ? $rules : new HostRules( array() ),
			array( $this->clock, 'now' ),
			array( $this->clock, 'sleep' )
		);
	}

	/**
	 * A 200 on HEAD is ok after one request.
	 */
	public function test_head_ok() {
		$id     = $this->add( 'https://ok.test/' );
		$client = new Silkrix_Test_Http_Client( array( 'HEAD https://ok.test/' => Silkrix_Test_Http_Client::response( 200 ) ) );

		$this->assertSame( 1, $this->checker( $client )->run_batch() );
		$this->assertSame( array( 'HEAD https://ok.test/' ), $client->sent() );

		$link = $this->links->get( $id );
		$this->assertSame( 'ok', $link->status );
		$this->assertSame( '200', $link->http_code );
		$this->assertStringContainsString( 'Silkrix/', $client->requests[0]['user_agent'] );
	}

	/**
	 * Servers that refuse HEAD are retried with GET.
	 */
	public function test_head_refused_retries_with_get() {
		$id     = $this->add( 'https://nohead.test/' );
		$client = new Silkrix_Test_Http_Client(
			array(
				'HEAD https://nohead.test/' => Silkrix_Test_Http_Client::response( 405 ),
				'GET https://nohead.test/'  => Silkrix_Test_Http_Client::response( 200 ),
			)
		);

		$this->checker( $client )->run_batch();

		$this->assertSame( array( 'HEAD https://nohead.test/', 'GET https://nohead.test/' ), $client->sent() );
		$this->assertSame( 'ok', $this->links->get( $id )->status );
	}

	/**
	 * Redirects are followed by hand and the whole chain is stored.
	 */
	public function test_redirect_chain() {
		$id     = $this->add( 'http://old.test/a' );
		$client = new Silkrix_Test_Http_Client(
			array(
				'http://old.test/a'  => Silkrix_Test_Http_Client::response( 301, array( 'location' => 'https://old.test/a' ) ),
				'https://old.test/a' => Silkrix_Test_Http_Client::response( 302, array( 'location' => '/b' ) ),
				'https://old.test/b' => Silkrix_Test_Http_Client::response( 200 ),
			)
		);

		$this->checker( $client )->run_batch();

		$link = $this->links->get( $id );
		$this->assertSame( 'redirect', $link->status );
		$this->assertSame( 'https://old.test/b', $link->final_url );
		$this->assertSame(
			array(
				array(
					'url'  => 'http://old.test/a',
					'code' => 301,
				),
				array(
					'url'  => 'https://old.test/a',
					'code' => 302,
				),
			),
			json_decode( $link->redirect_chain, true )
		);
	}

	/**
	 * A redirect to a 404 is broken and shows its path; a later plain 404 does not.
	 */
	public function test_redirect_to_404_keeps_its_path() {
		$id    = $this->add( 'https://moved.test/a' );
		$moved = array(
			'https://moved.test/a' => Silkrix_Test_Http_Client::response( 301, array( 'location' => '/b' ) ),
			'https://moved.test/b' => Silkrix_Test_Http_Client::response( 404 ),
		);

		$this->checker( new Silkrix_Test_Http_Client( $moved ) )->check_now( $id );
		$link = $this->checker( new Silkrix_Test_Http_Client( $moved ) )->check_now( $id );

		$this->assertSame( 'broken', $link->status );
		$this->assertSame( 'https://moved.test/b', $link->final_url );
		$this->assertSame( array( 301 ), wp_list_pluck( json_decode( $link->redirect_chain, true ), 'code' ) );

		$gone = new Silkrix_Test_Http_Client( array( 'https://moved.test/a' => Silkrix_Test_Http_Client::response( 404 ) ) );
		$link = $this->checker( $gone )->check_now( $id );

		$this->assertSame( 'broken', $link->status );
		$this->assertNull( $link->final_url );
		$this->assertNull( $link->redirect_chain );
	}

	/**
	 * More than 5 redirects stop as a redirect loop (unverifiable).
	 */
	public function test_redirect_loop_stops() {
		$id     = $this->add( 'https://loop.test/' );
		$client = new Silkrix_Test_Http_Client( array( 'https://loop.test/' => Silkrix_Test_Http_Client::response( 302, array( 'location' => 'https://loop.test/' ) ) ) );

		$this->checker( $client )->run_batch();

		$this->assertCount( Checker::MAX_REDIRECTS + 1, $client->requests );
		$this->assertSame( 'too_many_redirects', $this->links->get( $id )->error_code );
		$this->assertSame( 'unverifiable', $this->links->get( $id )->status );
	}

	/**
	 * A 404 is retried 30–60 s later with GET and a plain browser User-Agent, then broken.
	 */
	public function test_404_is_confirmed_with_get_and_another_user_agent() {
		$id     = $this->add( 'https://gone.test/x' );
		$client = new Silkrix_Test_Http_Client( array( 'https://gone.test/x' => Silkrix_Test_Http_Client::response( 404 ) ) );

		$checker = $this->checker( $client );
		$checker->run_batch();

		$this->assertSame( 'pending', $this->links->get( $id )->status );
		$this->assertSame( 0, $checker->run_batch(), 'The confirmation is not due yet.' );

		$this->clock->advance( 46 );
		$checker->run_batch();

		$last = end( $client->requests );
		$this->assertSame( 'GET', $last['method'] );
		$this->assertSame( Checker::browser_user_agent(), $last['user_agent'] );
		$this->assertSame( 'broken', $this->links->get( $id )->status );
	}

	/**
	 * An invalid certificate is retried without verification and flagged.
	 */
	public function test_invalid_certificate_is_flagged() {
		$id     = $this->add( 'https://expired.test/' );
		$client = new Silkrix_Test_Http_Client(
			array(
				'https://expired.test/' => array(
					Silkrix_Test_Http_Client::error( 'ssl' ),
					Silkrix_Test_Http_Client::response( 200 ),
				),
			)
		);

		$this->checker( $client )->run_batch();

		$this->assertTrue( $client->requests[0]['verify_ssl'] );
		$this->assertFalse( $client->requests[1]['verify_ssl'] );
		$link = $this->links->get( $id );
		$this->assertSame( 'ok', $link->status );
		$this->assertSame( '1', $link->ssl_invalid );
	}

	/**
	 * A Cloudflare challenge is unverifiable, not broken.
	 */
	public function test_cloudflare_challenge_is_unverifiable() {
		$id     = $this->add( 'https://cf.test/' );
		$client = new Silkrix_Test_Http_Client(
			array(
				'https://cf.test/' => Silkrix_Test_Http_Client::response(
					403,
					array(
						'server'       => 'cloudflare',
						'cf-mitigated' => 'challenge',
					),
					'<title>Just a moment...</title>'
				),
			)
		);

		$this->checker( $client )->run_batch();

		$this->assertSame( 'unverifiable', $this->links->get( $id )->status );
	}

	/**
	 * Host rules: excluded hosts leave the queue, "always unverifiable" ones are never requested.
	 */
	public function test_host_rules() {
		$excluded = $this->add( 'https://www.excluido.test/a' );
		$blocked  = $this->add( 'https://facebook.test/page' );
		$client   = new Silkrix_Test_Http_Client( array() );
		$rules    = new HostRules(
			array(
				HostRules::EXCLUDE      => array( 'excluido.test' ),
				HostRules::UNVERIFIABLE => array( 'facebook.test' ),
			)
		);

		$this->checker( $client, $rules )->run_batch();

		$this->assertSame( array(), $client->requests );
		$this->assertSame( '1', $this->links->get( $excluded )->ignored );
		$this->assertSame( 'unverifiable', $this->links->get( $blocked )->status );
		$this->assertSame( 'host_rule', $this->links->get( $blocked )->error_code );
		$this->assertSame( array(), $this->links->due( gmdate( 'Y-m-d H:i:s', (int) $this->clock->time ), 10 ) );
	}

	/**
	 * Internal links to existing content are ok without any request.
	 */
	public function test_internal_link_resolved_without_http() {
		$post_id = self::factory()->post->create();
		$id      = $this->add( get_permalink( $post_id ) );
		$client  = new Silkrix_Test_Http_Client( array() );

		$this->checker( $client )->run_batch();

		$this->assertSame( array(), $client->requests );
		$this->assertSame( 'ok', $this->links->get( $id )->status );
	}

	/**
	 * Other forms of an internal address are requested, so their redirect is found.
	 */
	public function test_internal_redirects_are_found() {
		$this->set_permalink_structure( '/%postname%/' );
		$post_id   = self::factory()->post->create( array( 'post_name' => 'destino' ) );
		$permalink = get_permalink( $post_id );
		$other     = array(
			'http'  => 'https',
			'https' => 'http',
		);
		$forms     = array(
			set_url_scheme( $permalink, $other[ wp_parse_url( $permalink, PHP_URL_SCHEME ) ] ),
			untrailingslashit( $permalink ),
			home_url( '/?p=' . $post_id ),
		);

		foreach ( $forms as $url ) {
			$id     = $this->add( $url );
			$client = new Silkrix_Test_Http_Client( array( $url => Silkrix_Test_Http_Client::response( 301, array( 'location' => $permalink ) ) ) );
			$link   = $this->checker( $client )->check_now( $id );

			$this->assertSame( 'redirect', $link->status, $url );
			$this->assertSame( $permalink, $link->final_url, $url );
		}
	}

	/**
	 * A site that cannot request itself, or has a password, does not turn existing content into a problem.
	 */
	public function test_internal_variant_without_useful_answer_is_ok() {
		$this->set_permalink_structure( '/%postname%/' );
		$url = untrailingslashit( get_permalink( self::factory()->post->create( array( 'post_name' => 'destino' ) ) ) );
		$id  = $this->add( $url );

		$answers = array(
			'ok'           => array(
				Silkrix_Test_Http_Client::response( 401 ),
				Silkrix_Test_Http_Client::error( 'timeout' ),
				Silkrix_Test_Http_Client::error( 'dns' ),
			),
			'unverifiable' => array( Silkrix_Test_Http_Client::response( 301, array( 'location' => $url ) ) ),
		);

		foreach ( $answers as $status => $responses ) {
			foreach ( $responses as $response ) {
				$link = $this->checker( new Silkrix_Test_Http_Client( array( $url => $response ) ) )->check_now( $id );
				$this->assertSame( $status, $link->status );
			}
		}
	}

	/**
	 * An unresolved internal link is requested; its 404 is broken at once.
	 */
	public function test_unresolved_internal_404_is_broken_at_once() {
		$url    = home_url( '/no-existe/' );
		$id     = $this->add( $url );
		$client = new Silkrix_Test_Http_Client( array( $url => Silkrix_Test_Http_Client::response( 404 ) ) );

		$this->checker( $client )->run_batch();

		$this->assertNotEmpty( $client->requests );
		$this->assertSame( 'broken', $this->links->get( $id )->status );
	}

	/**
	 * One request per round, and never two to the same host within a second.
	 */
	public function test_round_size_and_host_courtesy() {
		foreach ( array( 'a', 'b' ) as $host ) {
			$this->add( "https://{$host}.test/1" );
		}
		$this->add( 'https://a.test/2' );

		$client = new Silkrix_Test_Http_Client( array(), $this->clock );
		$this->assertSame( 3, $this->checker( $client )->run_batch() );

		$rounds = array_count_values( wp_list_pluck( $client->requests, 'round' ) );
		$this->assertLessThanOrEqual( Checker::PER_ROUND, max( $rounds ) );

		$times_by_host = array();
		foreach ( $client->requests as $request ) {
			$times_by_host[ wp_parse_url( $request['url'], PHP_URL_HOST ) ][] = $request['round'];
		}
		$this->assertCount( 2, $times_by_host['a.test'] );
		$this->assertNotSame( $times_by_host['a.test'][0], $times_by_host['a.test'][1] );
		$this->assertNotEmpty( $this->clock->sleeps, 'The second request to a.test waited.' );
		$this->assertGreaterThanOrEqual( 0.79, array_sum( $this->clock->sleeps ) );
	}

	/**
	 * When the time budget runs out, unfinished URLs stay due for the next batch.
	 */
	public function test_budget_leaves_unfinished_urls_due() {
		$this->add( 'https://slow-b.test/' );
		$this->add( 'https://slow-a.test/' );
		$client = new Silkrix_Test_Http_Client(
			array(
				'https://slow-a.test/' => Silkrix_Test_Http_Client::response( 302, array( 'location' => 'https://slow-a.test/next' ) ),
			),
			$this->clock
		);

		// A budget smaller than one simulated round (0.2 s) allows a single round.
		$saved = $this->checker( $client )->run_batch( 25, 0.1 );

		$this->assertSame( 1, $saved, 'slow-b answered in the first round; slow-a was not requested.' );
		$this->assertCount( 1, $this->links->due( gmdate( 'Y-m-d H:i:s', (int) $this->clock->time ), 10 ) );
	}

	/**
	 * Unresponsive URLs at the front of the queue do not stop a scan.
	 *
	 * Taken from a real site where every step ended with nothing saved: a few
	 * certificate errors that need three requests, then servers that never
	 * answer.
	 *
	 * @dataProvider budgets
	 *
	 * @param int $budget Seconds per batch.
	 */
	public function test_unresponsive_urls_do_not_stop_the_queue( $budget ) {
		$script = array();

		foreach ( array( 'ssl-a', 'ssl-b', 'dead-a', 'dead-b', 'dead-c' ) as $host ) {
			$this->add( "https://{$host}.test/" );
			$script[ "https://{$host}.test/" ] = 0 === strpos( $host, 'ssl' )
				? Silkrix_Test_Http_Client::error( 'ssl' )
				: Silkrix_Test_Http_Client::error( 'timeout', 10 );
		}

		for ( $i = 0; $i < 30; $i++ ) {
			$this->add( "https://ok-{$i}.test/" );
		}

		$checker = $this->checker( new Silkrix_Test_Http_Client( $script, $this->clock ) );
		$total   = 0;

		for ( $batch = 0; $batch < 12 && $total < 35; $batch++ ) {
			$start  = $this->clock->time;
			$saved  = $checker->run_batch( 25, $budget );
			$total += $saved;

			$this->assertGreaterThan( 0, $saved, "Batch {$batch} saved nothing." );
			$this->assertLessThan( ScanController::LOCK_TTL, $this->clock->time - $start );
		}

		$this->assertSame( 35, $total );
		$this->assertSame( 'timeout', $this->links->get_by_url( 'https://dead-a.test/' )->error_code );
		$this->assertSame( 'unverifiable', $this->links->get_by_url( 'https://dead-a.test/' )->status );
		$this->assertSame( 'ok', $this->links->get_by_url( 'https://ok-29.test/' )->status );
	}

	/**
	 * Budgets of a step from the screen and from WP-Cron.
	 *
	 * @return array<string, int[]>
	 */
	public function budgets() {
		return array(
			'screen' => array( ScanController::STEP_BUDGET ),
			'cron'   => array( Scheduler::STEP_BUDGET ),
		);
	}

	/**
	 * A slow URL left unfinished goes behind the URLs that were waiting.
	 */
	public function test_slow_url_goes_to_the_back_of_the_queue() {
		$slow   = $this->add( 'https://dead.test/' );
		$quick  = $this->add( 'https://quick.test/' );
		$script = array(
			'https://dead.test/'       => Silkrix_Test_Http_Client::error( 'timeout', 10 ),
			'HEAD https://quick.test/' => Silkrix_Test_Http_Client::response( 405 ),
		);

		$this->clock->advance( 60 );
		$this->assertSame( 1, $this->checker( new Silkrix_Test_Http_Client( $script, $this->clock ) )->run_batch( 25, 8 ) );
		$this->assertSame( 'ok', $this->links->get( $quick )->status );

		$waiting = $this->add( 'https://waiting.test/' );
		$due     = $this->links->due( gmdate( 'Y-m-d H:i:s', (int) $this->clock->time ), 10 );

		$this->assertSame( array( $waiting, $slow ), array_map( 'intval', wp_list_pluck( $due, 'id' ) ) );
		$this->assertNull( $this->links->get( $slow )->last_checked_at, 'It has not been checked yet.' );
	}

	/**
	 * A URL that is still going after the grace time is saved as a timeout.
	 */
	public function test_endless_slow_redirects_end_as_a_timeout() {
		$id   = $this->add( 'https://crawl.test/' );
		$slow = Silkrix_Test_Http_Client::response( 302, array( 'location' => 'https://crawl.test/' ) ) + array( 'time' => 9 );

		$start = $this->clock->time;
		$saved = $this->checker( new Silkrix_Test_Http_Client( array( 'https://crawl.test/' => $slow ), $this->clock ) )->run_batch( 25, 8 );

		$this->assertSame( 1, $saved );
		$this->assertLessThan( 40, $this->clock->time - $start );
		$this->assertSame( 'timeout', $this->links->get( $id )->error_code );
		$this->assertSame( 'unverifiable', $this->links->get( $id )->status );
	}

	/**
	 * Results are saved one by one, not at the end of the batch.
	 */
	public function test_results_survive_a_batch_that_dies() {
		$first = $this->add( 'https://first.test/' );
		$this->add( 'https://second.test/' );

		$client = new class( array() ) extends Silkrix_Test_Http_Client {
			/**
			 * Dies on the second request.
			 *
			 * @param array $requests Requests.
			 * @return array
			 * @throws RuntimeException On the second request.
			 */
			public function send( array $requests ) {
				if ( 1 === $this->rounds ) {
					throw new RuntimeException( 'Killed' );
				}

				return parent::send( $requests );
			}
		};

		try {
			$this->checker( $client )->run_batch();
			$this->fail( 'The batch should have died.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'ok', $this->links->get( $first )->status );
		}
	}

	/**
	 * Check now returns the updated row.
	 */
	public function test_check_now() {
		$id     = $this->add( 'https://ahora.test/' );
		$client = new Silkrix_Test_Http_Client( array( 'https://ahora.test/' => Silkrix_Test_Http_Client::response( 410 ) ) );

		$row = $this->checker( $client )->check_now( $id );

		$this->assertSame( '410', $row->http_code );
		$this->assertSame( '1', $row->fail_count );
		$this->assertNull( $this->checker( $client )->check_now( 999999 ) );
	}

	/*
	 * InternalResolver.
	 */

	/**
	 * Home, published posts, pages, uploads on disk and term archives resolve; the rest does not.
	 */
	public function test_internal_resolver() {
		$resolver = new InternalResolver();
		$post     = self::factory()->post->create();
		$page     = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$draft    = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$category = self::factory()->category->create( array( 'slug' => 'noticias' ) );

		$this->set_permalink_structure( '/%postname%/' );

		// Taxonomies registered under plain permalinks have no rewrite slug; re-register them.
		create_initial_taxonomies();

		$uploads = wp_get_upload_dir();
		wp_mkdir_p( $uploads['basedir'] . '/2026/11' );
		file_put_contents( $uploads['basedir'] . '/2026/11/silkrix-test.pdf', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->assertTrue( $resolver->resolves( home_url( '/' ) ) );
		$this->assertTrue( $resolver->resolves( get_permalink( $post ) ) );
		$this->assertTrue( $resolver->resolves( get_permalink( $page ) ) );
		$this->assertTrue( $resolver->resolves( $uploads['baseurl'] . '/2026/11/silkrix-test.pdf' ) );
		$this->assertTrue( $resolver->resolves( get_category_link( $category ) ) );
		$this->assertTrue( $resolver->resolves( home_url( '/category/noticias/page/2/' ) ) );

		$this->assertFalse( $resolver->resolves( home_url( '/no-existe/' ) ) );
		$this->assertFalse( $resolver->resolves( $uploads['baseurl'] . '/2026/11/falta.pdf' ) );
		$this->assertFalse( $resolver->resolves( $uploads['baseurl'] . '/../wp-config.php' ) );
		$this->assertFalse( $resolver->resolves( home_url( '/category/otra/' ) ) );
		$this->assertFalse( $resolver->resolves( home_url( '/?p=' . $draft ) ) );

		$this->assertSame( InternalResolver::VARIANT, $resolver->lookup( untrailingslashit( get_permalink( $post ) ) ) );
		$this->assertSame( InternalResolver::VARIANT, $resolver->lookup( untrailingslashit( get_category_link( $category ) ) ) );
		$this->assertSame( InternalResolver::VARIANT, $resolver->lookup( home_url( '/category/noticias/page/2' ) ) );
		$this->assertSame( InternalResolver::UNKNOWN, $resolver->lookup( home_url( '/no-existe/' ) ) );

		$accented = self::factory()->post->create( array( 'post_title' => 'こんにちは' ) );
		$this->assertTrue( $resolver->resolves( rawurldecode( get_permalink( $accented ) ) ), 'Encoding is not another address.' );

		wp_delete_file( $uploads['basedir'] . '/2026/11/silkrix-test.pdf' );
	}

	/*
	 * HostRules and error mapping.
	 */

	/**
	 * A rule covers the host and its subdomains, and exclusion wins.
	 */
	public function test_host_rule_matching() {
		$rules = new HostRules(
			array(
				HostRules::UNVERIFIABLE => array( 'https://www.Facebook.com/', 'linkedin.com', 'both.test' ),
				HostRules::EXCLUDE      => array( '.both.test', 'cdn.example.test:443' ),
			)
		);

		$this->assertSame( HostRules::UNVERIFIABLE, $rules->rule_for( 'www.facebook.com' ) );
		$this->assertNull( $rules->rule_for( 'facebook.com' ), 'The rule was for www.facebook.com only.' );
		$this->assertSame( HostRules::UNVERIFIABLE, $rules->rule_for( 'es.linkedin.com' ) );
		$this->assertNull( $rules->rule_for( 'notlinkedin.com' ) );
		$this->assertSame( HostRules::EXCLUDE, $rules->rule_for( 'both.test' ) );
		$this->assertSame( HostRules::EXCLUDE, $rules->rule_for( 'cdn.example.test' ) );
	}

	/**
	 * Transport messages map to error codes.
	 */
	public function test_error_codes() {
		$this->assertSame( 'dns', WpHttpClient::error_code( 'cURL error 6: Could not resolve host: nope.invalid' ) );
		$this->assertSame( 'connection', WpHttpClient::error_code( 'cURL error 7: Failed to connect to x port 443' ) );
		$this->assertSame( 'timeout', WpHttpClient::error_code( 'cURL error 28: Operation timed out after 10001 milliseconds' ) );
		$this->assertSame( 'ssl', WpHttpClient::error_code( 'cURL error 60: SSL certificate problem: certificate has expired' ) );
		$this->assertSame( 'connection', WpHttpClient::error_code( 'cURL error 56: Recv failure: Connection reset by peer' ) );
		$this->assertSame( 'private_host', WpHttpClient::error_code( 'A valid URL was not provided.' ) );
		$this->assertSame( 'private_host', WpHttpClient::error_code( 'User has blocked requests through HTTP.', 'http_request_not_executed' ) );
	}

	/**
	 * Private and local addresses are refused before any request (SSRF protection).
	 */
	public function test_private_hosts_are_refused() {
		$responses = ( new WpHttpClient() )->send(
			array(
				'local' => array(
					'url'        => 'http://127.0.0.1:9/',
					'method'     => 'HEAD',
					'user_agent' => 'x',
					'verify_ssl' => true,
				),
				'lan'   => array(
					'url'        => 'http://192.168.1.10/',
					'method'     => 'HEAD',
					'user_agent' => 'x',
					'verify_ssl' => true,
				),
			)
		);

		$this->assertSame( 'private_host', $responses['local']['error'] );
		$this->assertSame( 'private_host', $responses['lan']['error'] );
	}

	/**
	 * Public hosts on non-standard ports are allowed; private ones stay refused on any port.
	 */
	public function test_non_standard_ports() {
		$this->assertNull( WpHttpClient::validation_error( 'https://93.184.215.14:3001/pdfs/ley.pdf' ) );
		$this->assertSame( 'private_host', WpHttpClient::validation_error( 'http://10.0.0.5:3001/' ) );
		$this->assertSame( 'private_host', WpHttpClient::validation_error( 'http://169.254.169.254/latest/meta-data/' ) );
		$this->assertSame( 'private_host', WpHttpClient::validation_error( 'http://169.254.169.254:8080/latest/meta-data/' ) );
		$this->assertSame( 'private_host', WpHttpClient::validation_error( 'http://100.64.0.1/' ) );
		$this->assertSame( 'private_host', WpHttpClient::validation_error( 'http://100.100.100.200/latest/meta-data/' ) );
		$this->assertNull( WpHttpClient::validation_error( 'http://100.128.0.1/' ), 'Just outside 100.64.0.0/10.' );
		$this->assertNull( WpHttpClient::validation_error( home_url( '/pagina/' ) ), 'The site itself is always allowed.' );
		$this->assertSame( 'private_host', WpHttpClient::validation_error( 'http://[::1]/' ) );
		$this->assertSame( 'private_host', WpHttpClient::validation_error( 'ftp://93.184.215.14/' ) );
		$this->assertSame( 'dns', WpHttpClient::validation_error( 'https://no-existe.invalid/' ) );
	}

	/**
	 * Requests go through the WordPress HTTP API, without redirects, and the filters are removed afterwards.
	 */
	public function test_requests_use_the_wordpress_http_api() {
		$seen = array();
		$mock = static function ( $pre, $args, $url ) use ( &$seen ) {
			$seen[] = array(
				'url'  => $url,
				'args' => $args,
			);

			return array(
				'headers'  => array( 'Location' => 'https://93.184.215.14:3001/b' ),
				'body'     => '',
				'response' => array(
					'code'    => 301,
					'message' => 'Moved Permanently',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		add_filter( 'pre_http_request', $mock, 10, 3 );

		$responses = ( new WpHttpClient() )->send(
			array(
				'a' => array(
					'url'        => 'https://93.184.215.14:3001/a',
					'method'     => 'HEAD',
					'user_agent' => 'Agent/1',
					'verify_ssl' => false,
				),
			)
		);

		remove_filter( 'pre_http_request', $mock, 10 );

		$this->assertCount( 1, $seen );
		$this->assertSame( 'HEAD', $seen[0]['args']['method'] );
		$this->assertSame( 0, $seen[0]['args']['redirection'] );
		$this->assertTrue( $seen[0]['args']['reject_unsafe_urls'] );
		$this->assertFalse( $seen[0]['args']['sslverify'] );
		$this->assertSame( 'Agent/1', $seen[0]['args']['user-agent'] );
		$this->assertSame( 301, $responses['a']['code'] );
		$this->assertSame( 'https://93.184.215.14:3001/b', $responses['a']['headers']['location'] );
		$this->assertNull( $responses['a']['error'] );
		$this->assertFalse( has_filter( 'http_allowed_safe_ports' ), 'The port filter is removed after the request.' );
		$this->assertFalse( has_action( 'http_api_curl' ), 'The address pin is removed after the request.' );
	}
}
