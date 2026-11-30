<?php
namespace Taphra\Ai\Http;

use Taphra\Ai\AiException;

/**
 * HTTP transport over ext-curl.
 *
 * stream() runs the request on a curl multi handle, so each chunk is yielded as soon as it
 * arrives instead of after the whole response has been read.
 */
final class CurlTransport implements HttpTransport
{
    /** Seconds to wait on the socket between two reads while streaming. */
    private const SELECT_TIMEOUT = 1.0;

    /**
     * Send the request and return the status and the whole body, whatever the status.
     *
     * @throws AiException On a connection or transfer error (no complete HTTP response)
     */
    public function post(HttpRequest $request): HttpResponse
    {
        $ch = $this->handle($request);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error  = curl_error($ch);

        if ($body === false || $error !== '') {
            throw new AiException('cURL error: ' . ($error !== '' ? $error : 'no response'));
        }

        return new HttpResponse($status, (string) $body);
    }

    /**
     * Send the request on a curl multi handle and yield each body chunk as soon as it arrives.
     * With a status of 400 or more nothing is yielded: the error body is collected and thrown.
     *
     * @throws HttpStatusException On an HTTP error status
     * @throws AiException On a connection or transfer error
     */
    public function stream(HttpRequest $request): \Generator
    {
        $status = 0;
        $buffer = '';

        $ch = $this->handle($request);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$status): int {
            // A response can carry several status lines (100 Continue, redirects): keep the last one.
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
            return strlen($line);
        });
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $data) use (&$buffer): int {
            $buffer .= $data;
            return strlen($data);
        });

        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $ch);

        $errorBody = '';
        try {
            do {
                $code = curl_multi_exec($multi, $running);
                if ($buffer !== '') {
                    $chunk  = $buffer;
                    $buffer = '';
                    if ($status >= 400) {
                        $errorBody .= $chunk;
                    } else {
                        yield $chunk;
                    }
                }
                if ($running > 0 && $code === CURLM_OK) {
                    curl_multi_select($multi, self::SELECT_TIMEOUT);
                }
            } while ($running > 0 && $code === CURLM_OK);

            if ($buffer !== '') {
                if ($status >= 400) {
                    $errorBody .= $buffer;
                } else {
                    yield $buffer;
                }
                $buffer = '';
            }

            $info  = curl_multi_info_read($multi);
            $error = curl_error($ch);
            if ($error === '' && is_array($info) && ($info['result'] ?? CURLE_OK) !== CURLE_OK) {
                $error = curl_strerror($info['result']);
            }
            if ($code !== CURLM_OK && $error === '') {
                $error = curl_multi_strerror($code) ?? 'transfer failed';
            }
            if ($error !== '') {
                throw new AiException("cURL error: $error");
            }
            if ($status >= 400) {
                throw new HttpStatusException($status, $errorBody);
            }
        } finally {
            curl_multi_remove_handle($multi, $ch);
            curl_multi_close($multi);
        }
    }

    /**
     * @return \CurlHandle
     */
    private function handle(HttpRequest $request)
    {
        $ch = curl_init($request->url);
        if ($ch === false) {
            throw new AiException("cURL could not start a request to {$request->url}");
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $request->body,
            CURLOPT_HTTPHEADER     => $request->headerLines(),
            CURLOPT_TIMEOUT        => $request->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        return $ch;
    }
}
