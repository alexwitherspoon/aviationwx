<?php
/**
 * Shared webcam schema predicates.
 *
 * The runtime load gate (validateRuntimeConfigSchema) and the offline
 * deploy gate (validateAirportsJsonStructure) route webcams through the
 * same rules, and hasWebcamAcquisitionConfigured() uses the same routing
 * predicates. These predicates and the type allow-list live here so the
 * two validation gates cannot drift apart again (issue #565).
 *
 * Runtime behavior is the source of truth:
 * - Push cameras are driven by push_config, not by the type string.
 * - A missing type auto-detects at acquisition (default mjpeg), so it is
 *   not a schema error; an explicit unknown type is a config typo.
 * - rtsp_transport is optional and defaults to tcp at acquisition; when
 *   present it must be tcp or udp.
 * - enabled:false marks a reserved UI slot: acquisition fields are not
 *   required and the type allow-list does not run.
 * - An enabled aviationwx_api camera must carry a name alongside base_url;
 *   the airport page renders $cam['name'] for every webcam.
 *
 * Helpers return booleans, not error strings: each gate keeps its own
 * message format.
 */

/**
 * The webcam type vocabulary the config gates accept, matching
 * docs/CONFIGURATION.md. The gates match type exactly and do not
 * normalize case or whitespace: an explicit type outside this list is a
 * config typo. A missing type is valid; acquisition auto-detects it and
 * defaults to mjpeg.
 *
 * @return array<int, string>
 */
function webcamKnownTypes(): array
{
    return ['mjpeg', 'static_jpeg', 'static_png', 'rtsp', 'aviationwx_api', 'push'];
}

/**
 * Whether a webcam entry is a push camera. Push cameras are driven by
 * push_config, not by the type string: an entry carrying push_config
 * without type: 'push' still routes to the push pipeline.
 *
 * @param array $webcam Single camera object from airport `webcams[]`
 */
function webcamIsPush(array $webcam): bool
{
    return (isset($webcam['type']) && $webcam['type'] === 'push')
        || isset($webcam['push_config']);
}

/**
 * Whether a webcam entry is a reserved UI slot (enabled:false). The slot
 * is intentionally not acquiring, so acquisition fields are not required
 * and the type allow-list does not run.
 *
 * @param array $webcam Single camera object from airport `webcams[]`
 */
function webcamIsDisabledPlaceholder(array $webcam): bool
{
    return isset($webcam['enabled']) && $webcam['enabled'] === false;
}

/**
 * Whether a webcam entry's type is acceptable. A missing type is valid:
 * production auto-detects the source and defaults to mjpeg. An explicit
 * type outside the allow-list is a typo and fails the gates. The
 * comparison is strict, so a boolean type cannot coerce its way in.
 *
 * @param array $webcam Single camera object from airport `webcams[]`
 */
function webcamTypeIsAllowed(array $webcam): bool
{
    if (!isset($webcam['type'])) {
        return true;
    }

    return in_array($webcam['type'], webcamKnownTypes(), true);
}

/**
 * Whether a webcam entry's rtsp_transport is acceptable. The key is
 * optional: webcam-acquisition.php defaults it to tcp when absent. When
 * present it must be tcp or udp, case-insensitive, matching the runtime
 * gate. Non-string values are invalid and rejected here cleanly, so
 * acquisition's strtolower() never sees a non-string.
 *
 * @param array $webcam Single camera object from airport `webcams[]`
 */
function webcamIsRtspTransportValid(array $webcam): bool
{
    if (!isset($webcam['rtsp_transport'])) {
        return true;
    }

    if (!is_string($webcam['rtsp_transport'])) {
        return false;
    }

    return in_array(strtolower($webcam['rtsp_transport']), ['tcp', 'udp'], true);
}

/**
 * Whether a webcam entry carries a usable name: present, a string, and
 * non-empty.
 *
 * Reading B (#565): the airport page renders $cam['name'] for every
 * webcam, so an enabled aviationwx_api camera must carry a name alongside
 * base_url. Both validation gates call this predicate inside their
 * federated branch, so the two cannot drift on what "has a name" means.
 * Disabled placeholders (enabled:false) are exempt: the gates skip
 * acquisition-field checks for them before reaching this predicate.
 *
 * @param array $webcam Single camera object from airport `webcams[]`
 */
function webcamHasName(array $webcam): bool
{
    return isset($webcam['name'])
        && is_string($webcam['name'])
        && trim($webcam['name']) !== '';
}
