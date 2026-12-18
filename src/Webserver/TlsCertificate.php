<?php

namespace Mmoollllee\LaravelDeployer\Webserver;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Reads the certificate a host presents on a TLS port. Its own class so the
 * webserver check can be tested without a network: the tests bind a stand-in.
 */
class TlsCertificate
{
    /**
     * When the certificate the host presents stops being valid.
     *
     * The chain and the host name are verified on the way, so an expired,
     * self-signed or wrong-name certificate fails here instead of reporting a date.
     *
     * @throws RuntimeException when the handshake fails or the certificate cannot be read
     */
    public function validUntil(string $host, int $port = 443, int $timeout = 10): CarbonImmutable
    {
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);

        // The warning PHP raises on a failed handshake carries the reason; the
        // error string alone is only "Unable to connect".
        $reason = '';
        set_error_handler(function (int $severity, string $message) use (&$reason): bool {
            $reason = $message;

            return true;
        });

        try {
            $socket = stream_socket_client("ssl://{$host}:{$port}", $code, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
        }

        if ($socket === false) {
            throw new RuntimeException(trim(preg_replace('/^stream_socket_client\(\): /', '', $reason) ?: $error) ?: 'handshake failed');
        }

        $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);

        $validTo = $certificate ? (openssl_x509_parse($certificate)['validTo_time_t'] ?? null) : null;

        if ($validTo === null) {
            throw new RuntimeException('the host presented no readable certificate');
        }

        return CarbonImmutable::createFromTimestamp($validTo);
    }
}
