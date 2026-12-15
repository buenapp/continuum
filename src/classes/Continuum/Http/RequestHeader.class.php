<?php

namespace Continuum\Http;

/**
 * Request header lookup that works under every SAPI Continuum runs on.
 *
 * Apache mod_php does not populate `$_SERVER['HTTP_AUTHORIZATION']` unless
 * `CGIPassAuth` is enabled; the header is only reachable through
 * `getallheaders()` / `apache_request_headers()`. Reading the SAPI header
 * map first and falling back to `$_SERVER` keeps Bearer auth working
 * without a directive that is easy to forget on a new vhost.
 */
final class RequestHeader {

    /**
     * Read one request header by its canonical name (`X-Api-Key`).
     *
     * A header the SAPI reports with a non-string value resolves to null
     * without consulting `$_SERVER`, so a malformed value is never
     * silently replaced by a different one.
     *
     * @return string|null The header value, or null when the header is absent
     */
    public static function get(string $name): ?string {
        foreach (self::all() as $header => $value) {
            if (is_string($header) && strcasecmp($header, $name) === 0) {
                return is_string($value) ? $value : null;
            }
        }
        $server = $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? null;
        return is_string($server) ? $server : null;
    }

    /**
     * The SAPI header map, or an empty array when the running SAPI has no
     * header API (CLI, unit tests).
     *
     * @return array<string,mixed>
     */
    public static function all(): array {
        $headers = null;
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
        }
        if (!is_array($headers) && function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
        }
        return is_array($headers) ? $headers : [];
    }
}
