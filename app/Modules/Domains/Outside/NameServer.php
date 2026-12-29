<?php

namespace App\Modules\Domains\Outside;

use App\Modules\Domains\LookupFailed;

/**
 * Asks one name server directly where a name points. The system's own lookup
 * may give an old answer from a cache, and cannot be told not to.
 *
 * RFC 1035, UDP, one question for a CNAME. A server further up answers with the
 * names of the servers that know.
 */
final class NameServer
{
    private const NS = 2;

    private const CNAME = 5;

    private const NO_SUCH_NAME = 3;

    /** @throws LookupFailed */
    public static function cname(string $ip, string $host, int $port = 53, float $wait = 2): Reply
    {
        $id = random_bytes(2);
        $question = self::pack($host).pack('nn', self::CNAME, 1);
        $socket = @stream_socket_client("udp://$ip:$port", $code, $why, $wait);

        if ($socket === false) {
            throw new LookupFailed("$ip: $why");
        }

        try {
            // No flags: we do not want it to go and ask somebody else.
            fwrite($socket, $id.pack('n5', 0, 1, 0, 0, 0).$question);
            $end = microtime(true) + $wait;

            do {
                $left = max(0, (int) (($end - microtime(true)) * 1e6));
                $ready = [$socket];
                $none = null;
                $answer = @stream_select($ready, $none, $none, 0, $left) === 1 ? (string) fread($socket, 4096) : '';
                // A late or false packet is not our answer. Keep listening.
                $ours = str_starts_with($answer, $id) && strcasecmp(substr($answer, 12, strlen($question)), $question) === 0;
            } while (! $ours && $left > 0);
        } finally {
            fclose($socket);
        }

        return $ours ? self::read($answer, 12 + strlen($question), $host, $ip) : throw new LookupFailed("$ip did not answer");
    }

    private static function read(string $packet, int $at, string $host, string $ip): Reply
    {
        ['flags' => $flags, 'answers' => $answers, 'others' => $others] = self::numbers('nflags/nquestions/nanswers/nothers', $packet, 2);
        $result = $flags & 0xF;

        // Not in charge (0x0400 is missing) and no answer: it may name the servers that are.
        if (($flags & 0x8400) === 0x8000 && $result === 0 && $answers === 0) {
            return self::sentOn($packet, $at, $others) ?? throw new LookupFailed("$ip knows nothing about $host");
        }

        // It must be an answer (0x8000), from the server in charge (0x0400), and whole (0x0200).
        if (($flags & 0x8600) !== 0x8400 || ! in_array($result, [0, self::NO_SUCH_NAME], true)) {
            throw new LookupFailed("$ip is not in charge of $host");
        }

        for ($i = 0; $i < $answers; $i++) {
            [$owner, $type, $data] = self::record($packet, $at);

            if ($type === self::CNAME && $owner === strtolower($host)) {
                return new Reply(self::name($packet, $data));
            }
        }

        return new Reply(null);
    }

    private static function sentOn(string $packet, int $at, int $records): ?Reply
    {
        $zone = null;
        $servers = [];

        for ($i = 0; $i < $records; $i++) {
            [$owner, $type, $data] = self::record($packet, $at);

            if ($type === self::NS && $owner === ($zone ??= $owner)) {
                $servers[] = self::name($packet, $data);
            }
        }

        return $zone === null || $zone === '' ? null : new Reply(null, $zone, $servers);
    }

    /** @return array{string, int, int} whose record, its type, and where its data starts */
    private static function record(string $packet, int &$at): array
    {
        $owner = self::name($packet, $at);
        ['type' => $type, 'length' => $length] = self::numbers('ntype/nclass/Nttl/nlength', $packet, $at);
        $data = $at + 10;
        $at = $data + $length;

        return [$owner, $type, $data];
    }

    /** @return array<string, int> */
    private static function numbers(string $format, string $packet, int $at): array
    {
        // unpack() stops the program, not only warns, when it starts behind the end.
        $numbers = $at > strlen($packet) ? false : @unpack($format, $packet, $at);

        return $numbers === false ? throw new LookupFailed('The answer was cut off') : $numbers;
    }

    private static function pack(string $host): string
    {
        return implode('', array_map(fn (string $part) => pack('C', strlen($part)).$part, explode('.', $host)))."\0";
    }

    /** Reads a name and moves on behind it. A name may end with a jump back to an earlier one. */
    private static function name(string $packet, int &$at): string
    {
        $parts = [];
        $next = null;

        // A real name has at most 127 parts, so a loop made on purpose ends here.
        for ($i = 0, $here = $at; $i < 128; $i++) {
            $length = self::numbers('Clength', $packet, $here)['length'];

            if ($length === 0) {
                $at = $next ?? $here + 1;

                return strtolower(implode('.', $parts));
            }
            if ($length >= 0xC0) {
                $next ??= $here + 2;
                $here = self::numbers('njump', $packet, $here)['jump'] & 0x3FFF;

                continue;
            }
            $parts[] = substr($packet, $here + 1, $length);
            $here += $length + 1;
        }

        throw new LookupFailed('The answer goes round in a circle');
    }
}
