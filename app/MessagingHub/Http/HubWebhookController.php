<?php

namespace App\MessagingHub\Http;

use App\MessagingHub\Hub\HubSignature;
use App\MessagingHub\Inbound\HubEventProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/hub/webhook — eventos del hub de mensajería, firmados con el secreto de la empresa en el hub
 * (X-Hub-Timestamp + X-Hub-Signature). Configura esta URL como webhook_url de la empresa en el hub.
 */
class HubWebhookController
{
    public function __invoke(Request $request, HubEventProcessor $processor): JsonResponse
    {
        if (! HubSignature::isValid($request)) {
            Log::warning('Webhook del hub rechazado: firma inválida', ['ip' => $request->ip(), 'event' => $request->header('X-Hub-Event')]);

            return response()->json(['message' => 'Firma inválida'], 403);
        }

        $processor->handle((string) $request->input('event'), (array) $request->input('data', []));

        return response()->json(['ok' => true]);
    }
}
