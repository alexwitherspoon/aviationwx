<?php
/**
 * Curl execution helper with mid-transfer signal dispatch.
 *
 * The exec wrapper runs a transfer through a short-poll curl_multi loop
 * that dispatches pending signals between polls. A worker blocked inside
 * curl_exec has no PHP control point: libcurl swallows the EINTR from a
 * stop signal and keeps waiting, so the worker's cancel trap (SIGTERM/SIGINT)
 * would only run once the transfer finished. The poll gives the trap a
 * control point at least every 100 ms, so a worker that is mid-transfer
 * when a deploy stop lands exits 143 promptly instead of riding out the
 * response or the grace-period SIGKILL.
 *
 * Callers: the weather refresh (scripts/fetch-weather.php), the webcam
 * acquisition paths in lib/webcam-acquisition.php, the NOTAM NMS GET in
 * lib/notam/http.php, the NOTAM bearer-token fetch in lib/notam/auth.php,
 * and the VRM station-power GET in
 * lib/station-power/provider/VrmStationPowerProvider.php.
 */

/**
 * Execute a transfer, dispatching pending signals between polls.
 *
 * Timeout semantics are unchanged: the CURLOPT_TIMEOUT and
 * CURLOPT_CONNECTTIMEOUT set on the handle still apply inside libcurl. The
 * poll loop only adds signal control points, so the worker's cancel trap
 * (SIGTERM/SIGINT) and self-timeout (SIGALRM) can exit mid-transfer.
 *
 * Falls back to a plain curl_exec when pcntl is unavailable: there is then
 * no signal to dispatch, and the transfer blocks as before.
 *
 * The handle stays open on return; the caller owns closing it.
 *
 * @param \CurlHandle $ch Handle with transfer options already set
 * @return array{body: string|false, http_code: int, error: string}
 *   body is the response body on a completed transfer (false when the
 *   transfer itself failed), http_code is the status line (0 with no
 *   response), and error is the transport error text ('' on success).
 */
function curlExecWithSignalDispatch(\CurlHandle $ch): array
{
    if (!function_exists('pcntl_signal_dispatch')) {
        return [
            'body' => curl_exec($ch),
            'http_code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'error' => curl_error($ch),
        ];
    }

    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $ch);

    do {
        $status = curl_multi_exec($mh, $stillRunning);
        if ($status !== CURLM_OK) {
            break;
        }
        if ($stillRunning > 0) {
            // Cap the poll at 100 ms so a stop signal dispatches promptly.
            // -1 means libcurl has no sockets to wait on (name resolution,
            // a pending timeout), so rest briefly instead of spinning the
            // dispatch loop at full speed.
            if (curl_multi_select($mh, 0.1) === -1) {
                usleep(20000);
            }
            pcntl_signal_dispatch();
        }
    } while ($stillRunning > 0);

    $failed = false;
    $failedCode = 0;
    while (($info = curl_multi_info_read($mh)) !== false) {
        if (($info['result'] ?? 0) !== CURLE_OK) {
            $failed = true;
            $failedCode = (int) $info['result'];
        }
    }

    $body = $failed ? false : curl_multi_getcontent($ch);

    curl_multi_remove_handle($mh, $ch);
    curl_multi_close($mh);

    // The transport error text reads empty while the transfer is still being
    // driven by the multi loop; it populates once the completion message is
    // drained off the info queue. Reading it here, after teardown, gets the
    // detailed text. Fall back to the completion constant's generic string
    // if the handle still has no text.
    $error = curl_error($ch);
    if ($error === '' && $failed) {
        $error = curl_strerror($failedCode);
    }

    return [
        'body' => $body,
        'http_code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'error' => $error,
    ];
}
