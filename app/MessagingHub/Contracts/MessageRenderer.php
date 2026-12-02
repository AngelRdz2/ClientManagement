<?php

namespace App\MessagingHub\Contracts;

/**
 * Puerto: reemplaza las variables {{...}} de los textos del sistema (bienvenida, transferencia a asesor…)
 * con los datos de la empresa y, si se indica, del contacto.
 */
interface MessageRenderer
{
    public function render(string $text, ?int $contactId = null): string;
}
