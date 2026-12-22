<?php
/**
 * Download-link tests for Bitbucket Cloud and Bitbucket Server.
 *
 * @package Git_Updater_Bitbucket
 */

use Fragen\Git_Updater\API\Bitbucket_API;
use Fragen\Git_Updater\API\Bitbucket_Server_API;
use Fragen\Git_Updater\DB\Repo_Cache_Table;

/**
 * Explicit branch switches target the requested branch even when it is primary.
 */
class Test_Bitbucket_Construct_Download_Link extends WP_UnitTestCase {

	/**
	 * Unique repo slug for this test.
	 *
	 * @var string
	 */
	private $slug;

	/**
	 * Set up each test.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->slug = 'gu-bitbucket-dl-' . wp_generate_password( 8, false );
		$this->ensure_cache_table();
	}

	/**
	 * Tear down each test.
	 */
	public function tearDown(): void {
		if ( class_exists( Repo_Cache_Table::class ) ) {
			Repo_Cache_Table::instance()->delete_repo( $this->slug );
		}
		parent::tearDown();
	}

	/**
	 * Create the repo cache table when the active core provides it.
	 */
	private function ensure_cache_table(): void {
		if ( ! class_exists( Repo_Cache_Table::class ) ) {
			return;
		}
		global $wpdb;
		$table = Repo_Cache_Table::instance();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table->table_name() ) ) !== $table->table_name() ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$table->install_table();
		}
	}

	/**
	 * Build a hydrated Bitbucket Cloud repo object.
	 *
	 * @return stdClass
	 */
	private function get_cloud_repo() {
		return (object) [
			'type'           => 'plugin',
			'git'            => 'bitbucket',
			'owner'          => 'afragen',
			'enterprise'     => null,
			'enterprise_api' => null,
			'slug'           => $this->slug,
			'branch'         => 'main',
			'primary_branch' => 'main',
			'branches'       => [ 'main' => [], 'develop' => [] ],
			'tags'           => [ '1.0.0' => '1.0.0' ],
			'newest_tag'     => '1.0.0',
			'release_asset'  => false,
		];
	}

	/**
	 * Build a hydrated Bitbucket Server repo object.
	 *
	 * @return stdClass
	 */
	private function get_server_repo() {
		return (object) [
			'type'           => 'plugin',
			'git'            => 'bitbucket',
			'owner'          => 'afragen',
			'enterprise'     => 'https://bb.example.com',
			'enterprise_api' => 'https://bb.example.com/rest/api',
			'slug'           => $this->slug,
			'branch'         => 'main',
			'primary_branch' => 'main',
			'branches'       => [ 'main' => [], 'develop' => [] ],
			'tags'           => [ '1.0.0' => '1.0.0' ],
			'newest_tag'     => '1.0.0',
			'release_asset'  => false,
		];
	}

	public function test_cloud_explicit_primary_branch_uses_branch_ref(): void {
		$api  = new Bitbucket_API( $this->get_cloud_repo() );
		$link = $api->construct_download_link( 'main' );

		$this->assertStringContainsString( "/afragen/{$this->slug}/get/main.zip", $link );
		$this->assertStringNotContainsString( '1.0.0.zip', $link );
	}

	public function test_cloud_default_update_uses_newest_tag(): void {
		$api  = new Bitbucket_API( $this->get_cloud_repo() );
		$link = $api->construct_download_link();

		$this->assertStringContainsString( "/afragen/{$this->slug}/get/1.0.0.zip", $link );
	}

	public function test_server_explicit_primary_branch_uses_branch_ref(): void {
		$api  = new Bitbucket_Server_API( $this->get_server_repo() );
		$link = $api->construct_download_link( 'main' );

		$this->assertStringContainsString( 'at=main', $link );
		$this->assertStringNotContainsString( 'at=1.0.0', $link );
	}

	public function test_server_default_update_uses_newest_tag(): void {
		$api  = new Bitbucket_Server_API( $this->get_server_repo() );
		$link = $api->construct_download_link();

		$this->assertStringContainsString( 'at=1.0.0', $link );
	}
}
