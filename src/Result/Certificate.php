<?php

declare(strict_types=1);

namespace Pam\Crawl\Result;

/** TLS leaf certificate of the connection (crawl4ai SSLCertificate). */
final readonly class Certificate implements \JsonSerializable
{
    /**
     * @param array<string, string> $subject
     * @param array<string, string> $issuer
     * @param list<string> $altNames
     */
    public function __construct(
        public array $subject,
        public array $issuer,
        public string $serial,
        public string $validFrom,
        public string $validTo,
        public string $fingerprint,
        public string $signatureAlgorithm,
        public array $altNames,
        public string $pem,
    ) {
    }

    public static function fromPem(string $pem): ?self
    {
        $info = @openssl_x509_parse($pem);
        if (!is_array($info)) {
            return null;
        }
        $san = [];
        foreach (explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')) as $entry) {
            $entry = trim($entry);
            if (str_starts_with($entry, 'DNS:')) {
                $san[] = substr($entry, 4);
            }
        }
        $str = static fn (mixed $v): string => is_scalar($v) || $v instanceof \Stringable ? (string) $v : '';
        $flat = static fn (mixed $a): array => array_map(static fn ($v) => is_array($v) ? implode(', ', array_map($str, $v)) : $str($v), is_array($a) ? $a : []);
        return new self(
            subject: $flat($info['subject'] ?? []),
            issuer: $flat($info['issuer'] ?? []),
            serial: (string) ($info['serialNumberHex'] ?? $info['serialNumber'] ?? ''),
            validFrom: gmdate('c', (int) ($info['validFrom_time_t'] ?? 0)),
            validTo: gmdate('c', (int) ($info['validTo_time_t'] ?? 0)),
            fingerprint: (string) (openssl_x509_fingerprint($pem, 'sha256') ?: ''),
            signatureAlgorithm: (string) ($info['signatureTypeSN'] ?? ''),
            altNames: $san,
            pem: $pem,
        );
    }

    public function daysLeft(): int
    {
        return (int) floor((strtotime($this->validTo) - time()) / 86400);
    }

    public function toDer(): string
    {
        return (string) base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $this->pem) ?? '');
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
