<?php

declare(strict_types=1);

namespace MuLink\Crypto;

use MuLink\Support\Codec;
use MuLink\Support\ProtocolError;

/**
 * JWS in Kompaktform (RFC 7515) mit Ed25519 (RFC 8037). Andere Verfahren werden abgelehnt.
 */
final class Jws
{
    public const KEYS = 'mulink-keys+jws';
    public const PROFILE = 'mulink-profile+jws';
    public const ENTITY = 'mulink-entity+jws';
    public const MESSAGE = 'mulink-message+jws';
    public const RECEIPT = 'mulink-receipt+jws';
    public const STEP = 'mulink-step+jws';
    public const ENTRY = 'mulink-entry+jws';
    public const EVENT = 'mulink-event+jws';
    public const CREDENTIAL = 'mulink-credential+jws';
    public const STATUS = 'mulink-status+jws';

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $payload
     */
    private function __construct(
        public readonly string $compact,
        public readonly array $header,
        public readonly array $payload,
        private readonly string $signature,
        private readonly string $input,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @param string $secret 64 Byte langer geheimer Schlüssel
     */
    public static function sign(string $type, string $kid, array $payload, string $secret): string
    {
        $input = Codec::b64(Codec::json(['alg' => 'EdDSA', 'kid' => $kid, 'typ' => $type]))
            . '.' . Codec::b64(Codec::json($payload));

        return $input . '.' . Codec::b64(\sodium_crypto_sign_detached($input, $secret));
    }

    /** Liest ein JWS, ohne die Unterschrift zu prüfen. */
    public static function parse(mixed $compact, string $type): self
    {
        if (!\is_string($compact) || \substr_count($compact, '.') !== 2) {
            throw new ProtocolError('invalid_request', 'Erwartet wurde ein JWS in Kompaktform.');
        }
        [$head, $body, $signature] = \explode('.', $compact);
        $header = Codec::object(Codec::unb64($head));
        if (($header['alg'] ?? null) !== 'EdDSA') {
            throw new ProtocolError('invalid_signature', 'Nur das Verfahren EdDSA ist zugelassen.');
        }
        if (isset($header['crit']) || !\is_string($header['kid'] ?? null)) {
            throw new ProtocolError('invalid_signature', 'Der JWS-Kopf ist ungültig.');
        }
        if (($header['typ'] ?? null) !== $type) {
            throw new ProtocolError('invalid_request', "Erwartet wurde der JWS-Typ {$type}.");
        }

        return new self(
            $compact,
            $header,
            Codec::object(Codec::unb64($body)),
            Codec::unb64($signature),
            $head . '.' . $body
        );
    }

    /** Ein Feld des Inhalts so, wie es unterschrieben wurde: Leere Objekte bleiben Objekte, auch tief im Inneren. */
    public function original(string $field): mixed
    {
        return $this->contents()->{$field} ?? null;
    }

    /** Der ganze Inhalt so, wie er unterschrieben wurde */
    public function contents(): \stdClass
    {
        return \json_decode(Codec::unb64(\explode('.', $this->compact)[1]), false, 64, \JSON_BIGINT_AS_STRING);
    }

    public function isSignedBy(string $publicKey): bool
    {
        return \strlen($this->signature) === \SODIUM_CRYPTO_SIGN_BYTES
            && \strlen($publicKey) === \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && \sodium_crypto_sign_verify_detached($this->signature, $this->input, $publicKey);
    }

    public function digest(): string
    {
        return Codec::digest($this->compact);
    }

    /** Staat aus der Schlüsselkennung `mn_…#k1`. */
    public function signer(): string
    {
        return \explode('#', $this->header['kid'], 2)[0];
    }

    public function keyName(): string
    {
        return \explode('#', $this->header['kid'], 2)[1] ?? '';
    }
}
