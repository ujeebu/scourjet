<?php
/**
 * Loaded by NoNetwork::install() only, while the test suite's network guard is on. Taphra's AI
 * clients (Anthropic, OpenAI, Ollama: their transport, Taphra\Ai\Http\CurlTransport) call curl_exec and,
 * streaming, curl_multi_add_handle, and PHPMailer's SMTP
 * client stream_socket_client and fsockopen, unqualified in their own namespaces: PHP looks for a
 * function of that name in the namespace first, so these ask the guard before PHP's own runs.
 * Installed before the first such call of the process (the phpunit run's extension, a child
 * process's auto_prepend_file), they see every one.
 */

namespace Taphra\Ai\Http {
    if (!\function_exists(__NAMESPACE__ . '\curl_exec')) {
        function curl_exec(\CurlHandle $handle): string|bool
        {
            \App\Lib\Net\NoNetwork::check((string) \curl_getinfo($handle, \CURLINFO_EFFECTIVE_URL), "Taphra's AI client");
            return \curl_exec($handle);
        }
    }
    // A streamed answer runs on a multi handle: its request is asked about as it joins one.
    if (!\function_exists(__NAMESPACE__ . '\curl_multi_add_handle')) {
        function curl_multi_add_handle(\CurlMultiHandle $multi, \CurlHandle $handle): int
        {
            \App\Lib\Net\NoNetwork::check((string) \curl_getinfo($handle, \CURLINFO_EFFECTIVE_URL), "Taphra's AI client");
            return \curl_multi_add_handle($multi, $handle);
        }
    }
}

namespace PHPMailer\PHPMailer {
    /**
     * The guard's refusal of $address as a failed connection ('' when allowed): PHPMailer reports
     * it as any SMTP server it could not reach, and puts back the error handler it set around the call.
     */
    if (!\function_exists(__NAMESPACE__ . '\sj_no_network_refusal')) {
        function sj_no_network_refusal(string $address): string
        {
            try {
                \App\Lib\Net\NoNetwork::check($address, "PHPMailer's SMTP client");
                return '';
            } catch (\App\Lib\Net\NetworkRefused $e) {
                return $e->getMessage();
            }
        }
    }
    if (!\function_exists(__NAMESPACE__ . '\stream_socket_client')) {
        /** @return resource|false */
        function stream_socket_client(string $address, &$errorCode = null, &$errorMessage = null, ?float $timeout = null, int $flags = \STREAM_CLIENT_CONNECT, $context = null)
        {
            if (($refused = sj_no_network_refusal($address)) !== '') { [$errorCode, $errorMessage] = [0, $refused]; return false; }
            return $context === null
                ? \stream_socket_client($address, $errorCode, $errorMessage, $timeout, $flags)
                : \stream_socket_client($address, $errorCode, $errorMessage, $timeout, $flags, $context);
        }
    }
    if (!\function_exists(__NAMESPACE__ . '\fsockopen')) {
        /** @return resource|false */
        function fsockopen(string $hostname, int $port = -1, &$errorCode = null, &$errorMessage = null, ?float $timeout = null)
        {
            if (($refused = sj_no_network_refusal(str_contains($hostname, '://') ? $hostname : 'tcp://' . $hostname . ':' . $port)) !== '') {
                [$errorCode, $errorMessage] = [0, $refused];
                return false;
            }
            return \fsockopen($hostname, $port, $errorCode, $errorMessage, $timeout);
        }
    }
}
