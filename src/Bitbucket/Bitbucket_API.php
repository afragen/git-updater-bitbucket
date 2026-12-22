<?php
/**
 * Git Updater - Bitbucket
 *
 * @author    Andy Fragen
 * @license   MIT
 * @link      https://github.com/afragen/git-updater-bitbucket
 * @package   git-updater-bitbucket
 */

namespace Fragen\Git_Updater\API;

use Fragen\Singleton;
use stdClass;

/*
 * Exit if called directly.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class Bitbucket_API
 *
 * Get remote data from a Bitbucket repo.
 *
 * @author  Andy Fragen
 */
class Bitbucket_API extends API implements API_Interface {
	/**
	 * Constructor.
	 *
	 * @access public
	 *
	 * @param null|stdClass $type plugin|theme.
	 */
	public function __construct( $type = null ) {
		parent::__construct();
		$this->type = $type;
		$this->settings_hook( $this );
		$this->add_settings_subtab();
		$this->add_install_fields( $this );
		$this->convert_user_pass_to_token();
	}

	/**
	 * Read the remote file and parse headers.
	 *
	 * @access public
	 *
	 * @param string $file The file.
	 *
	 * @return bool
	 */
	public function get_remote_info( $file ) {
		return $this->get_remote_api_info( 'bitbucket', "/2.0/repositories/:owner/:repo/src/:branch/{$file}" );
	}

	/**
	 * Get the remote info for tags.
	 *
	 * @access public
	 *
	 * @return bool|null
	 */
	public function get_remote_tag() {
		return $this->get_remote_api_tag( 'bitbucket', '/2.0/repositories/:owner/:repo/refs/tags' );
	}

	/**
	 * Read the remote CHANGES.md file.
	 *
	 * @access public

	 * @param null $changes The changelog filename - deprecated.
	 *
	 * @return bool|null
	 */
	public function get_remote_changes( $changes ) {
		return $this->get_remote_api_changes( 'bitbucket', $changes, '/2.0/repositories/:owner/:repo/src/:branch/:changelog' );
	}

	/**
	 * Read and parse remote readme.txt.
	 *
	 * @return bool|null
	 */
	public function get_remote_readme() {
		return $this->get_remote_api_readme( 'bitbucket', '/2.0/repositories/:owner/:repo/src/:branch/:readme' );
	}

	/**
	 * Read the repository meta from API
	 *
	 * @return bool|null
	 */
	public function get_repo_meta() {
		return $this->get_remote_api_repo_meta( 'bitbucket', '/2.0/repositories/:owner/:repo' );
	}

	/**
	 * Create array of branches and download links as array.
	 *
	 * @return bool|null
	 */
	public function get_remote_branches() {
		return $this->get_remote_api_branches( 'bitbucket', '/2.0/repositories/:owner/:repo/refs/branches' );
	}

	/**
	 * Return the Bitbucket release asset URL.
	 *
	 * @return string
	 */
	public function get_release_asset() {
		return $this->get_api_release_asset( 'bitbucket', '/2.0/repositories/:owner/:repo/downloads' );
	}

	/**
	 * Return list of repository assets.
	 *
	 * @return bool|null
	 */
	public function get_repo_assets() {
		return $this->get_remote_api_assets( 'bitbucket', '/2.0/repositories/:owner/:repo/src/:branch/:path' );
	}

	/**
	 * Return list of files at repo root.
	 *
	 * @return bool|null
	 */
	public function get_repo_contents() {
		return $this->get_remote_api_contents( 'bitbucket', '/2.0/repositories/:owner/:repo/src' );
	}

	/**
	 * Construct $this->type->download_link using Bitbucket API.
	 *
	 * @param boolean $branch_switch For direct branch changing. Defaults to false.
	 *
	 * @return string $endpoint
	 */
	public function construct_download_link( $branch_switch = false ) {
		self::$method       = 'download_link';
		$download_link_base = $this->get_api_url( '/:owner/:repo/get/', true );
		$endpoint           = '';

		/*
		 * Read tag data from the repo cache so non-fetch callers (rollback,
		 * branch switch, REST update, branch listings) resolve the correct
		 * endpoint even when $this->type has not been hydrated by a fetch.
		 */
		$cache      = $this->get_repo_cache( $this->type->slug ?? false, false, [ 'tags', 'newest_tag', 'release_asset_redirect', 'release_asset_download' ] ) ?: [];
		$tags       = $this->type->tags ?? [];
		$newest_tag = $this->type->newest_tag ?? '0.0.0';
		if ( is_array( $cache['tags'] ?? null ) && ! empty( $cache['tags'] ) ) {
			$tags = $cache['tags'];
		}
		if ( ! empty( $cache['newest_tag'] ) ) {
			$newest_tag = (string) $cache['newest_tag'];
		} elseif ( is_array( $cache['tags'] ?? null ) && ! empty( $cache['tags'] ) ) {
			// Missing newest_tag entry: derive newest from the cached tag list
			// (a flat list of names; sort_tags() semantics).
			$sorted = $cache['tags'];
			usort( $sorted, fn ( $a, $b ) => version_compare( trim( $b, 'v' ), trim( $a, 'v' ) ) );
			$newest_tag = (string) reset( $sorted );
		}

		$target = false !== $branch_switch ? $branch_switch : $this->type->branch;

		// Release asset.
		// Bitbucket seems to require the release asset redirect for updating
		// and may use the release asset URL for installing.
		if ( $this->use_release_asset( $branch_switch ) ) {
			$release_asset = $this->get_release_asset();

			if ( ! is_object( $release_asset ) ) {
				return $release_asset;
			}

			if ( empty( $cache['release_asset_redirect'] ) ) {
				$redirect = $this->get_release_asset_redirect( $release_asset, true );
				$this->set_repo_cache( 'release_asset_redirect', $redirect );
			}

			if ( ! empty( $cache['release_asset_redirect'] ) ) {
				// For updating.
				return $cache['release_asset_redirect'];
			} else {
				// For installing.
				return $cache['release_asset_download'];
			}
		}

		/*
		 * An explicit branch_switch (branch switch, rollback, REST update) always
		 * targets the requested ref so it downloads the branch head/newest code,
		 * even when the ref is the primary branch. Only the default update path
		 * resolves a primary branch to the newest tag.
		 */
		if ( false !== $branch_switch || $this->type->primary_branch !== $target || empty( $tags ) ) {
			if ( ! empty( $this->type->enterprise_api ) ) {
				$endpoint = add_query_arg( 'at', $target, $endpoint );
			} else {
				$endpoint .= $target . '.zip';
			}
		} elseif ( ! empty( $this->type->enterprise_api ) ) {
			$endpoint = add_query_arg( 'at', $newest_tag, $endpoint );
		} else {
			$endpoint .= $newest_tag . '.zip';
		}

		$download_link = $download_link_base . $endpoint;

		/**
		 * Filter download link so developers can point to specific ZipFile
		 * to use as a download link during a branch switch.
		 *
		 * @since 8.8.0
		 *
		 * @param string    $download_link Download URL.
		 * @param /stdClass $this->type    Repository object.
		 * @param string    $branch_switch Branch or tag for rollback or branch switching.
		 */
		return apply_filters( 'gu_post_construct_download_link', $download_link, $this->type, $branch_switch );
	}

	/**
	 * Create Bitbucket API endpoints.
	 *
	 * @param Bitbucket_API|API $git      Git host API.
	 * @param string            $endpoint Endpoint.
	 *
	 * @return string|void $endpoint
	 */
	public function add_endpoints( $git, $endpoint ) {
		switch ( $git::$method ) {
			case 'file':
			case 'readme':
			case 'meta':
			case 'changes':
			case 'translation':
			case 'release_asset':
			case 'assets':
			case 'download_link':
				break;
			case 'tags':
			case 'branches':
				$endpoint = add_query_arg(
					[
						'pagelen' => '100',
						'sort'    => '-name',
					],
					$endpoint
				);
				break;
			default:
				break;
		}

		return $endpoint;
	}

	/**
	 * Parse API response call and return only array of tag numbers.
	 *
	 * @param stdClass $response Response from API call.
	 *
	 * @return array|stdClass Array of tag numbers, object is error.
	 */
	public function parse_tag_response( $response ) {
		if ( ! isset( $response->values ) || $this->validate_response( $response ) ) {
			return $response;
		}

		$arr = [];
		array_map(
			function ( $e ) use ( &$arr ) {
				$arr[] = $e->name;

				return $arr;
			},
			(array) $response->values
		);

		if ( ! $arr ) {
			$arr          = new stdClass();
			$arr->message = 'No tags found';
		}

		return $arr;
	}

	/**
	 * Parse API response and return array of meta variables.
	 *
	 * @param stdClass|array $response Response from API call.
	 *
	 * @return array $arr Array of meta variables.
	 */
	public function parse_meta_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return $response;
		}
		$arr      = [];
		$response = [ $response ];

		array_filter(
			$response,
			function ( $e ) use ( &$arr ) {
				$arr['private']      = property_exists( $e, 'is_private' ) ? (bool) $e->is_private : null;
				$arr['last_updated'] = $e->updated_on ?? '';
				$arr['added']        = $e->created_on ?? '';
				$arr['watchers']     = 0;
				$arr['forks']        = 0;
				$arr['open_issues']  = 0;
			}
		);

		return $arr;
	}

	/**
	 * Parse API response and return array with changelog in base64.
	 *
	 * @param stdClass|array $response Response from API call.
	 *
	 * @return void|array|stdClass $arr Array of changes in base64, object if error.
	 */
	public function parse_changelog_response( $response ) {
	}

	/**
	 * Parse API response and return array of branch data.
	 *
	 * @param stdClass $response API response.
	 *
	 * @return array Array of branch data.
	 */
	public function parse_branch_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return $response;
		}

		/*
		 * Seed type->branches before the loop so construct_download_link()
		 * classifies branches versus tags during the per-branch download link
		 * resolution. populate_api_data() fills the repo object later; without
		 * this, every branch target is treated as a tag and release-asset repos
		 * re-resolve the release asset for each branch.
		 */
		$this->type->branches = [];
		foreach ( $response as $branch ) {
			if ( ! property_exists( $branch, 'name' ) ) {
				continue;
			}
			$this->type->branches[ $branch->name ] = [];
		}

		$branches = [];
		foreach ( $response as $branch ) {
			if ( ! property_exists( $branch, 'name' ) ) {
				continue;
			}
			$branches[ $branch->name ]['download']         = $this->construct_download_link( $branch->name );
			$branches[ $branch->name ]['commit_hash']      = $branch->target->hash;
			$branches[ $branch->name ]['commit_timestamp'] = $branch->target->date;
		}

		return $branches;
	}

	/**
	 * Parse remote root files/dirs.
	 *
	 * @param stdClass|array<string, mixed> $response Response from API call.
	 *
	 * @return array{files: list<string>, dirs: list<string>}
	 */
	protected function parse_contents_response( $response ) {
		$files = [];
		$dirs  = [];

		foreach ( $response->values as $content ) {
			$content = (object) $content;
			if ( property_exists( $content, 'type' ) && 'commit_file' === $content->type ) {
				$files[] = $content->path;
			}
			if ( property_exists( $content, 'type' ) && 'commit_directory' === $content->type ) {
				$dirs[] = $content->path;
			}
		}

		return [
			'files' => $files,
			'dirs'  => $dirs,
		];
	}

	/**
	 * Parse remote assets directory.
	 *
	 * @param stdClass|array $response Response from API call.
	 *
	 * @return stdClass|array
	 */
	protected function parse_asset_dir_response( $response ) {
		$assets = [];

		if ( isset( $response->message ) || is_wp_error( $response ) ) {
			return $response;
		}

		foreach ( $response as $asset ) {
			$assets[ $asset->name ] = $asset->download_url;
		}

		if ( empty( $assets ) ) {
			$assets['message'] = 'No assets found';
			$assets            = (object) $assets;
		}

		return $assets;
	}

	/**
	 * Parse tags and create download links.
	 *
	 * @param stdClass|array $response  Response from API call.
	 * @param array          $repo_type Repo type.
	 *
	 * @return array
	 */
	protected function parse_tags( $response, $repo_type ) {
		$tags          = [];
		$download_base = "{$repo_type['base_download']}/{$this->type->owner}/{$this->type->owner}/get/";

		foreach ( (array) $response as $tag ) {
			// Ignore leading 'v' and skip anything with dash or words.
			if ( ! preg_match( '/[^v]+[-a-z]+/', $tag ) ) {
				$tags[ $tag ] = $download_base . $tag . '.zip';
			}
		}
		uksort( $tags, fn ( $a, $b ) => version_compare( ltrim( $b, 'v' ), ltrim( $a, 'v' ) ) );

		return $tags;
	}

	/**
	 * Add settings for Bitbucket Username and Password.
	 *
	 * @param array $auth_required Array of authorization data.
	 *
	 * @return void
	 */
	public function add_settings( $auth_required ) {
		add_settings_section(
			'bitbucket_token',
			esc_html__( 'Bitbucket Token', 'git-updater-bitbucket' ),
			[ $this, 'print_section_bitbucket_token' ],
			'git_updater_bitbucket_install_settings'
		);

		add_settings_field(
			'bitbucket_username',
			esc_html__( 'Atlassian Account Email', 'git-updater-bitbucket' ),
			[ Singleton::get_instance( 'Settings', $this ), 'token_callback_text' ],
			'git_updater_bitbucket_install_settings',
			'bitbucket_token',
			[
				'id'    => 'bitbucket_username',
				'class' => empty( static::$options['bitbucket_access_token'] ) ? '' : 'hidden',
			]
		);

		add_settings_field(
			'bitbucket_password',
			esc_html__( 'Bitbucket API token', 'git-updater-bitbucket' ),
			[ Singleton::get_instance( 'Settings', $this ), 'token_callback_text' ],
			'git_updater_bitbucket_install_settings',
			'bitbucket_token',
			[
				'id'    => 'bitbucket_password',
				'token' => true,
				'class' => empty( static::$options['bitbucket_access_token'] ) ? '' : 'hidden',
			]
		);

		$token_args = [
			'id'          => 'bitbucket_access_token',
			'token'       => true,
			'placeholder' => 'username:password',
			'class'       => ! empty( static::$options['bitbucket_access_token'] ) ? '' : 'hidden',
		];
		$oauth_args = [
			'provider' => 'bitbucket',
			'class'    => '',
		];

		if ( class_exists( 'Fragen\Git_Updater\OAuth\OAuth_Connect' ) ) {
			$oauth = Singleton::get_instance( 'OAuth\OAuth_Connect', $this );
			if ( $oauth->is_oauth_token( 'bitbucket' ) ) {
				$token_args['class'] = trim( $token_args['class'] . ' hidden' );
			}
			if ( ! empty( static::$options['bitbucket_access_token'] ) && ! $oauth->is_oauth_token( 'bitbucket' ) ) {
				$oauth_args['class'] = trim( $oauth_args['class'] . ' hidden' );
			}

			$remove_args = [
				'provider' => 'bitbucket',
				'class'    => '',
			];
			if ( empty( static::$options['bitbucket_access_token'] ) || $oauth->is_oauth_token( 'bitbucket' ) ) {
				$remove_args['class'] = trim( $remove_args['class'] . ' hidden' );
			}

			add_settings_field(
				'bitbucket_oauth_connect',
				esc_html__( 'Bitbucket OAuth', 'git-updater-bitbucket' ),
				[ $oauth, 'render_connect_field' ],
				'git_updater_bitbucket_install_settings',
				'bitbucket_token',
				$oauth_args
			);

			add_settings_field(
				'bitbucket_remove_token',
				esc_html__( 'Remove Token', 'git-updater-bitbucket' ),
				[ $oauth, 'render_remove_token_field' ],
				'git_updater_bitbucket_install_settings',
				'bitbucket_token',
				$remove_args
			);
		}

		add_settings_field(
			'bitbucket_token',
			esc_html__( 'Bitbucket Access Token', 'git-updater-bitbucket' ),
			[ Singleton::get_instance( 'Settings', $this ), 'token_callback_text' ],
			'git_updater_bitbucket_install_settings',
			'bitbucket_token',
			$token_args
		);

		/*
		 * Show section for private Bitbucket repositories.
		 */
		if ( $auth_required['bitbucket_private'] ) {
			add_settings_section(
				'bitbucket_id',
				esc_html__( 'Bitbucket Private Repositories', 'git-updater-bitbucket' ),
				[ $this, 'print_section_bitbucket_info' ],
				'git_updater_bitbucket_install_settings'
			);
		}
	}

	/**
	 * Add values for individual repo add_setting_field().
	 *
	 * @return mixed
	 */
	public function add_repo_setting_field() {
		$setting_field['page']            = 'git_updater_bitbucket_install_settings';
		$setting_field['section']         = 'bitbucket_id';
		$setting_field['callback_method'] = [
			Singleton::get_instance( 'Settings', $this ),
			'token_callback_text',
		];
		$setting_field['placeholder']     = 'username:password';

		return $setting_field;
	}

	/**
	 * Add subtab to Settings page.
	 */
	private function add_settings_subtab() {
		add_filter(
			'gu_add_settings_subtabs',
			function ( $subtabs ) {
				return array_merge( $subtabs, [ 'bitbucket' => esc_html__( 'Bitbucket', 'git-updater-bitbucket' ) ] );
			}
		);
	}

	/**
	 * Print the Bitbucket repo Settings text.
	 */
	public function print_section_bitbucket_info() {
		esc_html_e( 'Enter `Atlassian account email:API token` if private repository. Don\'t forget the colon `:`.', 'git-updater-bitbucket' );
	}

	/**
	 * Print the Bitbucket user/pass Settings text.
	 */
	public function print_section_bitbucket_token() {
		esc_html_e( 'Click the "Connect Bitbucket" button for an OAuth connection or enter your personal Atlassian account email and API token with MANAGE and READ scopes. It will automatically be converted to a pseudo-token.', 'git-updater-bitbucket' );
		printf( '<p class="description">%s</p>', esc_html__( 'Access tokens are stored in this site\'s options table. Database backups contain them in cleartext — handle backup files accordingly.', 'git-updater-bitbucket' ) );
		$icon = plugin_dir_url( dirname( __DIR__ ) ) . 'assets/bitbucket-logo.svg';
		printf( '<img class="git-oauth-icon" src="%s" alt="Bitbucket logo" />', esc_attr( $icon ) );
	}

	/**
	 * Add remote install settings fields.
	 *
	 * @param string $type Plugin|theme.
	 */
	public function add_install_settings_fields( $type ) {
		add_settings_field(
			'bitbucket_username',
			esc_html__( 'Atlassian account email', 'git-updater-bitbucket' ),
			[ $this, 'bitbucket_username' ],
			'git_updater_install_' . $type,
			$type
		);
		add_settings_field(
			'bitbucket_password',
			esc_html__( 'Bitbucket API Token with scopes', 'git-updater-bitbucket' ),
			[ $this, 'bitbucket_password' ],
			'git_updater_install_' . $type,
			$type
		);
	}

	/**
	 * Bitbucket username for remote install.
	 */
	public function bitbucket_username() {
		?>
		<label for="bitbucket_username">
			<input class="bitbucket_setting" type="text" style="width:50%;" id="bitbucket_username" name="bitbucket_username" value="">
			<br>
			<span class="description">
				<?php esc_html_e( 'Enter Atlassian account email.', 'git-updater-bitbucket' ); ?>
			</span>
		</label>
		<?php
	}

	/**
	 * Bitbucket password for remote install.
	 */
	public function bitbucket_password() {
		?>
		<label for="bitbucket_password">
			<input class="bitbucket_setting" type="password" style="width:50%;" id="bitbucket_password" name="bitbucket_password" value="" autocomplete="new-password">
			<br>
			<span class="description">
				<?php esc_html_e( 'Enter Bitbucket API token with scopes.', 'git-updater-bitbucket' ); ?>
			</span>
		</label>
		<?php
	}

	/**
	 * Add remote install feature, create endpoint.
	 *
	 * @param array $headers Array of headers.
	 * @param array $install Array of install data.
	 *
	 * @return mixed $install
	 */
	public function remote_install( $headers, $install ) {
		$bitbucket_org                     = true;
		$options['bitbucket_access_token'] = isset( static::$options['bitbucket_access_token'] ) ? static::$options['bitbucket_access_token'] : null;

		if ( 'bitbucket.org' === $headers['host'] || empty( $headers['host'] ) ) {
			$base            = 'https://bitbucket.org';
			$headers['host'] = 'bitbucket.org';
		} else {
			$base          = $headers['base_uri'];
			$bitbucket_org = false;
		}

		if ( $bitbucket_org ) {
			$install['download_link'] = "{$base}/{$install['git_updater_repo']}/get/{$install['git_updater_branch']}.zip";

			if ( ! empty( $install['bitbucket_username'] ) && ! empty( $install['bitbucket_password'] ) ) {
				$install['options'][ (string) $install['repo'] ] = "{$install['bitbucket_username']}:{$install['bitbucket_password']}";
			}

			/*
			* Add/Save access token if present.
			*/
			if ( ! empty( $install['bitbucket_access_token'] ) ) {
				$install['options'][ (string) $install['repo'] ] = $install['bitbucket_access_token'];
			}
		}

		return $install;
	}

	/**
	 * Shim to convert existing Bitbucket/Bitbucket Server username/password to pseudo-access token.
	 *
	 * @param  array $options Array of site options.
	 * @return void
	 */
	private function convert_user_pass_to_token( $options = null ) {
		$options         = null === $options ? static::$options : $options;
		$save_options    = false;
		$bitbucket_token = [];
		$bbserver_token  = [];
		if ( ! empty( $options['bitbucket_username'] ) && ! empty( $options['bitbucket_password'] ) ) {
			$bitbucket_username = $options['bitbucket_username'];
			$bitbucket_password = $options['bitbucket_password'];
			$bitbucket_token    = [ 'bitbucket_access_token' => "{$bitbucket_username}:{$bitbucket_password}" ];
			unset( $options['bitbucket_username'], $options['bitbucket_password'] );
			$save_options = true;
		}
		if ( ! empty( $options['bitbucket_server_username'] ) && ! empty( $options['bitbucket_server_password'] ) ) {
			$bitbucket_server_username = $options['bitbucket_server_username'];
			$bitbucket_server_password = $options['bitbucket_server_password'];
			$bbserver_token            = [ 'bbserver_access_token' => "{$bitbucket_server_username}:{$bitbucket_server_password}" ];
			unset( $options['bitbucket_server_username'], $options['bitbucket_server_password'] );
			$save_options = true;
		}
		if ( $save_options ) {
			static::$options = array_merge( $options, $bitbucket_token, $bbserver_token );
			update_site_option( 'git_updater', static::$options );
		}
	}
}
