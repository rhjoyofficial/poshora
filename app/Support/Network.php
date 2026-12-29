<?php

namespace App\Support;

final class Network
{
    /**
     * The address to count by. One home or phone gets a whole IPv6 block (/64),
     * so single IPv6 addresses would make every limit useless.
     */
    public static function of(string $ip): string
    {
        $bytes = @inet_pton($ip);

        if ($bytes === false || strlen($bytes) !== 16) {
            return $ip;
        }

        // An IPv4 address in IPv6 dress.
        if (str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($bytes, 12));
        }

        return inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
