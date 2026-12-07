# Upload validation regression

Use a disposable local WordPress install with ACF Pro and RM Audio Playlist active. Set these constants in its `wp-config.php` before WordPress loads.

```php
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'RM_AUDIO_PLAYLIST_TEST_SITE', true );
```

From the plugin directory, run the script with the path to that install.

```sh
php tests/upload-validation.php /path/to/disposable/wordpress
php tests/playlist-admin.php /path/to/disposable/wordpress
```

The upload script reports playlist validation through ACF separately from WordPress core's file-type check and checks upload routing. The admin script exercises the REST routes with synthetic attachments and checks permissions, partial deletion, and failed saves. Both use disposable records. The unreadable-file check requires POSIX permissions and skips if the process can still read the file.

For the four-run Windows matrix, set `$site` to the disposable install's WordPress directory. Start its database first. These commands use Local's PHP executables and load the extensions explicitly.

```powershell
$site = 'C:\path\to\disposable\wordpress'
$services = Join-Path $env:APPDATA 'Local\lightning-services'
foreach ($build in @('php-7.4.30+5', 'php-8.3.0+1')) {
    $bin = Join-Path $services "$build\bin\win64"
    & "$bin\php.exe" -n -d "extension_dir=$bin\ext" -d extension=mysqli tests/upload-validation.php $site
    Write-Host "Exit with Fileinfo off: $LASTEXITCODE"
    & "$bin\php.exe" -n -d "extension_dir=$bin\ext" -d extension=mysqli -d extension=fileinfo tests/upload-validation.php $site
    Write-Host "Exit with Fileinfo on: $LASTEXITCODE"
}
```

### Legacy Fileinfo

On Windows PHP 7.4.3 with libmagic 5.37, Fileinfo identifies the original `tagged-cbr.mp3` as `application/x-font-gdos`. The playlist validator accepts it, but WordPress rejects it even with the plugin inactive. The test reports this exact fixture and detector result as `KNOWN ISSUE`. Any unexpected rejection fails the run. PHP 8.3.0 with libmagic 5.43 recognized the fixture as MP3. [Upstream libmagic 5.38 change](https://git.in-ulm.de/cbiedl/file/commit/460653f3bac4bebe30ec0af82cf82fd2f502651c#L10089)

## Fixtures

Generate the fixtures from a synthetic 440 Hz sine wave with FFmpeg and libmp3lame. Run these commands from the plugin directory.

```sh
ffmpeg -f lavfi -i sine=frequency=440:sample_rate=44100:duration=0.4 -c:a libmp3lame -b:a 64k -id3v2_version 3 -metadata 'title=Test tone' tests/fixtures/tagged-cbr.mp3
ffmpeg -f lavfi -i sine=frequency=440:sample_rate=44100:duration=0.4 -c:a libmp3lame -q:a 4 -id3v2_version 0 tests/fixtures/untagged-vbr.mp3
ffmpeg -f lavfi -i sine=frequency=440:sample_rate=8000:duration=0.1 -c:a pcm_s16le tests/fixtures/tone.wav
```

Keep the checked-in `tagged-cbr.mp3` for the legacy Fileinfo check. Encoder versions can produce different bytes from the same command.

## Playlist editor checklist

- Upload the tagged and untagged MP3s through the track field. Confirm that they appear in the Media Library and are stored in the playlist directory.
- Upload a copy of the WAV fixture named `tone.mp3`. Confirm that the track field shows an error and no attachment is created.
- Upload playlist artwork and confirm that it lands in the same playlist directory. Upload an image from the standalone Media Library and confirm it uses the normal uploads directory.
- Select existing attachments for a track and artwork, save the playlist, then check playback and artwork on both a new playlist and a previously saved one.
- With a site policy that excludes MP3, confirm that a valid track is rejected. On Multisite, repeat with the network upload settings allowing MP3 and then excluding the entire MP3/M4A/M4B group.
