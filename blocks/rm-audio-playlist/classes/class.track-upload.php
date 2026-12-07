<?php
/**
 * Validate new uploads from the playlist track field.
 *
 * @package Rm_Audio_Playlist
 */

declare(strict_types=1);

namespace Rm_Audio_Playlist;

final class Track_Upload {

	public function __construct() {
		add_filter( 'acf/upload_prefilter/key=' . Constants::TRACK_FILE_FIELD_KEY, array( self::class, 'validate' ), 10, 2 );
	}

	/**
	 * @param string[]             $errors Existing ACF validation errors.
	 * @param array<string, mixed> $file   Uploaded file data.
	 * @return string[]
	 */
	public static function validate( array $errors, array $file ): array {
		if ( $errors || ! empty( $file['error'] ) ) {
			return $errors;
		}

		$path = $file['tmp_name'] ?? null;
		if ( ! is_string( $path ) || '' === $path || ! self::is_mp3( $path ) ) {
			$errors[] = __( 'Choose a valid MP3 file.', 'rm-audio-playlist' );
		}

		return $errors;
	}

	private static function is_mp3( string $path ): bool {
		// Keep parser diagnostics out of the media upload response.
		ob_start();
		set_error_handler(
			static function ( int $severity, string $message ): bool {
				if ( error_reporting() & $severity ) {
					throw new \ErrorException( $message, 0, $severity );
				}
				return true;
			},
			E_WARNING | E_USER_WARNING
		);

		try {
			if ( ! is_file( $path ) || ! is_readable( $path ) || ! filesize( $path ) ) {
				return false;
			}

			if ( ! function_exists( 'wp_read_audio_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/media.php';
			}

			$metadata = wp_read_audio_metadata( $path );
			return 'mp3' === ( $metadata['fileformat'] ?? null )
				&& 'mp3' === ( $metadata['dataformat'] ?? null );
		} catch ( \Throwable $error ) {
			return false;
		} finally {
			restore_error_handler();
			ob_end_clean();
		}
	}
}

new Track_Upload();
