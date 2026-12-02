<?php

namespace App\MessagingHub\Contracts;

use App\MessagingHub\Data\BotAnswer;

/**
 * Rol del bot: define qué consultas requieren identidad verificada, cómo se verifica y qué responde.
 * El motor (ChatbotEngine) es el mismo para todos los roles; cada sistema de negocio aporta el suyo
 * (cobranza, automotriz…). Fase 2: las respuestas serán "herramientas" HTTP que expone cada sistema.
 */
interface BotRole
{
    /** @return list<string> intenciones que solo se responden después de verificar la identidad */
    public function protectedIntents(): array;

    public function identity(): IdentityVerifier;

    /**
     * Responde una intención protegida para el contacto ya verificado.
     * $justVerified es true en la primera respuesta después de verificar (permite saludar por su nombre).
     * Si la intención no se reconoce, el rol responde con su consulta principal.
     */
    public function answer(?string $intent, int $contactId, bool $justVerified = false): BotAnswer;

    /** Respuesta cuando el contacto elige una de las opciones numeradas de la respuesta anterior; null si ya no existe. */
    public function answerOption(int $contactId, int|string $optionId): ?string;
}
