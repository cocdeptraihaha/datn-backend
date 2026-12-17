<?php

namespace App\Services\Platform;

use App\Services\Platform\Contracts\SslProbe;

class SystemSslProbe implements SslProbe
{
    public function check(string $domain): array
    {
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $domain,
                'capture_peer_cert' => true,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $client = @stream_socket_client('ssl://'.$domain.':443', $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context);

        if ($client === false) {
            return ['valid' => false, 'error' => trim($errstr) !== '' ? $errstr : "Không kết nối TLS tới {$domain}."];
        }

        fclose($client);

        return ['valid' => true, 'error' => null];
    }
}
