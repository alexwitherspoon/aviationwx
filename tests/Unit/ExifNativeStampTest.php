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
     * A JPEG carrying two Exif APP1 segments: a sacrificial block the stamp
     * replaces, then a foreign Software block. The splice must drop the
     * second block, not just replace the first, or a foreign block rides
     * along beside the compliant one and the allowlist has a hole.
     */
    public function testStamp_JpegDuplicateExifSegments_DropsAllButOne(): void
    {
        $dst = $this->tmpDir . '/two-segments.jpg';
        file_put_contents($dst, $this->buildTwoSegmentJpeg());
        $ts = strtotime('2026-05-04 05:06:07 UTC');

        $this->assertSame(
            2,
            $this->countJpegExifSegments(file_get_contents($dst)),
            'crafted input must carry two Exif APP1 segments'
        );

        $this->assertTrue(exifNativeStamp($dst, $ts, 'UTC'));

        $out = file_get_contents($dst);
        $this->assertStringNotContainsString(
            'EVIL-CAM-FIRMWARE',
            $out,
            'the second block must not survive the stamp'
        );
        $this->assertSame(
            1,
            $this->countJpegExifSegments($out),
            'a stamped JPEG carries exactly one Exif APP1'
        );

        $result = exifNativeRead($dst);
        $this->assertSame('2026:05:04 05:06:07', $result['DateTimeOriginal'] ?? null);
    }

    /**
     * A PNG carrying two eXIf chunks: a sacrificial block the stamp replaces,
     * then a foreign Software block. Same invariant as the JPEG case: the
     * stamped file carries exactly one EXIF block.
     */
    public function testStamp_PngDuplicateExifChunks_DropsAllButOne(): void
    {
        $dst = $this->tmpDir . '/two-exif.png';
        file_put_contents($dst, $this->buildTwoExifPng());
        $ts = strtotime('2026-05-04 05:06:07 UTC');

        $this->assertSame(
            2,
            $this->countPngExifChunks(file_get_contents($dst)),
            'crafted input must carry two eXIf chunks'
        );

        $this->assertTrue(exifNativeStamp($dst, $ts, 'UTC'));

        $out = file_get_contents($dst);
        $this->assertStringNotContainsString(
            'EVIL-CAM-FIRMWARE',
            $out,
            'the second block must not survive the stamp'
        );
        $this->assertStringNotContainsString(
            'SACRIFICIAL-CHUNK',
            $out,
            'the replaced block must not survive the stamp'
        );
        $this->assertSame(
            1,
            $this->countPngExifChunks($out),
            'a stamped PNG carries exactly one eXIf chunk'
        );

        $result = exifNativeRead($dst);
        $this->assertSame('2026:05:04 05:06:07', $result['DateTimeOriginal'] ?? null);
    }

    /**
     * A WebP carrying three EXIF chunks: a sacrificial block, a decoy block
     * holding exactly the capture time and GPS a stamp writes, and a foreign
     * Software block. The decoy shows why verification alone cannot close
     * this: in the broken state a reader parses the decoy, it passes, and the
     * foreign block rides along. The splice must strip every stale block.
     */
    public function testStamp_WebpDuplicateExifChunks_DropsAllButOne(): void
    {
        $dst = $this->tmpDir . '/three-exif.webp';
        file_put_contents($dst, $this->buildThreeExifWebp());
        $ts = strtotime('2026-05-04 05:06:07 UTC');

        $this->assertSame(
            3,
            $this->countWebpExifChunks(file_get_contents($dst)),
            'crafted input must carry three EXIF chunks'
        );

        $this->assertTrue(exifNativeStamp($dst, $ts, 'UTC'));

        $out = file_get_contents($dst);
        foreach (['SACRIFICIAL-CHUNK', 'DECOY-BLOCK', 'EVIL-CAM-FIRMWARE'] as $stale) {
            $this->assertStringNotContainsString(
                $stale,
                $out,
                "no stale EXIF block may survive the stamp: {$stale}"
            );
        }
        $this->assertSame(
            1,
            $this->countWebpExifChunks($out),
            'a stamped WebP carries exactly one EXIF chunk'
        );

        $result = exifNativeRead($dst);
        $this->assertSame('2026:05:04 05:06:07', $result['DateTimeOriginal'] ?? null);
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

    /**
     * A JPEG with two Exif APP1 segments between SOI and the rest of the
     * frame: a sacrificial block the stamp replaces, then a foreign Software
     * block that must not survive.
     */
    private function buildTwoSegmentJpeg(): string
    {
        $frame = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($frame, null, 85);
        $jpeg = (string) ob_get_clean();
        imagedestroy($frame);

        return substr($jpeg, 0, 2)
            . $this->jpegExifSegment($this->buildOrientationTiff())
            . $this->jpegExifSegment($this->buildForeignSoftwareTiff('EVIL-CAM-FIRMWARE'))
            . substr($jpeg, 2);
    }

    /**
     * An APP1 Exif segment wrapping a TIFF block.
     */
    private function jpegExifSegment(string $tiff): string
    {
        $payload = "Exif\x00\x00" . $tiff;
        return "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    }

    /**
     * A minimal PNG: signature, IHDR for an 8x8 truecolor image, two eXIf
     * chunks (sacrificial then foreign), IEND.
     */
    private function buildTwoExifPng(): string
    {
        $ihdrData = pack('N', 8) . pack('N', 8) . chr(8) . chr(2) . chr(0) . chr(0) . chr(0);
        return "\x89PNG\r\n\x1a\n"
            . $this->pngChunk('IHDR', $ihdrData)
            . $this->pngChunk('eXIf', $this->buildForeignSoftwareTiff('SACRIFICIAL-CHUNK'))
            . $this->pngChunk('eXIf', $this->buildForeignSoftwareTiff('EVIL-CAM-FIRMWARE'))
            . $this->pngChunk('IEND', '');
    }

    /**
     * A PNG chunk: length, type, data, CRC over type and data.
     */
    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    /**
     * A WebP with three EXIF chunks: a sacrificial block, a decoy block
     * carrying exactly the capture time and GPS a stamp writes, and a foreign
     * Software block. VP8X leads with the EXIF flag set; the image chunk is a
     * minimal stand-in.
     */
    private function buildThreeExifWebp(): string
    {
        $vp8x = 'VP8X' . pack('V', 10) . chr(0x08) . "\x00\x00\x00"
            . chr(7) . chr(0) . chr(0)
            . chr(7) . chr(0) . chr(0);
        $vp8 = 'VP8 ' . pack('V', 10) . "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";

        $decoy = exifNativeBuildTiff([
            'dt' => '2026:05:04 05:06:07',
            'offset' => '+00:00',
            'gpsDate' => '2026:05:04',
            'gpsTime' => [5, 6, 7],
            'imageDescription' => 'DECOY-BLOCK',
            'artist' => 'DECOY-BLOCK',
            'copyright' => 'DECOY-BLOCK',
            'userComment' => 'DECOY-BLOCK',
        ]);

        $body = $vp8x
            . $this->webpExifChunk($this->buildForeignSoftwareTiff('SACRIFICIAL-CHUNK'))
            . $this->webpExifChunk($decoy)
            . $this->webpExifChunk($this->buildForeignSoftwareTiff('EVIL-CAM-FIRMWARE'))
            . $vp8;

        // RIFF size covers everything after the size field: 'WEBP' plus body.
        return 'RIFF' . pack('V', strlen($body) + 4) . 'WEBP' . $body;
    }

    /**
     * A WebP EXIF chunk: fourcc, size, TIFF data, even padding.
     */
    private function webpExifChunk(string $tiff): string
    {
        $pad = strlen($tiff) % 2 === 0 ? '' : "\x00";
        return 'EXIF' . pack('V', strlen($tiff)) . $tiff . $pad;
    }

    /**
     * Little-endian TIFF, IFD0 with Orientation = 1 (inline SHORT). A minimal
     * valid block that parses without out-of-line data.
     */
    private function buildOrientationTiff(): string
    {
        $ifd0 = pack('v', 1);
        $ifd0 .= pack('v', 0x0112) . pack('v', 3) . pack('V', 1) . pack('v', 1) . pack('v', 0);
        $ifd0 .= pack('V', 0);
        return 'II' . pack('v', 42) . pack('V', 8) . $ifd0;
    }

    /**
     * Little-endian TIFF, IFD0 with a single foreign Software tag (0x0131):
     * header(8) + IFD0(18) = 26, then the out-of-line value.
     */
    private function buildForeignSoftwareTiff(string $software): string
    {
        $sw = $software . "\x00";
        $swOff = 26; // header(8) + IFD0(2 + 12 + 4) = 26
        $ifd0 = pack('v', 1);
        $ifd0 .= pack('v', 0x0131) . pack('v', 2) . pack('V', strlen($sw)) . pack('V', $swOff);
        $ifd0 .= pack('V', 0);
        $tiff = 'II' . pack('v', 42) . pack('V', 8) . $ifd0;
        return str_pad($tiff, $swOff, "\x00") . $sw;
    }

    /**
     * Count Exif APP1 segments in a JPEG, walking the segment chain up to
     * scan data the way a reader does.
     */
    private function countJpegExifSegments(string $bytes): int
    {
        $count = 0;
        $pos = 2;
        $length = strlen($bytes);
        while ($pos + 4 <= $length) {
            $marker = (ord($bytes[$pos]) << 8) | ord($bytes[$pos + 1]);
            if (($marker & 0xFF00) !== 0xFF00) {
                break;
            }
            if ($marker === 0xFFDA) {
                break;
            }
            if ($marker === 0xFFD8 || $marker === 0xFF01 || ($marker >= 0xFFD0 && $marker <= 0xFFD7)) {
                $pos += 2;
                continue;
            }
            $segLen = (ord($bytes[$pos + 2]) << 8) | ord($bytes[$pos + 3]);
            if ($segLen < 2 || $pos + 2 + $segLen > $length) {
                break;
            }
            if ($marker === 0xFFE1 && substr($bytes, $pos + 4, 6) === "Exif\x00\x00") {
                $count++;
            }
            $pos += 2 + $segLen;
        }
        return $count;
    }

    /**
     * Count eXIf chunks in a PNG.
     */
    private function countPngExifChunks(string $bytes): int
    {
        $count = 0;
        $pos = 8;
        $length = strlen($bytes);
        while ($pos + 8 <= $length) {
            $chunkLen = unpack('N', substr($bytes, $pos, 4))[1];
            if (substr($bytes, $pos + 4, 4) === 'eXIf') {
                $count++;
            }
            $pos += 12 + $chunkLen;
        }
        return $count;
    }

    /**
     * Count EXIF chunks in a WebP RIFF container.
     */
    private function countWebpExifChunks(string $bytes): int
    {
        $count = 0;
        $pos = 12;
        $length = strlen($bytes);
        while ($pos + 8 <= $length) {
            $fourcc = substr($bytes, $pos, 4);
            $chunkLen = unpack('V', substr($bytes, $pos + 4, 4))[1];
            if ($fourcc === 'EXIF') {
                $count++;
            }
            $pos += 8 + $chunkLen + ($chunkLen % 2);
        }
        return $count;
    }
}
