<?php

namespace App\MessagingHub\Contracts;

use App\MessagingHub\Data\VerificationResult;
use App\Models\Conversation;

/**
 * Verificación de identidad de un rol del bot, en dos pasos: identificador (p. ej. DUI) y, si aplica, segundo factor.
 * El motor lleva el estado de la sesión, los intentos fallidos y el bloqueo; el verificador solo decide si los datos
 * son correctos. El id verificado lo guarda el motor y lo entrega al rol: el contacto nunca puede elegirlo.
 */
interface IdentityVerifier
{
    /** Mensaje que pide el identificador. */
    public function prompt(): string;

    /** El contacto envió su identificador. */
    public function begin(Conversation $conversation, string $input): VerificationResult;

    /** El contacto envió el segundo factor para el candidato encontrado en begin(). */
    public function confirm(Conversation $conversation, int $candidateId, string $input): VerificationResult;
}
