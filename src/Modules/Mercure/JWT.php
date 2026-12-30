<?php

declare(strict_types=1);

namespace Atria\Modules\Mercure;

/** Creates and reads JSON Web Tokens signed with HS256, the only algorithm supported. */
final class JWT
{
    /**
     * Creates a signed token. The payload is readable by whoever has it: it is signed, not encrypted.
     *
     * A payload that cannot be converted to JSON becomes an empty one, without an error.
     *
     * @param array<string, mixed> $payload
     * @throws \InvalidArgumentException When the algorithm is not HS256.
     */
    public static function encode(array $payload, string $secret, string $algorithm = 'HS256'): string
    {
        $header = ['alg' => $algorithm, 'typ' => 'JWT'];
        $encodedHeader = json_encode($header);
        $encodedPayload = json_encode($payload);
        $segments = [
            self::base64UrlEncode($encodedHeader !== false ? $encodedHeader : '{}'),
            self::base64UrlEncode($encodedPayload !== false ? $encodedPayload : '{}'),
        ];
        $signingInput = implode('.', $segments);
        $signature = self::sign($signingInput, $secret, $algorithm);
        $segments[] = self::base64UrlEncode($signature);

        return implode('.', $segments);
    }

    /**
     * Checks the signature and returns the payload. The dates are not checked: a token whose `exp`
     * has passed is accepted, so the caller must check it.
     *
     * @param array<int, string> $allowedAlgorithms
     * @return array<string, mixed>
     * @throws \InvalidArgumentException When the token is malformed, its algorithm is not allowed or
     *                                   not supported, or the signature does not match.
     */
    public static function decode(string $jwt, string $secret, array $allowedAlgorithms = ['HS256']): array
    {
        $segments = explode('.', $jwt);
        if (count($segments) !== 3) {
            throw new \InvalidArgumentException('Invalid JWT format');
        }
        [$encodedHeader, $encodedPayload, $encodedSignature] = $segments;

        $decodedHeader = self::base64UrlDecode($encodedHeader);

        /** @var array<string, mixed>|null $header */
        $header = json_decode($decodedHeader, true);
        if (!is_array($header) || !isset($header['alg']) || !is_string($header['alg'])) {
            throw new \InvalidArgumentException('Invalid header');
        }
        if (!in_array($header['alg'], $allowedAlgorithms, true)) {
            throw new \InvalidArgumentException('Unsupported algorithm');
        }

        $decodedPayload = self::base64UrlDecode($encodedPayload);

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($decodedPayload, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Invalid payload');
        }

        $signature = self::base64UrlDecode($encodedSignature);
        if (!self::verify("{$encodedHeader}.{$encodedPayload}", $signature, $secret, $header['alg'])) {
            throw new \InvalidArgumentException('Invalid signature');
        }
        return $payload;
    }

    private static function sign(string $data, string $secret, string $algorithm): string
    {
        switch ($algorithm) {
            case 'HS256':
                return hash_hmac('sha256', $data, $secret, true);
            default:
                throw new \InvalidArgumentException('Unsupported algorithm');
        }
    }

    private static function verify(string $data, string $signature, string $secret, string $algorithm): bool
    {
        return hash_equals(self::sign($data, $secret, $algorithm), $signature);
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encodedHeader): string
    {
        $remainder = strlen($encodedHeader) % 4;

        if ($remainder > 0) {
            $encodedHeader .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($encodedHeader, '-_', '+/'));
    }
}
