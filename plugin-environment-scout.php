<?php
/**
 * Plugin Name: Plugin Environment Scout (MU)
 * Description: An enterprise-grade, highly optimized passive monitoring tool to detect active plugin execution across isolated WordPress environments (CLI, Cron, AJAX, REST, Admin, Front-end).
 * Version:     2.7.0
 * Author:      WandTech
 * Author URI:  https://wandtech.ir
 * License:     GPLv2 or later
 * Text Domain: plugin-environment-scout
 */

declare( strict_types=1 );

namespace WandTech\EnvironmentScout;

use ReflectionFunction;
use ReflectionMethod;
use Closure;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Class Scout_Monitor
 *
 * Tracks, filters, and logs active plugin executions in various WordPress runtimes.
 */
class Scout_Monitor {

	/** @var string Plugin Version */
	private const VERSION = '2.7.0';

	/** @var string Text Domain */
	private const TEXT_DOMAIN = 'plugin-environment-scout';

	/** @var string DB Option key for hook analyses */
	private string $option_name_hooks = 'wt_pes_hooks_data';

	/** @var string DB Option key for loaded files */
	private string $option_name_files = 'wt_pes_files_data';

	/** @var string|null Memoized environment slug */
	private ?string $current_env = null;

	/**
	 * Sampling rate percentage (1-100).
	 * Set to 100 to analyze all requests (recommended for immediate feedback during testing).
	 * Lower it (e.g., 20) in high-traffic production environments to save server resources.
	 */
	private const SAMPLING_RATE = 100;

	/** @var array Prioritized order of execution environments */
	private const ENVIRONMENTS = [
		'cli',
		'cron',
		'ajax',
		'rest',
		'admin',
		'front',
	];

	/** @var int Maximum tracking occurrences per plugin/environment to protect database */
	private const MAX_TRACKING_COUNT = 10;

	/** @var int Minimum hits to suggest scope inclusion */
	private const SCOPE_MIN_COUNT = 3;

	/**
	 * Constructor. Initializes the environment scout.
	 */
	public function __construct() {
		// Only run analysis based on defined sampling rate to protect CPU/Memory in production
		if ( $this->should_run_sampling() ) {
			add_action( 'shutdown', [ $this, 'analyze_hooks' ], 999 );
			add_action( 'shutdown', [ $this, 'analyze_files' ], 999 );
		}

		// Always keep administrative menus active
		add_action( 'admin_menu', [ $this, 'add_admin_page' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
	}

	/**
	 * Decides if current request should be sampled.
	 * Uses PHP native random_int to avoid early-loading dependency issues with wp_rand().
	 *
	 * @return bool
	 */
	private function should_run_sampling(): bool {
		if ( 100 === self::SAMPLING_RATE ) {
			return true;
		}
		// Always sample CLI and CRON to ensure we capture background tasks
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return true;
		}

		try {
			return random_int( 1, 100 ) <= self::SAMPLING_RATE;
		} catch ( Throwable $e ) {
			// Fallback to mt_rand if system entropy is low or fails
			return mt_rand( 1, 100 ) <= self::SAMPLING_RATE;
		}
	}

	/**
	 * Dynamically detects the current WordPress runtime environment.
	 *
	 * @return string
	 */
	private function get_current_env(): string {
		if ( null !== $this->current_env ) {
			return $this->current_env;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return $this->current_env = 'cli';
		}
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return $this->current_env = 'cron';
		}
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return $this->current_env = 'ajax';
		}

		$rest_prefix = function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json';
		$request_uri = $_SERVER['REQUEST_URI'] ?? '';
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
			 ( '' !== $request_uri && false !== strpos( $request_uri, '/' . trim( $rest_prefix, '/' ) . '/' ) ) ) {
			return $this->current_env = 'rest';
		}

		if ( is_admin() ) {
			return $this->current_env = 'admin';
		}

		return $this->current_env = 'front';
	}

	/**
	 * Aborts tracking on system/static/redundant routes.
	 *
	 * @return bool
	 */
	private function should_skip(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI && isset( $_SERVER['argv'] ) ) {
			$cli_args = $_SERVER['argv'];
			array_shift( $cli_args );

			$cli_commands = array_filter(
				$cli_args,
				function( $arg ) {
					return 0 !== strpos( $arg, '-' );
				}
			);

			$first_cmd     = reset( $cli_commands );
			$skip_commands = [ 'plugin', 'theme', 'core', 'cache', 'transient', 'language', 'db', 'option' ];

			if ( $first_cmd && in_array( strtolower( $first_cmd ), $skip_commands, true ) ) {
				return true;
			}
		}

		if ( function_exists( 'is_404' ) && is_404() ) {
			return true;
		}

		$uri  = $_SERVER['REQUEST_URI'] ?? '';
		$path = parse_url( $uri, PHP_URL_PATH );

		if ( ! $path ) {
			return false;
		}

		if ( preg_match( '/wp-admin\/(plugins|plugin-install)\.php$/i', $path ) ) {
			return true;
		}

		if ( preg_match( '/\.(ico|png|jpg|jpeg|gif|css|js|woff|woff2|ttf|eot|svg|map)\/?$/i', $path ) ) {
			return true;
		}

		if ( isset( $_SERVER['HTTP_X_MOZ'] ) && 'prefetch' === strtolower( $_SERVER['HTTP_X_MOZ'] ) ) {
			return true;
		}
		if ( isset( $_SERVER['HTTP_PURPOSE'] ) && 'prefetch' === strtolower( $_SERVER['HTTP_PURPOSE'] ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Inspects executing filters/actions to associate them with the parent plugin.
	 */
	public function analyze_hooks(): void {
		if ( $this->should_skip() ) {
			return;
		}
		$env = $this->get_current_env();
		global $wp_filter;

		$plugins_dir = wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) );
		$self_file   = wp_normalize_path( __FILE__ );
		$self_dir    = wp_normalize_path( plugin_dir_path( __FILE__ ) );

		// Determine if the Scout is directly in the root of plugins or mu-plugins
		$is_in_root = ( $self_dir === $plugins_dir ) || 
		              ( defined( 'WPMU_PLUGIN_DIR' ) && $self_dir === wp_normalize_path( trailingslashit( WPMU_PLUGIN_DIR ) ) );

		$executed_slugs = [];

		if ( ! is_array( $wp_filter ) ) {
			return;
		}

		foreach ( $wp_filter as $hook_name => $hook_obj ) {
			$has_run = did_action( $hook_name ) > 0 || ( function_exists( 'did_filter' ) && did_filter( $hook_name ) > 0 );
			if ( ! $has_run ) {
				continue;
			}

			if ( ! isset( $hook_obj->callbacks ) || ! is_array( $hook_obj->callbacks ) ) {
				continue;
			}

			foreach ( $hook_obj->callbacks as $callbacks ) {
				if ( ! is_array( $callbacks ) ) {
					continue;
				}
				foreach ( $callbacks as $callback ) {
					if ( ! isset( $callback['function'] ) ) {
						continue;
					}
					$file = $this->extract_file_from_callback( $callback['function'] );
					if ( ! $file ) {
						continue;
					}

					$normalized_file = wp_normalize_path( $file );

					// Self-exclusion
					if ( $normalized_file === $self_file ) {
						continue;
					}
					if ( ! $is_in_root && 0 === strpos( $normalized_file, $self_dir ) ) {
						continue;
					}

					if ( 0 === strpos( $normalized_file, $plugins_dir ) ) {
						$relative = str_replace( $plugins_dir, '', $normalized_file );
						$parts    = explode( '/', $relative );
						if ( ! empty( $parts[0] ) ) {
							$executed_slugs[ $parts[0] ] = true;
						}
					}
				}
			}
		}

		$this->store_data( $this->option_name_hooks, $executed_slugs, $env );
	}

	/**
	 * Inspects loaded PHP files via get_included_files to log active structures.
	 */
	public function analyze_files(): void {
		if ( $this->should_skip() ) {
			return;
		}

		$env            = $this->get_current_env();
		$included_files = get_included_files();
		$plugins_dir    = wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) );
		$self_file      = wp_normalize_path( __FILE__ );
		$self_dir       = wp_normalize_path( plugin_dir_path( __FILE__ ) );

		// Determine if the Scout is directly in the root of plugins or mu-plugins
		$is_in_root = ( $self_dir === $plugins_dir ) || 
		              ( defined( 'WPMU_PLUGIN_DIR' ) && $self_dir === wp_normalize_path( trailingslashit( WPMU_PLUGIN_DIR ) ) );

		$loaded_slugs   = [];

		foreach ( $included_files as $file ) {
			$normalized_file = wp_normalize_path( $file );

			// Self-exclusion
			if ( $normalized_file === $self_file ) {
				continue;
			}
			if ( ! $is_in_root && 0 === strpos( $normalized_file, $self_dir ) ) {
				continue;
			}

			if ( 0 === strpos( $normalized_file, $plugins_dir ) ) {
				$relative = str_replace( $plugins_dir, '', $normalized_file );
				$parts    = explode( '/', $relative );
				if ( ! empty( $parts[0] ) ) {
					$loaded_slugs[ $parts[0] ] = true;
				}
			}
		}

		$this->store_data( $this->option_name_files, $loaded_slugs, $env );
	}

	/**
	 * Resolves callback file location using modern PHP Reflection API safely.
	 *
	 * @param mixed $callback
	 * @return string|null
	 */
	private function extract_file_from_callback( $callback ): ?string {
		static $cache = [];
		$cache_key    = null;

		if ( is_string( $callback ) ) {
			$cache_key = 'func_' . $callback;
		} elseif ( is_array( $callback ) && 2 === count( $callback ) ) {
			$class     = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			$method    = is_string( $callback[1] ) ? $callback[1] : '';
			$cache_key = 'method_' . $class . '::' . $method;
		} elseif ( $callback instanceof Closure ) {
			$cache_key = 'closure_' . spl_object_hash( $callback );
		}

		if ( $cache_key && array_key_exists( $cache_key, $cache ) ) {
			return $cache[ $cache_key ];
		}

		$file = null;

		try {
			if ( is_string( $callback ) && function_exists( $callback ) ) {
				$file = ( new ReflectionFunction( $callback ) )->getFileName();
			} elseif ( is_array( $callback ) && 2 === count( $callback ) ) {
				$class  = is_object( $callback[0] ) ? get_class( $callback[0] ) : $callback[0];
				$method = is_string( $callback[1] ) ? $callback[1] : '';

				if ( ( is_string( $class ) && class_exists( $class ) ) || is_object( $callback[0] ) ) {
					if ( method_exists( $class, $method ) ) {
						$file = ( new ReflectionMethod( $class, $method ) )->getFileName();
					}
				}
			} elseif ( $callback instanceof Closure ) {
				$file = ( new ReflectionFunction( $callback ) )->getFileName();
			}
		} catch ( Throwable $e ) {
			// Gracefully fail silently
		}

		if ( $cache_key ) {
			$cache[ $cache_key ] = $file ? wp_normalize_path( $file ) : null;
		}

		return $file ? wp_normalize_path( $file ) : null;
	}

	/**
	 * Safely commits gathered metrics to WP database options.
	 *
	 * @param string $option_name
	 * @param array  $slugs
	 * @param string $env
	 * @param bool   $force_write
	 */
	private function store_data( string $option_name, array $slugs, string $env, bool $force_write = false ): void {
		static $processed = [];

		if ( isset( $processed[ $option_name ] ) && ! $force_write ) {
			return;
		}
		$processed[ $option_name ] = true;

		$current_data = get_option( $option_name, [] );
		if ( ! is_array( $current_data ) ) {
			$current_data = [];
		}
		$needs_update = false;

		foreach ( array_keys( $slugs ) as $slug ) {
			if ( ! is_string( $slug ) ) {
				continue;
			}
			if ( ! isset( $current_data[ $slug ][ $env ] ) ) {
				$current_data[ $slug ][ $env ] = [
					'first_seen' => time(),
					'count'      => 1,
				];
				$needs_update                  = true;
			} elseif ( $current_data[ $slug ][ $env ]['count'] < self::MAX_TRACKING_COUNT ) {
				$current_data[ $slug ][ $env ]['count']++;
				$needs_update = true;
			}
		}

		if ( $needs_update ) {
			update_option( $option_name, $current_data, false );
		}
	}

	/**
	 * Registers Management Submenu Link.
	 */
	public function add_admin_page(): void {
		add_management_page(
			__( 'Plugin Environment Scout', 'plugin-environment-scout' ),
			__( 'Environment Scout', 'plugin-environment-scout' ),
			'manage_options',
			'plugin-environment-scout',
			[ $this, 'render_admin_page' ]
		);
	}

	/**
	 * Enqueues CSS styles and JS assets cleanly using standard WordPress enqueue APIs.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( 'tools_page_plugin-environment-scout' !== $hook_suffix ) {
			return;
		}

		// Inject scoped CSS cleanly
		wp_register_style( 'wt-pes-admin-css', false );
		wp_enqueue_style( 'wt-pes-admin-css' );
		wp_add_inline_style( 'wt-pes-admin-css', $this->get_admin_styles() );

		// Inject structured vanilla JS safely
		wp_register_script( 'wt-pes-admin-js', false, [], self::VERSION, true );
		wp_enqueue_script( 'wt-pes-admin-js' );
		wp_add_inline_script( 'wt-pes-admin-js', $this->get_admin_js() );
	}

	/**
	 * Renders administrative control screen.
	 */
	public function render_admin_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$action_result = $this->handle_actions();
		?>
		<div class="wrap pes-wrap">
			<div class="pes-header">
				<h1>
					<?php esc_html_e( 'Plugin Environment Scout', 'plugin-environment-scout' ); ?>
					<span class="pes-version">v<?php echo esc_html( self::VERSION ); ?></span>
				</h1>
				<p><?php esc_html_e( 'Passive monitoring tool designed to detect which plugins actively execute across isolated WordPress runtime environments.', 'plugin-environment-scout' ); ?></p>
			</div>

			<?php if ( ! empty( $action_result['notice'] ) ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><strong><?php echo esc_html( $action_result['notice'] ); ?></strong></p>
				</div>
			<?php endif; ?>

			<div class="pes-nav-tabs">
				<button class="pes-tab-btn active" data-tab="hooks">
					<span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e( 'Hook-based Analysis', 'plugin-environment-scout' ); ?>
				</button>
				<button class="pes-tab-btn" data-tab="files">
					<span class="dashicons dashicons-media-text"></span> <?php esc_html_e( 'File-based Analysis', 'plugin-environment-scout' ); ?>
				</button>
			</div>

			<div class="pes-tab-content active" id="tab-hooks">
				<div class="pes-info-box">
					<strong><?php esc_html_e( 'Purpose:', 'plugin-environment-scout' ); ?></strong> <?php esc_html_e( 'Determine initial Scope by analyzing which hooks plugins actually execute.', 'plugin-environment-scout' ); ?>
				</div>
				<?php $this->render_analysis_table( $this->option_name_hooks ); ?>
			</div>

			<div class="pes-tab-content" id="tab-files">
				<div class="pes-info-box">
					<strong><?php esc_html_e( 'Purpose:', 'plugin-environment-scout' ); ?></strong> <?php esc_html_e( 'Verify Scope effectiveness by checking which plugin files are loaded.', 'plugin-environment-scout' ); ?>
				</div>
				<?php $this->render_analysis_table( $this->option_name_files ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Iterates and displays logs.
	 *
	 * @param string $option_name
	 */
	private function render_analysis_table( string $option_name ): void {
		$data = get_option( $option_name, [] );
		if ( ! is_array( $data ) || empty( $data ) ) {
			echo '<div class="pes-empty-state"><p>' . esc_html__( 'No data collected yet. Browse your site to generate activity.', 'plugin-environment-scout' ) . '</p></div>';
			return;
		}
		uksort( $data, 'strcasecmp' );
		?>
		<div class="pes-table-wrapper">
			<table class="wp-list-table widefat fixed striped pes-table">
				<thead>
					<tr>
						<th class="column-plugin"><?php esc_html_e( 'Plugin Slug', 'plugin-environment-scout' ); ?></th>
						<th>CLI</th>
						<th>Cron</th>
						<th>AJAX</th>
						<th>REST</th>
						<th>Admin</th>
						<th>Front</th>
						<th class="column-scope"><?php esc_html_e( 'Suggested Scope', 'plugin-environment-scout' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $data as $slug => $envs ) : ?>
						<tr>
							<td class="column-plugin"><strong><?php echo esc_html( $slug ); ?></strong></td>
							<?php
							$scope_parts = [];
							foreach ( self::ENVIRONMENTS as $env ) :
								$count = isset( $envs[ $env ]['count'] ) ? (int) $envs[ $env ]['count'] : 0;
								$max   = self::MAX_TRACKING_COUNT;

								$is_scope_ready = $count >= self::SCOPE_MIN_COUNT;
								$class          = $count >= $max ? 'pes-badge-full' : ( $is_scope_ready ? 'pes-badge-partial' : ( $count > 0 ? 'pes-badge-low' : 'pes-badge-none' ) );
								$tooltip        = sprintf(
									/* translators: 1: actual recorded count, 2: condition status text */
									esc_html__( 'Recorded %1$d times. %2$s', 'plugin-environment-scout' ),
									$count,
									$is_scope_ready ? esc_html__( '(Included in Scope)', 'plugin-environment-scout' ) : esc_html__( '(Below Threshold)', 'plugin-environment-scout' )
								);

								echo '<td><span class="pes-badge ' . esc_attr( $class ) . '" title="' . esc_attr( $tooltip ) . '">' . esc_html( (string) $count ) . ' / ' . esc_html( (string) $max ) . '</span></td>';

								if ( $count >= self::SCOPE_MIN_COUNT ) {
									$scope_parts[] = $env;
								}
							endforeach;

							$scope_value      = ! empty( $scope_parts ) ? implode( ', ', $scope_parts ) : 'all';
							$formatted_header = sprintf( 'Scope: %s', $scope_value );
							?>
							<td class="column-scope">
								<div class="pes-scope-action-cell">
									<code class="pes-code"><?php echo esc_html( $scope_value ); ?></code>
									<button type="button" class="button button-small pes-copy-btn" data-header="<?php echo esc_attr( $formatted_header ); ?>" title="<?php esc_attr_e( 'Copy X-WP-Scope header', 'plugin-environment-scout' ); ?>">
										<span class="dashicons dashicons-clipboard"></span> <?php esc_html_e( 'Copy', 'plugin-environment-scout' ); ?>
									</button>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<form method="post" class="pes-actions-container">
			<?php wp_nonce_field( 'pes_actions', 'pes_nonce' ); ?>
			<input type="hidden" name="pes_source" value="<?php echo esc_attr( $option_name ); ?>">

			<div class="pes-tab-actions">
				<button type="submit" name="pes_action" value="reset" class="button button-secondary" onclick="return confirm('<?php esc_attr_e( 'Reset data for this tab only?', 'plugin-environment-scout' ); ?>');">
					<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Reset Tab Data', 'plugin-environment-scout' ); ?>
				</button>
			</div>

			<div class="pes-danger-action">
				<button type="submit" name="pes_action" value="reset_all" class="button pes-btn-danger" onclick="return confirm('<?php esc_attr_e( 'Are you sure you want to completely reset ALL collected data? This action cannot be undone.', 'plugin-environment-scout' ); ?>');">
					<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Reset All Data', 'plugin-environment-scout' ); ?>
				</button>
			</div>
		</form>
		<?php
	}

	/**
	 * Strictly handles secure POST mutations for diagnostic database resetting.
	 *
	 * @return array
	 */
	private function handle_actions(): array {
		$notice = '';

		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
			return [ 'notice' => $notice ];
		}

		if ( ! isset( $_POST['pes_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['pes_nonce'] ), 'pes_actions' ) ) {
			return [ 'notice' => $notice ];
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'plugin-environment-scout' ) );
		}

		$allowed_actions = [ 'reset', 'reset_all' ];
		$action          = isset( $_POST['pes_action'] ) && in_array( $_POST['pes_action'], $allowed_actions, true )
			? sanitize_key( $_POST['pes_action'] )
			: '';

		$allowed_sources = [ $this->option_name_hooks, $this->option_name_files ];
		$source          = isset( $_POST['pes_source'] ) && in_array( $_POST['pes_source'], $allowed_sources, true )
			? sanitize_text_field( wp_unslash( $_POST['pes_source'] ) )
			: $this->option_name_hooks;

		if ( 'reset' === $action ) {
			delete_option( $source );
			$notice = __( 'Data for the selected tab has been reset.', 'plugin-environment-scout' );
		} elseif ( 'reset_all' === $action ) {
			delete_option( $this->option_name_hooks );
			delete_option( $this->option_name_files );
			$notice = __( 'All collected data has been completely reset.', 'plugin-environment-scout' );
		}

		return [ 'notice' => $notice ];
	}

	/**
	 * Raw structural CSS payload to decouple style injection.
	 *
	 * @return string
	 */
	private function get_admin_styles(): string {
		return '
			.pes-wrap { margin-top: 20px; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif; }
			.pes-header { margin-bottom: 30px; }
			.pes-header h1 { display: flex; align-items: center; gap: 10px; font-size: 24px; font-weight: 600; color: #1d2327; }
			.pes-version { font-size: 14px; background: #e0e0e0; padding: 2px 8px; border-radius: 12px; color: #555; vertical-align: middle; }
			.pes-nav-tabs { display: flex; border-bottom: 1px solid #c3c4c7; margin-bottom: 0; padding-left: 10px; }
			.pes-tab-btn { background: #f0f0f1; border: 1px solid #c3c4c7; border-bottom: none; border-radius: 4px 4px 0 0; cursor: pointer; padding: 10px 20px; font-size: 14px; font-weight: 600; color: #50575e; margin-right: 5px; display: flex; align-items: center; gap: 6px; transition: all 0.2s ease-in-out; }
			.pes-tab-btn:hover { background: #fff; color: #2271b1; }
			.pes-tab-btn.active { background: #fff; color: #1d2327; border-bottom: 1px solid #fff; margin-bottom: -1px; padding-bottom: 11px; }
			.pes-tab-content { display: none; background: #fff; border: 1px solid #c3c4c7; border-top: none; padding: 20px; box-shadow: 0 1px 1px rgba(0,0,0,0.04); }
			.pes-tab-content.active { display: block; }
			.pes-info-box { background: #f6f7f7; border-left: 4px solid #72aee6; padding: 12px 15px; margin-bottom: 20px; font-size: 14px; color: #3c434a; }
			.pes-empty-state { padding: 40px; text-align: center; color: #646970; background: #f6f7f7; border: 1px dashed #c3c4c7; border-radius: 4px; }
			.pes-table-wrapper { border: 1px solid #e1e1e1; border-radius: 4px; overflow: hidden; }
			.pes-table th.column-plugin { width: 25%; }
			.pes-table th.column-scope { width: 20%; }
			.pes-table td { vertical-align: middle; }
			.pes-code { background: #f0f0f1; padding: 4px 8px; border-radius: 4px; font-size: 13px; color: #d63638; }
			.pes-badge { display: inline-block; padding: 3px 8px; border-radius: 12px; font-size: 12px; font-weight: 600; text-align: center; min-width: 45px; }
			.pes-badge-full { background: #d1e7dd; color: #0f5132; border: 1px solid #badbcc; }
			.pes-badge-partial { background: #e2f0fd; color: #0a58ca; border: 1px solid #b6d4fe; }
			.pes-badge-low { background: #fff3cd; color: #664d03; border: 1px solid #ffecb5; }
			.pes-badge-none { background: #f8f9fa; color: #6c757d; border: 1px solid #dfe0e1; }
			.pes-scope-action-cell { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
			.pes-copy-btn { display: inline-flex !important; align-items: center !important; justify-content: center !important; gap: 4px !important; height: 26px !important; line-height: 1 !important; padding: 0 10px !important; font-size: 12px !important; transition: all 0.15s ease-in-out; }
			.pes-copy-btn .dashicons { font-size: 14px !important; width: 14px !important; height: 14px !important; line-height: 1 !important; display: inline-block !important; margin: 0 !important; }
			.pes-actions-container { margin-top: 20px; display: flex; justify-content: space-between; align-items: center; }
			.pes-tab-actions { display: flex; gap: 10px; }
			.pes-danger-action { display: flex; }
			.pes-btn-danger { color: #d63638 !important; border-color: #d63638 !important; display: inline-flex; align-items: center; gap: 5px; background: #fcf0f1 !important; transition: all 0.15s ease-in-out; }
			.pes-btn-danger:hover { background: #d63638 !important; color: #fff !important; }
		';
	}

	/**
	 * Scoped script routines for UI toggling and async clip-copy.
	 *
	 * @return string
	 */
	private function get_admin_js(): string {
		return "
			document.addEventListener('DOMContentLoaded', function() {
				// Tab switching logic
				document.querySelectorAll('.pes-tab-btn').forEach(function(btn) {
					btn.addEventListener('click', function(e) {
						e.preventDefault();
						document.querySelectorAll('.pes-tab-btn').forEach(function(el) { el.classList.remove('active'); });
						document.querySelectorAll('.pes-tab-content').forEach(function(el) { el.classList.remove('active'); });
						this.classList.add('active');
						var tabId = 'tab-' + this.dataset.tab;
						var tabContent = document.getElementById(tabId);
						if (tabContent) {
							tabContent.classList.add('active');
						}
					});
				});

				// Modern asynchronous clipboard copy handler
				document.addEventListener('click', function(e) {
					var button = e.target.closest('.pes-copy-btn');
					if (!button) return;

					var headerText = button.getAttribute('data-header');
					if (!headerText) return;

					navigator.clipboard.writeText(headerText).then(function() {
						var originalHTML = button.innerHTML;
						button.innerHTML = '<span class=\"dashicons dashicons-yes\" style=\"color:#0f5132;\"></span> Copied!';
						button.classList.add('button-disabled');
						button.style.backgroundColor = '#d1e7dd';
						
						setTimeout(function() {
							button.innerHTML = originalHTML;
							button.classList.remove('button-disabled');
							button.style.backgroundColor = '';
						}, 1500);
					}).catch(function(err) {
						console.error('Could not copy text: ', err);
					});
				});
			});
		";
	}
}

// Instantiate the scoped process instantly
new Scout_Monitor();