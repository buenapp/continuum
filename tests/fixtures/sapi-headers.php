<?php
/**
 * Global getallheaders() stub for the SAPI header lookup tests.
 *
 * Loaded only from separate-process tests: the stub stays defined for the
 * rest of that child process and disappears with it. The headers come from
 * $GLOBALS['continuum_test_sapi_headers'] so one fixture serves every case.
 */

if (!function_exists('getallheaders')) {
    function getallheaders(): array {
        $headers = $GLOBALS['continuum_test_sapi_headers'] ?? [];
        return is_array($headers) ? $headers : [];
    }
}
