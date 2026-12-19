<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

/**
 * What a redirect hop keeps once the chain left the origin of the first request. curl, when it
 * follows a redirect itself, stops sending credentials to another scheme, host or port unless
 * CURLOPT_UNRESTRICTED_AUTH is set; hops followed by hand (a crawl with a URL guard) apply the
 * same rule to the options they set again on each hop, `curlOptions` included.
 */
final class CrossOrigin
{
    /** Options that carry credentials for the request's server (not the proxy's). */
    private const array CREDENTIAL_OPTIONS = [CURLOPT_USERPWD, CURLOPT_USERNAME, CURLOPT_PASSWORD, CURLOPT_XOAUTH2_BEARER, CURLOPT_COOKIE];

    /** Header names whose values are credentials for the request's server. */
    private const array CREDENTIAL_HEADERS = ['authorization', 'cookie', 'proxy-authorization'];

    /**
     * $options without the request's credentials, for a hop in another origin (pure;
     * unit-tested). With CURLOPT_UNRESTRICTED_AUTH set, nothing changes, as in curl.
     *
     * @param array<int, mixed> $options
     * @return array<int, mixed>
     */
    public static function withoutCredentials(array $options): array
    {
        if (($options[CURLOPT_UNRESTRICTED_AUTH] ?? false) === true || ($options[CURLOPT_UNRESTRICTED_AUTH] ?? 0) === 1) {
            return $options;
        }
        foreach (self::CREDENTIAL_OPTIONS as $option) {
            unset($options[$option]);
        }
        if (is_array($options[CURLOPT_HTTPHEADER] ?? null)) {
            $options[CURLOPT_HTTPHEADER] = array_values(array_filter(
                $options[CURLOPT_HTTPHEADER],
                static fn (mixed $line): bool => !is_string($line) || !in_array(strtolower(trim(explode(':', $line, 2)[0])), self::CREDENTIAL_HEADERS, true),
            ));
        }
        return $options;
    }
}
