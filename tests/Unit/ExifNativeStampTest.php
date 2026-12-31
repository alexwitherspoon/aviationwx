<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/exif/read.php';
require_once __DIR__ . '/../../lib/exif/write.php';

/**
 * Unit tests for the native EXIF stamp writer.
 *
 * Stamps are applied to copies of the committed fixtures so the originals are
 * never mutated by the suite.
 */
class ExifNativeStampTest extends TestCase
{
    private string $fixtureDir;
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtureDir = __DIR__ . '/../Fixtures/webcam-exif';
        $this->tmpDir = sys_get_temp_dir() . '/exifnative-' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    public function testStamp_WritesAndVerifiesOnFreshImage(): void
    {
        foreach (['no_exif.jpg', 'png_no_exif.png', 'webp_no_exif.webp'] as $fixture) {
            $src = $this->fixtureDir . '/' . $fixture;
            $dst = $this->tmpDir . '/stamped.' . pathinfo($fixture, PATHINFO_EXTENSION);
            copy($src, $dst);
            $mtimeBefore = filemtime($dst);
            $ts = strtotime('2025-03-04 05:06:07 UTC');

            $this->assertTrue(exifNativeStamp($dst, $ts, 'UTC'), "stamp {$fixture}");

            $result = exifNativeRead($dst);
            $this->assertSame('ok', $result['status'], "status {$fixture}");
            $this->assertSame('2025:03:04 05:06:07', $result['DateTimeOriginal'] ?? null, "dt {$fixture}");
            $this->assertSame('+00:00', $result['OffsetTimeOriginal'] ?? null, "offset {$fixture}");
            $this->assertSame('2025:03:04', $result['GpsDateStamp'] ?? null, "gps date {$fixture}");
            $this->assertSame([5, 6, 7], array_values(array_map('intval', $result['GpsTimeComponents'] ?? [])), "gps time {$fixture}");
            $this->assertSame(
                strtotime('2025-03-04 05:06:07 UTC'),
                exifNativeGpsUtcTimestamp($result['GpsDateStamp'], $result['GpsTimeComponents']),
                "gps utc {$fixture}"
            );
            $this->assertSame('Aviation weather webcam image processed by AviationWX.org', $result['ImageDescription'] ?? null, "desc {$fixture}");
            $this->assertSame('AviationWX.org', $result['Artist'] ?? null, "artist {$fixture}");
            $this->assertSame('© AviationWX.org and image contributors', $result['Copyright'] ?? null, "copyright {$fixture}");
            $this->assertSame('Processed by AviationWX.org', $result['UserComment'] ?? null, "usercomment {$fixture}");
            $this->assertSame($mtimeBefore, filemtime($dst), "mtime {$fixture}");
        }
    }

    public function testStamp_ReplacesExistingExif(): void
    {
        $dst = $this->tmpDir . '/replaced.jpg';
        copy($this->fixtureDir . '/push_full.jpg', $dst);
        $ts = strtotime('2026-06-07 08:09:10 UTC');

        $this->assertTrue(exifNativeStamp($dst, $ts, 'UTC'));
        $result = exifNativeRead($dst);
        $this->assertSame('2026:06:07 08:09:10', $result['DateTimeOriginal'] ?? null);
        $this->assertSame('2026:06:07', $result['GpsDateStamp'] ?? null);
    }

    public function testStamp_PreservesMakeModelOrientation(): void
    {
        $dst = $this->tmpDir . '/geometry.jpg';
        copy($this->fixtureDir . '/source_with_geom.jpg', $dst);
        $ts = strtotime('2026-02-02 03:04:05 UTC');

        $this->assertTrue(exifNativeStamp($dst, $ts, 'UTC'));
        $result = exifNativeRead($dst);
        $this->assertSame('2026:02:02 03:04:05', $result['DateTimeOriginal'] ?? null, 'stamp must update capture time');
        $this->assertSame('PineCam', $result['Make'] ?? null, 'Make must survive a stamp');
        $this->assertSame('PC-9000', $result['Model'] ?? null, 'Model must survive a stamp');
        $this->assertSame(6, $result['Orientation'] ?? null, 'Orientation must survive a stamp');
    }

    public function testStamp_OnFreshImage_AddsNoMakeModelOrientation(): void
    {
        $dst = $this->tmpDir . '/fresh.jpg';
        copy($this->fixtureDir . '/no_exif.jpg', $dst);

        $this->assertTrue(exifNativeStamp($dst, strtotime('2025-03-04 05:06:07 UTC'), 'UTC'));
        $result = exifNativeRead($dst);
        $this->assertArrayNotHasKey('Make', $result);
        $this->assertArrayNotHasKey('Model', $result);
        $this->assertArrayNotHasKey('Orientation', $result);
    }

    public function testStamp_MissingFile_ReturnsFalse(): void
    {
        $this->assertFalse(exifNativeStamp($this->tmpDir . '/missing.jpg', 1700000000, 'UTC'));
    }

    public function testStamp_UnsupportedFormat_FailsClosed(): void
    {
        $txt = $this->tmpDir . '/not-an-image.txt';
        file_put_contents($txt, 'plain text');
        $before = file_get_contents($txt);
        $this->assertFalse(exifNativeStamp($txt, 1700000000, 'UTC'));
        $this->assertSame($before, file_get_contents($txt), 'unsupported input must not be touched');
    }

    public function testStamp_NullTimestamp_UsesMtime(): void
    {
        $dst = $this->tmpDir . '/mtime.jpg';
        copy($this->fixtureDir . '/no_exif.jpg', $dst);
        $mtime = filemtime($dst);

        $this->assertTrue(exifNativeStamp($dst, null, 'UTC'));
        $result = exifNativeRead($dst);
        $this->assertNotNull($result['DateTimeOriginal'] ?? null);
        $this->assertSame($mtime, filemtime($dst));
    }

    /**
     * The rich fixture stands in for camera output: body serial, owner name,
     * MakerNote, ImageUniqueID, Software, and an IFD1 thumbnail alongside the
     * Make/Model/Orientation the stamp may carry. The stamp is the one point
     * where served-image metadata is decided, so everything outside the
     * allowlist and the stamp-managed set must be gone after stamping.
     */
    public function testStamp_RichMetadata_DropsSensitiveTagsAndCarriesAllowlist(): void
    {
        $dst = $this->tmpDir . '/rich-drop.jpg';
        copy($this->fixtureDir . '/rich_metadata.jpg', $dst);

        $this->assertTrue(exifNativeStamp($dst, strtotime('2025-03-04 05:06:07 UTC'), 'UTC'));

        $bytes = file_get_contents($dst);
        $secrets = [
            'SN-987654321',
            'Jane Q. Public',
            'MAKERNOTE-SECRET-BLOB',
            'LegacyFirmware 1.2.3',
            '0123456789ABCDEF0123456789ABCDEF',
        ];
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $bytes, "must not survive the stamp: {$secret}");
        }

        $result = exifNativeRead($dst);
        $this->assertSame('AVX Optics', $result['Make'] ?? null);
        $this->assertSame('Probe Cam 3000', $result['Model'] ?? null);
        $this->assertSame(6, $result['Orientation'] ?? null);
        $this->assertSame('2025:03:04 05:06:07', $result['DateTimeOriginal'] ?? null);
        $this->assertSame('+00:00', $result['OffsetTimeOriginal'] ?? null);
        $this->assertSame('2025:03:04', $result['GpsDateStamp'] ?? null);
    }

    /**
     * Preserve mode keeps the camera's own capture pair: DateTimeOriginal is
     * the camera's local time, OffsetTimeOriginal the camera's offset. GPS
     * stays the authoritative UTC and is written from the passed timestamp.
     * This is the path normalizeExifToUtc Case D relies on.
     */
    public function testStamp_PreserveOriginalCapture_KeepsCameraTimePair(): void
    {
        $dst = $this->tmpDir . '/rich-preserve.jpg';
        copy($this->fixtureDir . '/rich_metadata.jpg', $dst);

        $this->assertTrue(exifNativeStamp($dst, strtotime('2025-03-04 05:06:07 UTC'), 'UTC', true));

        $result = exifNativeRead($dst);
        $this->assertSame('2026:05:04 03:02:01', $result['DateTimeOriginal'] ?? null,
            'camera local time must survive a preserve stamp');
        $this->assertSame('+09:00', $result['OffsetTimeOriginal'] ?? null,
            'the camera offset must travel with the camera time');
        $this->assertSame('2025:03:04', $result['GpsDateStamp'] ?? null);
        $this->assertSame([5, 6, 7], array_values(array_map('intval', $result['GpsTimeComponents'] ?? [])));

        // The allowlist still applies in preserve mode.
        $this->assertStringNotContainsString('SN-987654321', file_get_contents($dst));
        $this->assertSame('AVX Optics', $result['Make'] ?? null);
    }

    /**
     * Structural invariant: the written block may only contain allowlist tags
     * carried from the camera (Make, Model, Orientation) and tags the stamp
     * manages itself. Anything else in the block is a leak.
     */
    public function testStamp_WrittenBlock_ContainsOnlyAllowlistedAndManagedTags(): void
    {
        $allowlist = [0x010F, 0x0110, 0x0112];
        $managed = [
            0x010E, 0x013B, 0x8298, 0x0213, 0x8769, 0x8825,
            0x9000, 0x9101, 0x9003, 0x9011, 0x9286, 0xA001, 0xA002, 0xA003,
            0x0000, 0x0007, 0x001D,
        ];
        // The spec stays hardcoded here on purpose. The enforcement constants
        // must agree with it, or drift fails loudly in both directions.
        $this->assertSame($allowlist, EXIF_STAMP_CARRY_ALLOWLIST);
        $this->assertSame($managed, EXIF_STAMP_MANAGED_TAGS);
        $allowed = array_merge($allowlist, $managed);

        $dst = $this->tmpDir . '/rich-structure.jpg';
        copy($this->fixtureDir . '/rich_metadata.jpg', $dst);
        $this->assertTrue(exifNativeStamp($dst, strtotime('2025-03-04 05:06:07 UTC'), 'UTC'));

        $tiff = exifNativeJpegExtractTiff(file_get_contents($dst));
        $this->assertNotNull($tiff);
        foreach (exifNativeParseTiffTags($tiff) as $group => $entries) {
            foreach (array_keys($entries) as $tag) {
                $this->assertContains(
                    $tag,
                    $allowed,
                    'tag 0x' . strtoupper(dechex((int) $tag)) . " outside the allowlist in {$group}"
                );
            }
        }
    }

    /**
     * The value checks cannot see a leak: a block can carry the right capture
     * time and GPS and still smuggle a foreign tag. The allowlist invariant
     * inside verification is what fails closed. The file is crafted
     * byte-for-byte; no writer in the pipeline produces this shape, it stands
     * in for one that did.
     */
    public function testVerifyStamp_BlockWithForeignTag_FailsClosed(): void
    {
        $path = $this->tmpDir . '/leaky.jpg';
        file_put_contents($path, $this->buildLeakyJpeg());

        $this->assertFalse(
            exifNativeVerifyStamp($path, '2026:05:04 05:06:07', strtotime('2026-05-04 05:06:07 UTC')),
            'a foreign tag in the written block must fail verification even when values check out'
        );
    }

    /**
     * The parser only walks ifd0-level pointers. A second 0x8769 inside the
     * Exif sub-IFD aims at an IFD the parser never reads, so the foreign tag
     * in it never surfaces in the parsed groups. The invariant has to reject
     * the mispositioned pointer itself.
     */
    public function testVerifyStamp_NestedPointerHidingForeignTag_FailsClosed(): void
    {
        $path = $this->tmpDir . '/nested-pointer.jpg';
        file_put_contents($path, $this->buildNestedPointerJpeg());

        $this->assertFalse(
            exifNativeVerifyStamp($path, '2026:05:04 05:06:07', strtotime('2026-05-04 05:06:07 UTC')),
            'a pointer outside IFD0 must fail verification even though its target is never parsed'
        );
    }

    /**
     * A JPEG whose EXIF block carries the capture time and GPS the verify
     * checks for, plus a foreign Software tag. Little-endian TIFF: header(8)
     * + IFD0(42) + Exif IFD(18) + GPS IFD(42), then out-of-line blobs.
     */
    private function buildLeakyJpeg(): string
    {
        $ifd0Offset = 8;
        $exifOffset = 50;
        $gpsOffset = 68;

        $software = 'LEAKED-SOFTWARE' . "\x00";
        $dto = '2026:05:04 05:06:07' . "\x00";
        $gpsTime = pack('V', 5) . pack('V', 1) . pack('V', 6) . pack('V', 1) . pack('V', 7) . pack('V', 1);
        $gpsDate = '2026:05:04' . "\x00";

        // Offsets computed, never guessed.
        $blobsStart = 110;
        $softwareOffset = $blobsStart;
        $dtoOffset = $softwareOffset + strlen($software);
        $gpsTimeOffset = $dtoOffset + strlen($dto);
        $gpsDateOffset = $gpsTimeOffset + strlen($gpsTime);

        // IFD0 ascending: Software (foreign), Exif IFD pointer, GPS IFD pointer.
        $ifd0 = pack('v', 3)
            . pack('v', 0x0131) . pack('v', 2) . pack('V', strlen($software)) . pack('V', $softwareOffset)
            . pack('v', 0x8769) . pack('v', 4) . pack('V', 1) . pack('V', $exifOffset)
            . pack('v', 0x8825) . pack('v', 4) . pack('V', 1) . pack('V', $gpsOffset)
            . pack('V', 0);

        // Exif sub-IFD: the camera's capture time.
        $exif = pack('v', 1)
            . pack('v', 0x9003) . pack('v', 2) . pack('V', strlen($dto)) . pack('V', $dtoOffset)
            . pack('V', 0);

        // GPS IFD: version, time, datestamp.
        $gps = pack('v', 3)
            . pack('v', 0x0000) . pack('v', 7) . pack('V', 4) . pack('C*', 2, 3, 0, 0)
            . pack('v', 0x0007) . pack('v', 5) . pack('V', 3) . pack('V', $gpsTimeOffset)
            . pack('v', 0x001D) . pack('v', 2) . pack('V', strlen($gpsDate)) . pack('V', $gpsDateOffset)
            . pack('V', 0);

        $tiff = 'II' . pack('v', 42) . pack('V', $ifd0Offset)
            . $ifd0 . $exif . $gps
            . $software . $dto . $gpsTime . $gpsDate;

        return $this->wrapTiffInJpeg($tiff);
    }

    /**
     * A JPEG whose Exif sub-IFD carries a second 0x8769 pointer aimed at a
     * hidden IFD holding a Software tag. Little-endian TIFF: header(8) +
     * IFD0(30) + Exif(30) + GPS(42) + hidden IFD(18), then blobs.
     */
    private function buildNestedPointerJpeg(): string
    {
        $ifd0Offset = 8;
        $exifOffset = 38;
        $gpsOffset = 68;
        $hiddenOffset = 110;

        $software = 'HIDDEN-SOFTWARE' . "\x00";
        $dto = '2026:05:04 05:06:07' . "\x00";
        $gpsTime = pack('V', 5) . pack('V', 1) . pack('V', 6) . pack('V', 1) . pack('V', 7) . pack('V', 1);
        $gpsDate = '2026:05:04' . "\x00";

        // Offsets computed, never guessed.
        $blobsStart = 128;
        $softwareOffset = $blobsStart;
        $dtoOffset = $softwareOffset + strlen($software);
        $gpsTimeOffset = $dtoOffset + strlen($dto);
        $gpsDateOffset = $gpsTimeOffset + strlen($gpsTime);

        // IFD0 ascending: Exif IFD pointer, GPS IFD pointer.
        $ifd0 = pack('v', 2)
            . pack('v', 0x8769) . pack('v', 4) . pack('V', 1) . pack('V', $exifOffset)
            . pack('v', 0x8825) . pack('v', 4) . pack('V', 1) . pack('V', $gpsOffset)
            . pack('V', 0);

        // Exif sub-IFD ascending: nested 0x8769 (hidden IFD), capture time.
        $exif = pack('v', 2)
            . pack('v', 0x8769) . pack('v', 4) . pack('V', 1) . pack('V', $hiddenOffset)
            . pack('v', 0x9003) . pack('v', 2) . pack('V', strlen($dto)) . pack('V', $dtoOffset)
            . pack('V', 0);

        // GPS IFD: version, time, datestamp.
        $gps = pack('v', 3)
            . pack('v', 0x0000) . pack('v', 7) . pack('V', 4) . pack('C*', 2, 3, 0, 0)
            . pack('v', 0x0007) . pack('v', 5) . pack('V', 3) . pack('V', $gpsTimeOffset)
            . pack('v', 0x001D) . pack('v', 2) . pack('V', strlen($gpsDate)) . pack('V', $gpsDateOffset)
            . pack('V', 0);

        // Hidden IFD: one Software tag the parser never reads.
        $hidden = pack('v', 1)
            . pack('v', 0x0131) . pack('v', 2) . pack('V', strlen($software)) . pack('V', $softwareOffset)
            . pack('V', 0);

        $tiff = 'II' . pack('v', 42) . pack('V', $ifd0Offset)
            . $ifd0 . $exif . $gps . $hidden
            . $software . $dto . $gpsTime . $gpsDate;

        return $this->wrapTiffInJpeg($tiff);
    }

    /**
     * Splice a TIFF block into a minimal JPEG as an APP1 Exif segment.
     */
    private function wrapTiffInJpeg(string $tiff): string
    {
        $frame = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($frame, null, 85);
        $jpeg = (string) ob_get_clean();
        imagedestroy($frame);

        $payload = "Exif\x00\x00" . $tiff;
        $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
        return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
    }
}
