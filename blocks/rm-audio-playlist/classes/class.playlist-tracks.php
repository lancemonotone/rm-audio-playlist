<?php
/**
 * Clear playlist tracks and bulk downloadable settings.
 *
 * @package Rm_Audio_Playlist
 */

declare(strict_types=1);

namespace Rm_Audio_Playlist;

/**
 * Tracks repeater and playlist-scoped attachment updates.
 */
final class Playlist_Tracks {

	public function __construct() {
		add_filter( 'rm_audio_playlist_clear_tracks', array( self::class, 'filter_clear_tracks' ), 10, 2 );
		add_filter( 'rm_audio_playlist_set_downloadable_all', array( self::class, 'filter_set_downloadable_all' ), 10, 3 );
		add_filter( 'rm_audio_playlist_downloadable_bulk_state', array( self::class, 'filter_downloadable_bulk_state' ), 10, 2 );
	}

	/**
	 * @param mixed $result Prior filter value.
	 * @return array{deleted: int[], skipped: int[], errors: string[]}|mixed
	 */
	public static function filter_clear_tracks( $result, int $post_id ) {
		if ( null !== $result ) {
			return $result;
		}
		return self::clear( $post_id );
	}

	/**
	 * @param mixed $result Prior filter value.
	 * @return array{updated: int, downloadable: bool}|mixed
	 */
	public static function filter_set_downloadable_all( $result, int $post_id, bool $downloadable ) {
		if ( null !== $result ) {
			return $result;
		}
		return self::set_downloadable_all( $post_id, $downloadable );
	}

	/**
	 * @param mixed $result Prior filter value.
	 * @return 'all'|'none'|'mixed'|'empty'|mixed
	 */
	public static function filter_downloadable_bulk_state( $result, int $post_id ) {
		if ( null !== $result ) {
			return $result;
		}
		return self::downloadable_bulk_state( $post_id );
	}

	/**
	 * Remove track rows and delete eligible MP3 attachments.
	 *
	 * @return array{deleted: int[], skipped: int[], errors: string[]}
	 */
	public static function clear( int $post_id ): array {
		$deleted = array();
		$skipped = array();
		$errors  = array();

		$rows = get_field( Constants::REPEATER, $post_id );
		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		$remaining = array();
		$failed    = array();
		foreach ( $rows as $row ) {
			$file_id = self::attachment_id_from_repeater_file_value( $row[ Constants::FILE_KEY ] ?? null );
			if ( isset( $failed[ $file_id ] ) ) {
				$remaining[] = $row;
				continue;
			}
			if ( $file_id <= 0 || isset( $deleted[ $file_id ] ) || isset( $skipped[ $file_id ] ) ) {
				continue;
			}

			$path = self::playlist_attachment_path( $file_id, $post_id );
			if ( null === $path ) {
				$skipped[ $file_id ] = $file_id;
				continue;
			}

			if ( ! current_user_can( 'delete_post', $file_id ) ) {
				/* translators: %d: attachment ID. */
				$message = __( 'You do not have permission to delete attachment %d.', 'rm-audio-playlist' );
			} elseif ( ! Track_Upload::is_mp3( $path ) ) {
				$skipped[ $file_id ] = $file_id;
				continue;
			} else {
				wp_delete_attachment( $file_id, true );
				if ( ! get_post( $file_id ) ) {
					$deleted[ $file_id ] = $file_id;
					clearstatcache( true, $path );
					if ( file_exists( $path ) ) {
						$errors[] = sprintf(
							/* translators: %s: filename in the playlist upload folder. */
							__( 'Remove %s from the playlist upload folder manually. WordPress deleted its attachment record but left the file.', 'rm-audio-playlist' ),
							wp_basename( $path )
						);
					}
					continue;
				}
				/* translators: %d: attachment ID. */
				$message = __( 'Could not delete attachment %d.', 'rm-audio-playlist' );
			}

			$failed[ $file_id ] = true;
			$remaining[]      = $row;
			$errors[]         = sprintf( $message, $file_id );
		}

		if ( $remaining !== $rows ) {
			update_field( Constants::REPEATER, $remaining, $post_id );
			if ( $remaining !== ( get_field( Constants::REPEATER, $post_id ) ?: array() ) ) {
				$errors[] = __( 'Could not save the remaining tracks. Check the playlist before retrying.', 'rm-audio-playlist' );
			}
		}

		return array(
			'deleted' => array_values( $deleted ),
			'skipped' => array_values( $skipped ),
			'errors'  => $errors,
		);
	}

	/**
	 * Set Allow download on every track row that has an MP3.
	 *
	 * @return array{updated: int, downloadable: bool}|\WP_Error
	 */
	public static function set_downloadable_all( int $post_id, bool $downloadable ) {
		$rows = get_field( Constants::REPEATER, $post_id );
		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		$value   = $downloadable ? 1 : 0;
		$updated = 0;
		$failed  = false;
		$offset  = (int) acf_get_setting( 'row_index_offset' );

		foreach ( $rows as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$file_id = self::attachment_id_from_repeater_file_value( $row[ Constants::FILE_KEY ] ?? null );
			if ( $file_id <= 0 ) {
				continue;
			}
			++$updated;
			if ( $downloadable === (bool) ( $row[ Constants::DOWNLOADABLE_KEY ] ?? false ) ) {
				continue;
			}
			$selector = array( Constants::REPEATER, $index + $offset, Constants::DOWNLOADABLE_KEY );
			if ( ! update_sub_field( $selector, $value, $post_id ) ) {
				$failed = true;
			}
		}

		if ( $updated > 0 ) {
			acf_flush_value_cache( $post_id, Constants::REPEATER );
		}
		if ( $failed ) {
			return new \WP_Error(
				'rm_pl_downloadable_save_failed',
				__( 'Could not save all download settings. Check the playlist before retrying.', 'rm-audio-playlist' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'updated'      => $updated,
			'downloadable' => $downloadable,
		);
	}

	/**
	 * Bulk download toggle state for rows that have an MP3.
	 *
	 * @return 'all'|'none'|'mixed'|'empty'
	 */
	public static function downloadable_bulk_state( int $post_id ): string {
		$rows = get_field( Constants::REPEATER, $post_id );
		if ( ! is_array( $rows ) || array() === $rows ) {
			return 'empty';
		}

		$with_file = 0;
		$on        = 0;

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$file_id = self::attachment_id_from_repeater_file_value( $row[ Constants::FILE_KEY ] ?? null );
			if ( $file_id <= 0 ) {
				continue;
			}
			++$with_file;
			if ( ! empty( $row[ Constants::DOWNLOADABLE_KEY ] ) ) {
				++$on;
			}
		}

		if ( 0 === $with_file ) {
			return 'empty';
		}
		if ( 0 === $on ) {
			return 'none';
		}
		if ( $on === $with_file ) {
			return 'all';
		}
		return 'mixed';
	}

	private static function playlist_attachment_path( int $file_id, int $playlist_id ): ?string {
		$attachment = get_post( $file_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type
			|| $playlist_id !== (int) $attachment->post_parent || 'audio/mpeg' !== $attachment->post_mime_type ) {
			return null;
		}

		$path = get_attached_file( $file_id, true );
		if ( ! is_string( $path ) || $path !== get_attached_file( $file_id )
			|| 'mp3' !== strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) || ! is_file( $path ) || is_link( $path ) ) {
			return null;
		}

		// Core can also delete files listed in image attachment metadata.
		$metadata = wp_get_attachment_metadata( $file_id );
		foreach ( array( 'thumb', 'sizes', 'original_image', 'source_image', 'animated_video', 'animated_video_poster' ) as $key ) {
			if ( ! empty( $metadata[ $key ] ) ) {
				return null;
			}
		}
		if ( get_post_meta( $file_id, '_wp_attachment_backup_sizes', true ) ) {
			return null;
		}

		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}
		$base    = realpath( $uploads['basedir'] );
		$file    = realpath( $path );
		$subdir  = '/' . Upload_Dir::SUBDIR . '/' . $playlist_id;
		if ( ! $base || ! $file
			|| dirname( wp_normalize_path( $path ) ) !== untrailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . $subdir
			|| dirname( wp_normalize_path( $file ) ) !== untrailingslashit( wp_normalize_path( $base ) ) . $subdir ) {
			return null;
		}

		return $path;
	}

	/**
	 * @param mixed $file_raw ACF file subfield value.
	 */
	private static function attachment_id_from_repeater_file_value( $file_raw ): int {
		if ( is_array( $file_raw ) && isset( $file_raw['ID'] ) ) {
			return (int) $file_raw['ID'];
		}
		if ( is_numeric( $file_raw ) ) {
			return (int) $file_raw;
		}
		return 0;
	}
}

new Playlist_Tracks();
