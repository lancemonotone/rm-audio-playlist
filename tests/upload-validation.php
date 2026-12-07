<?php
/**
 * Run against a disposable WordPress site with ACF Pro and RM Audio Playlist active.
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	echo "Usage: php tests/upload-validation.php /path/to/disposable/wordpress\n";
	exit( 1 );
}

require rtrim( $argv[1], '/\\' ) . '/wp-load.php';

if ( 'local' !== wp_get_environment_type() || ! defined( 'RM_AUDIO_PLAYLIST_TEST_SITE' ) || true !== RM_AUDIO_PLAYLIST_TEST_SITE ) {
	throw new RuntimeException( 'Use a disposable local site with RM_AUDIO_PLAYLIST_TEST_SITE enabled.' );
}

use Rm_Audio_Playlist\Constants;
use Rm_Audio_Playlist\Cpt;
use Rm_Audio_Playlist\Track_Upload;
use Rm_Audio_Playlist\Upload_Dir;

function check_upload_expectation( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
	echo "PASS $description\n";
}

function fileinfo_version(): ?string {
	if ( ! extension_loaded( 'fileinfo' ) ) {
		return null;
	}

	ob_start();
	phpinfo( INFO_MODULES );
	$modules = ob_get_clean();
	preg_match( '/^libmagic => (\d+)\s*$/m', $modules, $matches );
	return $matches[1] ?? null;
}

if ( ! class_exists( Track_Upload::class ) || ! defined( 'ACF_PRO' ) || ! ACF_PRO || ! acf_get_field( Constants::TRACK_FILE_FIELD_KEY ) ) {
	throw new RuntimeException( 'Activate ACF Pro and this plugin on the disposable site.' );
}

$libmagic = fileinfo_version();
$fileinfo = extension_loaded( 'fileinfo' ) ? 'on (libmagic ' . ( $libmagic ?? 'unknown' ) . ')' : 'off';
echo sprintf( "WordPress %s, ACF %s, PHP %s, Fileinfo %s\n", get_bloginfo( 'version' ), acf_get_setting( 'version' ), PHP_VERSION, $fileinfo );

$tagged   = __DIR__ . '/fixtures/tagged-cbr.mp3';
$untagged = __DIR__ . '/fixtures/untagged-vbr.mp3';
$wave     = __DIR__ . '/fixtures/tone.wav';
$temp     = tempnam( sys_get_temp_dir(), 'rm-upload-' );
if ( false === $temp ) {
	throw new RuntimeException( 'Could not create a temporary file.' );
}

$hook = 'acf/upload_prefilter/key=' . Constants::TRACK_FILE_FIELD_KEY;
$file = array( 'name' => 'track.mp3', 'type' => 'audio/mpeg', 'error' => 0 );
$_POST['_acfuploader'] = Constants::TRACK_FILE_FIELD_KEY;

$playlist_id   = 0;
$editor_id     = 0;
$core_failures = 0;
$restrict      = static function (): array {
	return array( 'png' => 'image/png' );
};

try {
	foreach ( array( 'tagged CBR' => $tagged, 'untagged VBR' => $untagged ) as $label => $path ) {
		$result = apply_filters( 'wp_handle_upload_prefilter', $file + array( 'tmp_name' => $path ) );
		check_upload_expectation( empty( $result['error'] ), "Plugin via ACF accepts $label MP3" );

		$result = wp_check_filetype_and_ext( $path, 'track.mp3' );
		if ( 'mp3' === $result['ext'] && 'audio/mpeg' === $result['type'] ) {
			echo "PASS WordPress core accepts $label MP3\n";
			continue;
		}

		$detected = extension_loaded( 'fileinfo' ) ? mime_content_type( $path ) : 'Fileinfo unavailable';
		if ( $tagged === $path && 'Windows' === PHP_OS_FAMILY && '7.4.3' === PHP_VERSION
			&& '537' === $libmagic && 'application/x-font-gdos' === $detected
			&& false === $result['ext'] && false === $result['type'] && false === $result['proper_filename']
			&& '6779a38d79f395415f2a76db303cf7888e959a579c5c6b0d7710705ccf2ee98f' === hash_file( 'sha256', $path ) ) {
			echo "KNOWN ISSUE WordPress core rejects $label MP3 (legacy Fileinfo reports $detected)\n";
			continue;
		}

		++$core_failures;
		echo "FAIL WordPress core rejects $label MP3 (detected MIME: $detected)\n";
	}

	$result = apply_filters( 'wp_handle_upload_prefilter', $file + array( 'tmp_name' => $wave ) );
	check_upload_expectation( is_string( $result['error'] ), 'Plugin via ACF rejects renamed WAV' );

	foreach ( array( 'non-audio text' => 'Just text', 'ID3 without audio' => 'ID3 invalid', 'empty file' => '' ) as $label => $content ) {
		if ( false === file_put_contents( $temp, $content ) ) {
			throw new RuntimeException( 'Could not write temporary fixture.' );
		}
		check_upload_expectation( array() !== apply_filters( $hook, array(), $file + array( 'tmp_name' => $temp ) ), "$label is rejected" );
	}
	foreach ( array( 'missing path' => $temp . '.missing', 'missing temporary filename' => null, 'directory' => dirname( $temp ) ) as $label => $path ) {
		check_upload_expectation( array() !== apply_filters( $hook, array(), $file + array( 'tmp_name' => $path ) ), "$label is rejected" );
	}

	file_put_contents( $temp, file_get_contents( $tagged ) );
	if ( '/' === DIRECTORY_SEPARATOR && chmod( $temp, 0000 ) ) {
		clearstatcache( true, $temp );
		if ( ! is_readable( $temp ) ) {
			check_upload_expectation( array() !== apply_filters( $hook, array(), $file + array( 'tmp_name' => $temp ) ), 'Unreadable file is rejected' );
		} else {
			echo "SKIP unreadable file (process can still read the fixture)\n";
		}
		chmod( $temp, 0600 );
	} else {
		echo "SKIP unreadable file (requires POSIX permissions)\n";
	}

	$existing = array( 'Keep this field error.' );
	check_upload_expectation( $existing === apply_filters( $hook, $existing, $file ), 'Existing ACF errors are preserved' );
	check_upload_expectation( array() === apply_filters( $hook, array(), array( 'error' => UPLOAD_ERR_PARTIAL ) ), 'Existing PHP upload error is left to WordPress' );

	if ( version_compare( get_bloginfo( 'version' ), '6.1', '>=' ) ) {
		$parser_calls = 0;
		$warning      = static function () use ( &$parser_calls ) {
			++$parser_calls;
			trigger_error( 'Test parser warning.', E_USER_WARNING );
		};
		add_filter( 'wp_read_audio_metadata', $warning );
		ob_start();
		try {
			$preserved = apply_filters( $hook, $existing, $file + array( 'tmp_name' => $tagged ) );
			$skipped   = 0 === $parser_calls;
			$result    = apply_filters( $hook, array(), $file + array( 'tmp_name' => $tagged ) );
		} finally {
			$output = ob_get_clean();
			remove_filter( 'wp_read_audio_metadata', $warning );
		}
		check_upload_expectation( $skipped && $existing === $preserved, 'Existing ACF errors skip parsing' );
		check_upload_expectation( 1 === $parser_calls && array() !== $result && '' === $output, 'Parser warnings return a field error without response output' );
	} else {
		echo "SKIP parser warning injection (requires the WordPress 6.1 metadata filter)\n";
	}

	add_filter( 'upload_mimes', $restrict, 1 );
	check_upload_expectation( $restrict() === get_allowed_mime_types(), 'Plugin does not widen a restricted site allowlist' );
	$result = wp_check_filetype_and_ext( $untagged, 'track.mp3' );
	check_upload_expectation( false === $result['ext'] && false === $result['type'], 'Core rejects a valid MP3 forbidden by site policy' );
	remove_filter( 'upload_mimes', $restrict, 1 );

	$_POST['_acfuploader'] = 'field_rm_pl_artwork';
	file_put_contents( $temp, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jG2QAAAAASUVORK5CYII=' ) );
	$artwork = array( 'name' => 'artwork.png', 'type' => 'image/png', 'error' => 0, 'tmp_name' => $temp );
	check_upload_expectation( $artwork === apply_filters( 'wp_handle_upload_prefilter', $artwork ), 'Artwork passes its existing ACF prefilter' );

	acf_add_local_field( array( 'key' => 'field_rm_upload_test_other', 'name' => 'rm_upload_test_other', 'type' => 'file' ) );
	$_POST['_acfuploader'] = 'field_rm_upload_test_other';
	$other = $file + array( 'tmp_name' => $wave );
	check_upload_expectation( $other === apply_filters( 'wp_handle_upload_prefilter', $other ), 'Unrelated ACF file field keeps its behavior' );
	unset( $_POST['_acfuploader'] );
	check_upload_expectation( $other === apply_filters( 'wp_handle_upload_prefilter', $other ), 'Unrelated Media Library prefilter keeps its behavior' );

	$editor_id = wp_insert_user( array( 'user_login' => 'rm-upload-' . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
	check_upload_expectation( is_int( $editor_id ), 'Created disposable editor' );
	wp_set_current_user( $editor_id );
	$playlist_id = wp_insert_post( array( 'post_title' => 'Upload regression test', 'post_type' => Cpt::POST_TYPE, 'post_status' => 'draft' ), true );
	check_upload_expectation( is_int( $playlist_id ) && $playlist_id > 0, 'Created disposable playlist' );

	$_REQUEST['post_id'] = $playlist_id;
	$_FILES['async-upload'] = $file + array( 'tmp_name' => $tagged );
	$subdir = '/' . Upload_Dir::SUBDIR . '/' . $playlist_id;
	$uploads = wp_upload_dir( null, false, true );
	check_upload_expectation( $subdir === $uploads['subdir'] && $uploads['basedir'] . $subdir === $uploads['path'], 'Track routes to editable playlist' );
	$_FILES['async-upload'] = $artwork;
	check_upload_expectation( $subdir === wp_upload_dir( null, false, true )['subdir'], 'Artwork routes to editable playlist' );
	wp_set_current_user( 0 );
	check_upload_expectation( $subdir !== wp_upload_dir( null, false, true )['subdir'], 'Non-editable playlist keeps the default upload directory' );
	unset( $_REQUEST['post_id'] );
	wp_set_current_user( $editor_id );
	check_upload_expectation( $subdir !== wp_upload_dir( null, false, true )['subdir'], 'Upload without a playlist parent keeps the default directory' );
} finally {
	unset( $_POST['_acfuploader'], $_REQUEST['post_id'], $_FILES['async-upload'] );
	remove_filter( 'upload_mimes', $restrict, 1 );
	if ( is_int( $playlist_id ) && $playlist_id > 0 ) {
		wp_delete_post( $playlist_id, true );
	}
	if ( is_int( $editor_id ) && $editor_id > 0 ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $editor_id );
	}
	unlink( $temp );
}

exit( $core_failures > 0 ? 1 : 0 );
