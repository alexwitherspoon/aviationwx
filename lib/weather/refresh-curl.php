<?php
/**
 * Curl handle builder for the weather refresh request.
 *
 * Execute the handle through curlExecWithSignalDispatch() in
 * lib/curl-exec.php, not a bare curl_exec: the poll loop there gives the
 * worker's cancel trap a control point mid-transfer.
 */

/**
 * Build the curl handle for one weather refresh request.
 *
 * @param string $url Full weather endpoint URL
 * @return \CurlHandle
 */
function weatherRefreshCurlHandle(string $url): \CurlHandle
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 45, // Match weather.php timeout
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'AviationWX Weather Cron Bot',
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
        ],
    ]);

    return $ch;
}
