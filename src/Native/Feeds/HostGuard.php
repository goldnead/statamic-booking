<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use RuntimeException;

/**
 * Die Zielpruefung gegen SSRF fuer jede Adresse, die der Gastgeber eintraegt und die der Server abruft
 * (Kalender-Abo, CalDAV-Server). Nur https, kein Benutzer in der URL, keine Zahlen-Hosts, jede aufgeloeste
 * Adresse muss oeffentlich sein (ausser `native.feeds.allow_private_hosts`, z. B. Nextcloud im LAN), und die
 * gepruefte Adresse wird per CURLOPT_RESOLVE festgenagelt, damit zwischen Pruefung und Abruf nichts mehr
 * umgebogen werden kann (DNS-Rebinding). Der Aufloeser ist ueber {@see HostResolver} austauschbar.
 */
class HostGuard
{
    public function __construct(private readonly HostResolver $hosts) {}

    /**
     * @return list<string> Die Eintraege fuer CURLOPT_RESOLVE (leer bei einer IP-Adresse).
     *
     * @throws RuntimeException Mit einer festen, geheimnisfreien Meldung in $error.
     */
    public function pin(string $url, string &$error): array
    {
        $error = 'Invalid HTTP(S) calendar address.';
        if (! preg_match('~^https://~i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_USER) !== null || str_contains($url, '\\')) {
            throw new RuntimeException;
        }

        $error = 'Calendar host is not allowed.';
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $literal = trim($host, '[]');
        $isIp = filter_var($literal, FILTER_VALIDATE_IP) !== false;
        // Reject noncanonical forms that curl would interpret as IP literals.
        if (! $isIp && preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*\.?$/i', $host)) {
            throw new RuntimeException;
        }

        $addresses = $isIp ? [$literal] : $this->hosts->resolve($host);
        if ($addresses === []) {
            $error = 'Calendar host could not be resolved.';
            throw new RuntimeException;
        }

        $allowPrivate = (bool) config('statamic-booking.native.feeds.allow_private_hosts');
        $flags = $allowPrivate ? 0 : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE;
        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, $flags) || (! $allowPrivate && $this->isNat64($address))) {
                throw new RuntimeException;
            }
        }

        $error = 'Calendar request failed.';
        if (! defined('CURLOPT_RESOLVE')) {
            throw new RuntimeException;
        }

        if ($isIp) {
            return [];
        }

        $port = parse_url($url, PHP_URL_PORT) ?? 443;
        $ip = $addresses[0];
        $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;

        return ["$host:$port:$address"];
    }

    /**
     * NAT64 gateways forward 64:ff9b::/96 (RFC 6052) and 64:ff9b:1::/48 (RFC 8215) to the IPv4 address
     * embedded in the low bits, which may be private, and PHP's range flags do not cover all of it.
     */
    private function isNat64(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return false;
        }

        return str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\x00", 8))
            || str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01");
    }
}
