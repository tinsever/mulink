<?php

declare(strict_types=1);

namespace MuLink\Support;

/**
 * Fehler mit einem Kürzel aus der Spezifikation. Die Meldung ist für Menschen und darf angezeigt werden.
 */
final class ProtocolError extends \RuntimeException
{
    /** HTTP-Status zu den Kürzeln der Spezifikation. */
    public const STATUS = [
        'invalid_request' => 400,
        'invalid_signature' => 401,
        'unknown_key' => 401,
        'not_connected' => 403,
        'blocked' => 403,
        'not_allowed' => 403,
        'unknown_recipient' => 404,
        'not_found' => 404,
        'conflict' => 409,
        'gap' => 409,
        'invalid_transition' => 409,
        'withdrawn' => 409,
        'expired' => 410,
        'too_large' => 413,
        'invalid_data' => 422,
        'unsupported' => 422,
        'rejected_by_policy' => 422,
        'insufficient_funds' => 422,
        'insufficient_stock' => 422,
        'limit_exceeded' => 422,
        'rate_limited' => 429,
        'internal' => 500,
        'unavailable' => 503,
    ];

    /** Diese Fehler vergehen von allein. Der Absender versucht es später erneut. */
    private const TEMPORARY = ['rate_limited', 'internal', 'unavailable', 'gap'];

    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** Eine Beanstandung für Menschen, wie sie ein Programm bekommt. */
    public static function fromUser(UserError $e): self
    {
        return new self($e->errorCode ?? [403 => 'not_allowed', 404 => 'not_found', 409 => 'conflict'][$e->status] ?? 'invalid_data', $e->getMessage(), $e->field === null ? [] : ['field' => $e->field]);
    }

    public function status(): int
    {
        return self::STATUS[$this->errorCode] ?? 422;
    }

    public function isTemporary(): bool
    {
        return self::isTemporaryCode($this->errorCode);
    }

    public static function isKnown(mixed $code): bool
    {
        return \is_string($code) && isset(self::STATUS[$code]);
    }

    public static function isTemporaryCode(string $code): bool
    {
        return \in_array($code, self::TEMPORARY, true);
    }

    /**
     * Fassung für Fremde, die diesen Server zum Abruf einer Adresse gebracht haben. Kürzel und Wortlaut sind immer
     * gleich, sonst verriete die Antwort, was unter der Adresse zu finden ist.
     */
    public function forStrangers(): self
    {
        return \in_array($this->errorCode, ['conflict', 'invalid_signature', 'unknown_key', 'rate_limited'], true)
            ? $this
            : new self('unavailable', 'Unter der angegebenen Adresse antwortet gerade kein µLink-Staat.');
    }

    /** Meldung mit dem technischen Grund. Nur für Betreiber, denn er kann etwas über das eigene Netz verraten. */
    public function detail(): string
    {
        return $this->getPrevious() === null ? $this->getMessage() : $this->getMessage() . ' (' . $this->getPrevious()->getMessage() . ')';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $error = [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'temporary' => $this->isTemporary(),
        ];
        if ($this->details !== []) {
            $error['details'] = $this->details;
        }

        return $error;
    }
}
