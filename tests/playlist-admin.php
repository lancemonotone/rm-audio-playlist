<?php
/**
 * Exercise playlist admin REST operations on a disposable WordPress site.
 */

declare(strict_types=1);

use Rm_Audio_Playlist\Constants;
use Rm_Audio_Playlist\Cpt;
use Rm_Audio_Playlist\Upload_Dir;

if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	echo "Usage: php tests/playlist-admin.php /path/to/disposable/wordpress\n";
	exit( 1 );
}

require rtrim( $argv[1], '/\\' ) . '/wp-load.php';

if ( 'local' !== wp_get_environment_type() || ! defined( 'RM_AUDIO_PLAYLIST_TEST_SITE' ) || true !== RM_AUDIO_PLAYLIST_TEST_SITE ) {
	throw new RuntimeException( 'Use a disposable local site with RM_AUDIO_PLAYLIST_TEST_SITE enabled.' );
}

function check_admin_result( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
	echo "PASS $description\n";
}

function admin_request( int $playlist, string $action, array $body = array() ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', "/rm-audio-playlist/v1/playlists/$playlist/$action" );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( (object) $body ) );
	return rest_do_request( $request );
}

$user_id = wp_insert_user( array( 'user_login' => 'rm-admin-' . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
if ( is_wp_error( $user_id ) ) {
	throw new RuntimeException( $user_id->get_error_message() );
}

wp_set_current_user( $user_id );
$playlist = 0;
$dir      = '';
$paths    = array();
$media    = array();

try {
	$playlist = wp_insert_post( array( 'post_title' => 'Admin regression', 'post_type' => Cpt::POST_TYPE, 'post_status' => 'draft' ) );
	check_admin_result( $playlist > 0 && current_user_can( 'edit_post', $playlist ), 'Editor can edit the disposable playlist' );

	$base   = wp_get_upload_dir()['basedir'];
	$folder = Upload_Dir::SUBDIR . '/' . $playlist;
	$dir    = "$base/$folder";
	$stem   = 'rm-admin-' . $playlist;
	check_admin_result( wp_mkdir_p( $dir ) && wp_mkdir_p( $dir . '-other' ), 'Created disposable upload directories' );

	$make_attachment = static function ( string $relative, int $parent, string $fixture = 'untagged-vbr.mp3' ) use ( $base, &$paths, &$media ): int {
		$path = "$base/$relative";
		if ( ! copy( __DIR__ . '/fixtures/' . $fixture, $path ) ) {
			throw new RuntimeException( 'Could not copy fixture.' );
		}
		$paths[] = $path;
		$id      = wp_insert_attachment( array( 'post_title' => basename( $relative ), 'post_mime_type' => 'audio/mpeg' ), $path, $parent );
		if ( $id <= 0 ) {
			throw new RuntimeException( 'Could not create attachment.' );
		}
		$media[] = $id;
		return $id;
	};

	$owned     = $make_attachment( "$folder/owned.mp3", $playlist );
	$denied    = $make_attachment( "$folder/denied.mp3", $playlist );
	$vetoed    = $make_attachment( "$folder/vetoed.mp3", $playlist );
	$external  = $make_attachment( "$stem-external.mp3", 0 );
	$unowned   = $make_attachment( "$folder/unowned.mp3", 0 );
	$neighbor  = $make_attachment( "$folder-other/neighbor.mp3", $playlist );
	$traversal = $make_attachment( "$folder-other/traversal.mp3", $playlist );
	$fake      = $make_attachment( "$folder/fake.mp3", $playlist, 'tone.wav' );
	update_post_meta( $traversal, '_wp_attached_file', "$folder/../$playlist-other/traversal.mp3" );

	$rows = array();
	foreach ( array( $owned, $denied, $vetoed, $external, $unowned, $neighbor, $traversal, $fake, $denied ) as $index => $id ) {
		$rows[] = array(
			Constants::FILE_KEY         => $id,
			Constants::TITLE_KEY        => "Track $index",
			Constants::DOWNLOADABLE_KEY => 0,
		);
	}
	update_field( Constants::REPEATER, $rows, $playlist );
	wp_update_post( array( 'ID' => $unowned, 'post_parent' => 0 ) );

	foreach ( array( array(), array( 'downloadable' => null ), array( 'downloadable' => 'maybe' ), array( 'downloadable' => array() ) ) as $body ) {
		$response = admin_request( $playlist, 'set-downloadable-all', $body );
		check_admin_result( 400 === $response->get_status(), 'REST rejects invalid or missing downloadable input ' . wp_json_encode( $body ) );
	}

	foreach ( array( true, 'false', false ) as $value ) {
		$response = admin_request( $playlist, 'set-downloadable-all', array( 'downloadable' => $value ) );
		$saved    = get_field( Constants::REPEATER, $playlist );
		$expected = true === $value;
		check_admin_result( 200 === $response->get_status() && $expected === $response->get_data()['downloadable']
			&& array( $expected ) === array_values( array_unique( array_column( $saved, Constants::DOWNLOADABLE_KEY ) ) ),
			'REST saves boolean value ' . wp_json_encode( $value ) );
	}

	$reject_download_write = static function ( $check, $id, $key ) use ( $playlist ) {
		return $playlist === $id && Constants::REPEATER . '_0_' . Constants::DOWNLOADABLE_KEY === $key ? false : $check;
	};
	add_filter( 'update_post_metadata', $reject_download_write, 10, 3 );
	try {
		$response = admin_request( $playlist, 'set-downloadable-all', array( 'downloadable' => true ) );
		check_admin_result( 500 === $response->get_status() && 'rm_pl_downloadable_save_failed' === $response->get_data()['code'], 'REST reports a blocked download-settings write' );
	} finally {
		remove_filter( 'update_post_metadata', $reject_download_write, 10 );
	}

	wp_set_current_user( 0 );
	$response = admin_request( $playlist, 'clear-tracks' );
	check_admin_result( 401 === $response->get_status(), 'REST denies clear-tracks without playlist edit permission' );
	wp_set_current_user( $user_id );

	$deny = static function ( array $caps, string $cap, int $user, array $args ) use ( $denied ): array {
		return 'delete_post' === $cap && $denied === (int) ( $args[0] ?? 0 ) ? array( 'do_not_allow' ) : $caps;
	};
	$veto = static function ( $delete, WP_Post $post ) use ( $vetoed ) {
		return $vetoed === $post->ID ? false : $delete;
	};
	add_filter( 'map_meta_cap', $deny, 10, 4 );
	add_filter( 'pre_delete_attachment', $veto, 10, 2 );
	try {
		$response = admin_request( $playlist, 'clear-tracks' );
		$result   = $response->get_data();
		check_admin_result( 500 === $response->get_status() && 'rm_pl_clear_incomplete' === $result['code']
			&& 2 === count( $result['data']['errors'] ), 'REST reports both attachment failures once' );
		check_admin_result( array( $owned ) === $result['data']['deleted'] && ! get_post( $owned ) && ! is_file( "$dir/owned.mp3" ), 'Eligible MP3 record and file were deleted' );
		check_admin_result( array( $external, $unowned, $neighbor, $traversal, $fake ) === $result['data']['skipped'], 'Ineligible records were detached' );
		foreach ( array( $denied, $vetoed, $external, $unowned, $neighbor, $traversal, $fake ) as $id ) {
			check_admin_result( get_post( $id ) && is_file( get_attached_file( $id ) ), "Attachment $id and its file were preserved" );
		}

		$saved = get_field( Constants::REPEATER, $playlist );
		check_admin_result( array( $denied, $vetoed, $denied ) === array_column( $saved, Constants::FILE_KEY )
			&& array( 'Track 1', 'Track 2', 'Track 8' ) === array_column( $saved, Constants::TITLE_KEY ), 'Failed rows retain their order, metadata, and duplicate references' );
	} finally {
		remove_filter( 'map_meta_cap', $deny, 10 );
		remove_filter( 'pre_delete_attachment', $veto, 10 );
	}

	$response = admin_request( $playlist, 'clear-tracks' );
	check_admin_result( 200 === $response->get_status() && ! get_field( Constants::REPEATER, $playlist ), 'Retry removes the remaining tracks when deletion succeeds' );

	update_field( Constants::REPEATER, array( $rows[3] ), $playlist );
	$reject_clear_write = static function ( $check, $id, $key ) use ( $playlist ) {
		return $playlist === $id && Constants::REPEATER === $key ? false : $check;
	};
	add_filter( 'update_post_metadata', $reject_clear_write, 10, 3 );
	try {
		$response = admin_request( $playlist, 'clear-tracks' );
		check_admin_result( 500 === $response->get_status() && 'rm_pl_clear_incomplete' === $response->get_data()['code'], 'REST reports a blocked repeater write' );
	} finally {
		remove_filter( 'update_post_metadata', $reject_clear_write, 10 );
	}

	$blocked_file = $make_attachment( "$folder/blocked-file.mp3", $playlist );
	$row          = array( Constants::FILE_KEY => $blocked_file );
	update_field( Constants::REPEATER, array( $row, $row ), $playlist );
	$prevent_unlink = static function ( string $path ) use ( $dir ): string {
		return wp_normalize_path( $path ) === wp_normalize_path( "$dir/blocked-file.mp3" ) ? '' : $path;
	};
	add_filter( 'wp_delete_file', $prevent_unlink );
	try {
		$response = admin_request( $playlist, 'clear-tracks' );
		$result   = $response->get_data();
		check_admin_result( ! get_post( $blocked_file ) && is_file( "$dir/blocked-file.mp3" )
			&& ! get_field( Constants::REPEATER, $playlist ), 'Orphaned file is preserved and both invalid rows are removed' );
		check_admin_result( 500 === $response->get_status() && 'rm_pl_clear_incomplete' === $result['code']
			&& array( $blocked_file ) === $result['data']['deleted'] && 1 === count( $result['data']['errors'] )
			&& false !== strpos( $result['message'], 'blocked-file.mp3' )
			&& false !== strpos( $result['message'], 'manually' ), 'REST identifies the remaining file for manual cleanup' );
	} finally {
		remove_filter( 'wp_delete_file', $prevent_unlink );
	}
} finally {
	foreach ( $media as $id ) {
		delete_post_meta( $id, '_wp_attached_file' );
		wp_delete_attachment( $id, true );
	}
	foreach ( $paths as $path ) {
		if ( is_file( $path ) ) {
			unlink( $path );
		}
	}
	if ( $dir ) {
		rmdir( $dir );
		rmdir( $dir . '-other' );
	}
	if ( $playlist ) {
		wp_delete_post( $playlist, true );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $user_id );
}
