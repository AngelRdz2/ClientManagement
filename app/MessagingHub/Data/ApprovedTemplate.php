<?php

namespace App\MessagingHub\Data;

/** Plantilla aprobada en el proveedor: nombre en Meta o Content SID en Twilio, idioma y valores de {{1}}, {{2}}… */
final readonly class ApprovedTemplate
{
    /** @param list<string> $parameters */
    public function __construct(
        public string $name,
        public string $language,
        public array $parameters = [],
    ) {}
}
