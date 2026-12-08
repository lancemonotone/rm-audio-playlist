<?php
/**
 * Build and register CSS/JS for the plugin and each block package.
 *
 * Plugin `assets/src/{front,admin}` enqueue when present. Block front assets
 * attach to matching block types under `blocks/`. Block admin assets enqueue
 * via `{textdomain}_enqueue_admin` (see {@see Config::hook()}).
 *
 * @package Rm_Audio_Playlist
 */

declare(strict_types=1);

namespace Rm_Audio_Playlist;

/**
 * Asset build, block handle registration, and enqueue.
 */
final class Assets {

	private const DIR_ASSETS = 'assets';

	private const DIR_BLOCKS = 'blocks';

	private const DIR_SRC = 'src';

	private const DIR_BUILD = 'build';

	private const MANIFEST = 'index.php';

	private const BLOCK_JSON = 'block.json';

	private const CONTEXT_FRONT = 'front';

	private const CONTEXT_ADMIN = 'admin';

	/**
	 * Contexts under src/ and build/.
	 *
	 * @var list<string>
	 */
	private const CONTEXTS = array(
		self::CONTEXT_FRONT,
		self::CONTEXT_ADMIN,
	);

	/**
	 * Kind folder under each context → file extension + style vs script.
	 *
	 * @var array<string, array{ext: string, is_style: bool}>
	 */
	private const KINDS = array(
		'css' => array(
			'ext'      => 'css',
			'is_style' => true,
		),
		'js'  => array(
			'ext'      => 'js',
			'is_style' => false,
		),
	);

	private const HANDLE_SUFFIX_FRONT_STYLE = '-front-style';

	private const HANDLE_SUFFIX_FRONT_SCRIPT = '-front-script';

	private const HANDLE_SUFFIX_FRONT = '-front';

	private const HANDLE_SUFFIX_ADMIN = '-admin';

	private Config $config;

	private bool $debug;

	/**
	 * @var array<string, true>
	 */
	private array $admin_enqueued = array();

	private bool $plugin_front_enqueued = false;

	/** @var array<string, int|false> */
	private array $bundle_versions = array();

	/**
	 * @var list<string>|null
	 */
	private ?array $block_folders_cache = null;

	/**
	 * @var array<string, string>|null block.json name → folder path
	 */
	private ?array $block_folders_by_name = null;

	public function __construct( ?Config $config = null ) {
		$this->config = $config ?? Config::get();
		$this->debug  = function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type();

		add_action( 'init', array( $this, 'maybe_build_assets' ), 5 );
		add_filter( 'block_type_metadata', array( $this, 'filter_block_type_metadata' ), 10, 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_plugin_front' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_plugin_admin' ) );
		add_action( $this->config->hook( 'enqueue_admin' ), array( $this, 'on_enqueue_admin' ), 10, 2 );
	}

	/**
	 * Build plugin-level and per-block asset bundles when not local.
	 */
	public function maybe_build_assets(): void {
		if ( $this->debug ) {
			return;
		}

		$this->build_asset_root( $this->plugin_assets_root() );

		foreach ( $this->block_folders() as $block_folder ) {
			$this->build_asset_root( $this->block_assets_root( $block_folder ) );
		}
	}

	/**
	 * Attach front style/script handles when the block lives under this plugin's blocks/.
	 *
	 * @param array<string, mixed> $metadata Block metadata from block.json.
	 * @return array<string, mixed>
	 */
	public function filter_block_type_metadata( array $metadata ): array {
		$name = isset( $metadata['name'] ) && is_string( $metadata['name'] ) ? $metadata['name'] : '';
		if ( '' === $name ) {
			return $metadata;
		}

		$block_folder = $this->block_folder_for_name( $name );
		if ( null === $block_folder ) {
			return $metadata;
		}

		$handles = $this->register_front_handles( $block_folder, basename( $block_folder ) ) ?? array();
		foreach ( array( 'style', 'script' ) as $key ) {
			if ( isset( $handles[ $key ] ) ) {
				$metadata[ $key ] = $handles[ $key ];
			} else {
				unset( $metadata[ $key ] );
			}
		}
		return $metadata;
	}

	/**
	 * Enqueue plugin-level front bundles when front sources exist.
	 */
	public function enqueue_plugin_front(): void {
		if ( $this->plugin_front_enqueued ) {
			return;
		}
		$assets_root = $this->plugin_assets_root();
		$this->enqueue_bundle( $assets_root, self::CONTEXT_FRONT, $this->config->textdomain() . self::HANDLE_SUFFIX_FRONT );
		$this->plugin_front_enqueued = true;
	}

	/**
	 * Enqueue plugin-level admin bundles when admin sources exist.
	 */
	public function enqueue_plugin_admin(): void {
		$assets_root = $this->plugin_assets_root();
		$handle = $this->config->textdomain() . self::HANDLE_SUFFIX_ADMIN;
		if ( isset( $this->admin_enqueued[ $handle ] ) ) {
			return;
		}
		$this->enqueue_bundle( $assets_root, self::CONTEXT_ADMIN, $handle );
		$this->admin_enqueued[ $handle ] = true;
	}

	/**
	 * @param string $block_slug Block folder name under blocks/.
	 * @param string $handle     Script/style handle for admin bundle.
	 */
	public function on_enqueue_admin( string $block_slug = '', string $handle = '' ): void {
		if ( '' === $block_slug || '' === $handle ) {
			return;
		}
		if ( isset( $this->admin_enqueued[ $handle ] ) ) {
			return;
		}

		$block_folder = $this->config->dir() . self::DIR_BLOCKS . '/' . $block_slug;
		if ( ! is_dir( $block_folder ) ) {
			return;
		}

		$assets_root = $this->block_assets_root( $block_folder );

		$this->enqueue_bundle( $assets_root, self::CONTEXT_ADMIN, $handle );
		$this->admin_enqueued[ $handle ] = true;
	}

	/**
	 * Enqueue front or admin CSS/JS for one assets root (plugin or block).
	 */
	private function enqueue_bundle( string $assets_root, string $context, string $handle ): void {
		foreach ( self::KINDS as $kind => $meta ) {
			if ( ! $this->register_asset( $assets_root, $context, $kind, $handle ) ) {
				continue;
			}
			if ( $meta['is_style'] ) {
				wp_enqueue_style( $handle );
			} else {
				wp_enqueue_script( $handle );
			}
		}
	}

	/**
	 * @return array{style?: string, script?: string}|null
	 */
	private function register_front_handles( string $block_folder, string $block_slug ): ?array {
		$style_handle  = $block_slug . self::HANDLE_SUFFIX_FRONT_STYLE;
		$script_handle = $block_slug . self::HANDLE_SUFFIX_FRONT_SCRIPT;
		$assets_root   = $this->block_assets_root( $block_folder );
		$out           = array();

		foreach ( self::KINDS as $kind => $meta ) {
			$handle = $meta['is_style'] ? $style_handle : $script_handle;
			if ( $this->register_asset( $assets_root, self::CONTEXT_FRONT, $kind, $handle ) ) {
				$out[ $meta['is_style'] ? 'style' : 'script' ] = $handle;
			}
		}

		return array() === $out ? null : $out;
	}

	private function register_asset( string $assets_root, string $context, string $kind, string $handle ): bool {
		$dir      = $this->src_kind_dir( $assets_root, $context, $kind );
		$is_style = self::KINDS[ $kind ]['is_style'];
		$path     = $this->build_bundle_path( $assets_root, $context, $kind );
		$version  = $this->debug ? false : $this->bundle_version( $dir, $path, $is_style );
		if ( false === $version ) {
			return $this->register_manifest( $dir, $this->url_for_path( $dir ), $handle, $is_style );
		}

		$url = $this->url_for_path( $path );
		if ( $is_style ) {
			wp_register_style( $handle, $url, array(), (string) $version );
		} else {
			wp_register_script( $handle, $url, array(), (string) $version, true );
		}
		return true;
	}

	private function build_asset_root( string $assets_root ): void {
		if ( ! is_dir( $assets_root . '/' . self::DIR_SRC ) ) {
			return;
		}

		foreach ( self::CONTEXTS as $context ) {
			foreach ( self::KINDS as $kind => $meta ) {
				$this->bundle_version(
					$this->src_kind_dir( $assets_root, $context, $kind ),
					$this->build_bundle_path( $assets_root, $context, $kind ),
					$meta['is_style']
				);
			}
		}
	}

	/** @return int|false Bundle mtime, or false to use the source files. */
	private function bundle_version( string $source_dir, string $build_file, bool $is_style ) {
		if ( ! isset( $this->bundle_versions[ $build_file ] ) ) {
			$this->bundle_versions[ $build_file ] = $this->build_bundle_from_dir( $source_dir, $build_file, $is_style );
		}
		return $this->bundle_versions[ $build_file ];
	}

	/** @return int|false Bundle mtime, or false if the bundle is unavailable or stale. */
	private function build_bundle_from_dir( string $source_dir, string $build_file, bool $is_style ) {
		$files = array_column( $this->manifest_queue( $source_dir ), 'full' );
		if ( array() === $files ) {
			return false;
		}

		$build_time = false;
		if ( is_file( $build_file ) && is_readable( $build_file ) && @filesize( $build_file ) > 0 ) {
			$build_time = @filemtime( $build_file );
		}
		if ( false !== $build_time ) {
			foreach ( array_merge( $files, array( $source_dir . '/' . self::MANIFEST ) ) as $source_file ) {
				$mtime = @filemtime( $source_file );
				if ( false === $mtime || $mtime > $build_time ) {
					$build_time = false;
					break;
				}
			}
		}
		if ( false !== $build_time ) {
			return $build_time;
		}

		$parts = array();
		foreach ( $files as $file ) {
			$part = @file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $part ) {
				return false;
			}
			$parts[] = $part;
		}

		// Keep newlines and separate scripts so adjacent files cannot form one expression.
		$content = implode( $is_style ? "\n" : "\n;\n", $parts ) . "\n";
		if ( ! $this->replace_bundle( $build_file, $content ) ) {
			return false;
		}

		clearstatcache( true, $build_file );
		return @filemtime( $build_file );
	}

	private function replace_bundle( string $path, string $content ): bool {
		$directory = dirname( $path );
		if ( ! wp_mkdir_p( $directory ) ) {
			return false;
		}

		$tmp = @tempnam( $directory, '.rm-assets-' );
		if ( false === $tmp ) {
			return false;
		}

		// tempnam() can fall back to a different directory, where rename may copy the file.
		try {
			return realpath( dirname( $tmp ) ) === realpath( $directory )
				&& strlen( $content ) === @file_put_contents( $tmp, $content ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				&& @chmod( $tmp, 0644 )
				&& @rename( $tmp, $path );
		} finally {
			if ( is_file( $tmp ) ) {
				@unlink( $tmp );
			}
		}
	}

	/**
	 * Register chained handles from a manifest; final handle is $final_handle.
	 */
	private function register_manifest( string $directory, string $directory_url, string $final_handle, bool $is_style ): bool {
		$queue = array_values(
			array_filter(
				$this->manifest_queue( $directory ),
				static function ( array $item ): bool {
					return is_file( $item['full'] );
				}
			)
		);
		$total = count( $queue );
		if ( 0 === $total ) {
			return false;
		}

		$deps = array();
		foreach ( $queue as $i => $item ) {
			$handle  = ( $i === $total - 1 ) ? $final_handle : $final_handle . '-part-' . (string) $i;
			$version = @filemtime( $item['full'] );
			$ver     = false !== $version ? (string) $version : null;
			$url     = $directory_url . '/' . $item['relative'];
			if ( $is_style ) {
				wp_register_style( $handle, $url, $deps, $ver );
			} else {
				wp_register_script( $handle, $url, $deps, $ver, true );
			}
			$deps = array( $handle );
		}
		return true;
	}

	/**
	 * @return list<array{relative: string, full: string}>
	 */
	private function manifest_queue( string $directory ): array {
		$config_file = $directory . '/' . self::MANIFEST;
		if ( ! is_file( $config_file ) ) {
			return array();
		}

		$config = @include $config_file;
		if ( ! is_array( $config ) ) {
			return array();
		}

		$queue = array();
		foreach ( $config as $relative_path ) {
			if ( ! is_string( $relative_path ) || '' === $relative_path ) {
				continue;
			}
			$relative_path = str_replace( '\\', '/', $relative_path );
			$full_path     = $directory . '/' . $relative_path;
			$queue[] = array(
				'relative' => $relative_path,
				'full'     => $full_path,
			);
		}
		return $queue;
	}

	private function plugin_assets_root(): string {
		return $this->config->dir() . self::DIR_ASSETS;
	}

	private function block_assets_root( string $block_folder ): string {
		return $block_folder . '/' . self::DIR_ASSETS;
	}

	private function src_kind_dir( string $assets_root, string $context, string $kind ): string {
		return $assets_root . '/' . self::DIR_SRC . '/' . $context . '/' . $kind;
	}

	/**
	 * Built bundle path: build/{context}/{kind}/{context}.bundle.{ext}.
	 */
	private function build_bundle_path( string $assets_root, string $context, string $kind ): string {
		$ext = self::KINDS[ $kind ]['ext'];
		return $assets_root . '/' . self::DIR_BUILD . '/' . $context . '/' . $kind . '/' . $context . '.bundle.' . $ext;
	}

	/**
	 * @return list<string>
	 */
	private function block_folders(): array {
		if ( null !== $this->block_folders_cache ) {
			return $this->block_folders_cache;
		}

		$blocks_dir = $this->config->dir() . self::DIR_BLOCKS;
		if ( ! is_dir( $blocks_dir ) ) {
			return $this->block_folders_cache = array();
		}

		$block_folders = glob( $blocks_dir . '/*', GLOB_ONLYDIR );
		return $this->block_folders_cache = is_array( $block_folders ) ? $block_folders : array();
	}

	/**
	 * @return array<string, string>
	 */
	private function block_folders_by_name(): array {
		if ( null !== $this->block_folders_by_name ) {
			return $this->block_folders_by_name;
		}

		$map = array();
		foreach ( $this->block_folders() as $block_folder ) {
			$json_file = $block_folder . '/' . self::BLOCK_JSON;
			if ( ! is_file( $json_file ) ) {
				continue;
			}
			$raw = file_get_contents( $json_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $raw ) {
				continue;
			}
			/** @var array<string, mixed>|null $data */
			$data = json_decode( $raw, true );
			if ( ! is_array( $data ) || ! isset( $data['name'] ) || ! is_string( $data['name'] ) || '' === $data['name'] ) {
				continue;
			}
			$map[ $data['name'] ] = $block_folder;
		}

		return $this->block_folders_by_name = $map;
	}

	private function block_folder_for_name( string $block_name ): ?string {
		$map = $this->block_folders_by_name();
		return $map[ $block_name ] ?? null;
	}

	/**
	 * Absolute filesystem path → plugin URL.
	 */
	private function url_for_path( string $absolute_path ): string {
		$root = wp_normalize_path( $this->config->dir() );
		$path = wp_normalize_path( $absolute_path );
		if ( ! str_starts_with( $path, $root ) ) {
			return '';
		}
		$relative = ltrim( substr( $path, strlen( $root ) ), '/' );
		return $this->config->url() . str_replace( '\\', '/', $relative );
	}
}

new Assets();
