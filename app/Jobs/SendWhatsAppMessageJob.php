<?php

namespace App\Jobs;

/**
 * @deprecated Se movió a App\MessagingHub\Outbound\SendWhatsAppMessageJob.
 * Esta clase solo existe para que los envíos que ya estaban en la cola antes del cambio se procesen
 * (la cola guarda el nombre de la clase). Eliminarla cuando ya no queden trabajos antiguos en la cola
 * (los reintentos duran como máximo 12 horas).
 */
class SendWhatsAppMessageJob extends \App\MessagingHub\Outbound\SendWhatsAppMessageJob {}
