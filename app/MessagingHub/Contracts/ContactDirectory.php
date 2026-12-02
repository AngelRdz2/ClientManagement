<?php

namespace App\MessagingHub\Contracts;

/**
 * Puerto: el sistema de negocio identifica a quién pertenece un número de WhatsApp.
 * Solo sirve para mostrar el contacto al asesor; NUNCA autoriza a revelar información sensible.
 * Fase 2: el sistema de negocio vinculará contactos por la API (PUT /v1/contacts/{phone}).
 */
interface ContactDirectory
{
    /** Id del contacto en el sistema de negocio, o null si el número no está registrado. */
    public function findByPhone(string $phone): ?int;
}
