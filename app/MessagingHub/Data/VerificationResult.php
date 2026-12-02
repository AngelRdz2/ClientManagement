<?php

namespace App\MessagingHub\Data;

final readonly class VerificationResult
{
    private function __construct(
        public VerificationOutcome $outcome,
        public ?string $message = null,
        public ?int $contactId = null,
        public ?string $methodLabel = null,
        public bool $keepState = false,
    ) {}

    public static function invalid(string $message): self
    {
        return new self(VerificationOutcome::Invalid, $message);
    }

    /** @param int $candidateId contacto encontrado con el identificador, pendiente del segundo factor */
    public static function challenge(int $candidateId, string $message): self
    {
        return new self(VerificationOutcome::Challenge, $message, $candidateId);
    }

    /** @param string $methodLabel cómo se verificó, para el historial de la conversación (p. ej. "número registrado") */
    public static function verified(int $contactId, string $methodLabel): self
    {
        return new self(VerificationOutcome::Verified, contactId: $contactId, methodLabel: $methodLabel);
    }

    /**
     * @param  string|null  $message  null = mensaje genérico del motor. No debe revelar si el identificador existe.
     * @param  bool  $keepState  true = se queda esperando el mismo dato; false = vuelve a pedir el identificador
     */
    public static function failed(?string $message = null, bool $keepState = false): self
    {
        return new self(VerificationOutcome::Failed, $message, keepState: $keepState);
    }

    public static function restart(): self
    {
        return new self(VerificationOutcome::Restart);
    }
}
