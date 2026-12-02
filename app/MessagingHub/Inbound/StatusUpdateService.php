<?php

namespace App\MessagingHub\Inbound;

use App\Enums\MessageStatus;
use App\MessagingHub\Events\MessageStatusChanged;
use App\MessagingHub\WhatsApp\Data\StatusUpdate;
use App\Models\Message;

/**
 * Aplica los estados de entrega y lectura informados por el proveedor (webhooks de estado).
 * Los estados solo avanzan (enviado → entregado → leído); un fallo se registra con su error.
 */
class StatusUpdateService
{
    private const ORDER = ['pending' => 0, 'queued' => 1, 'sent' => 2, 'delivered' => 3, 'read' => 4];

    public function apply(StatusUpdate $update): ?Message
    {
        $message = Message::where('provider_message_id', $update->providerMessageId)->first();
        if (! $message) {
            return null;
        }

        $at = $update->occurredAt ?? now();

        if ($update->status === MessageStatus::Failed) {
            $message->forceFill([
                'status' => MessageStatus::Failed,
                'failed_at' => $at,
                'error_code' => $update->errorCode,
                'error_message' => $update->errorMessage ? mb_substr($update->errorMessage, 0, 490) : 'Entrega fallida reportada por el proveedor',
            ])->save();
        } else {
            $current = self::ORDER[$message->status->value] ?? 0;
            $new = self::ORDER[$update->status->value] ?? 0;
            if ($new <= $current) {
                return $message;
            }
            $message->forceFill(array_filter([
                'status' => $update->status,
                'sent_at' => $message->sent_at ?? $at,
                'delivered_at' => in_array($update->status, [MessageStatus::Delivered, MessageStatus::Read], true) ? ($message->delivered_at ?? $at) : null,
                'read_at' => $update->status === MessageStatus::Read ? $at : null,
            ]))->save();
        }

        MessageStatusChanged::dispatch($message);

        return $message;
    }
}
