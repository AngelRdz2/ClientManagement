<?php

namespace App\Integrations\MessagingHub\Collections;

use App\Enums\SenderType;
use App\MessagingHub\Contracts\IdentityVerifier;
use App\MessagingHub\Data\VerificationResult;
use App\MessagingHub\Outbound\MessageSender;
use App\MessagingHub\WhatsApp\WhatsAppManager;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\CustomerArticle;
use App\Models\CustomerVerification;
use App\Services\Messaging\TemplateRenderer;
use App\Support\Dui;
use App\Support\Phone;
use Illuminate\Support\Facades\Hash;

/**
 * Verificación de identidad del CRM: DUI + un segundo factor configurable (chatbot.verification_method):
 *  - phone_match: el mensaje proviene del número registrado del cliente.
 *  - otp: código de 6 dígitos enviado al número registrado (nunca al número que está escribiendo).
 *  - contract_number: últimos 4 dígitos de uno de sus contratos.
 * Cada intento queda registrado en customer_verifications.
 */
class DuiIdentityVerifier implements IdentityVerifier
{
    public function __construct(
        private MessageSender $sender,
        private WhatsAppManager $whatsapp,
        private TemplateRenderer $renderer,
    ) {}

    public function prompt(): string
    {
        return (string) setting('chatbot.ask_dui_message');
    }

    public function begin(Conversation $conversation, string $input): VerificationResult
    {
        $dui = Dui::normalize($input);
        if ($dui === null) {
            return VerificationResult::invalid('El DUI debe tener 9 dígitos, por ejemplo: 01234567-8. Inténtalo de nuevo o escribe *menú* para cancelar.');
        }

        $customer = Dui::isValid($dui) ? Customer::active()->where('dui', $dui)->with('articles')->first() : null;
        if ($customer === null) {
            // Mensaje genérico: no se revela si el DUI existe o no.
            return VerificationResult::failed('No pudimos verificar tu identidad con los datos proporcionados. Revisa tu DUI e inténtalo de nuevo, o escribe *asesor*.');
        }

        return match ($this->method()) {
            'otp' => $this->sendOtp($conversation, $customer),
            'contract_number' => VerificationResult::challenge($customer->id, 'Gracias. Como segunda verificación, escribe los *últimos 4 dígitos* de cualquiera de tus números de contrato.'),
            default => $this->samePhone($customer, $conversation->phone)
                ? $this->success($conversation, $customer, 'phone_match')
                : $this->failure($conversation, $customer, 'phone_match', 'Por seguridad, solo podemos mostrar información financiera cuando escribes desde el número de teléfono registrado en tu cuenta. Si cambiaste de número, escribe *asesor* para actualizarlo.'),
        };
    }

    public function confirm(Conversation $conversation, int $candidateId, string $input): VerificationResult
    {
        $customer = Customer::with('articles')->find($candidateId);
        if (! $customer) {
            return VerificationResult::restart();
        }

        $method = $this->method();
        $digits = (string) preg_replace('/\D/', '', $input);
        $wrong = 'El dato de verificación no es correcto. Inténtalo nuevamente.';

        if ($method === 'otp') {
            return $this->checkOtp($conversation, $customer, $digits)
                ? VerificationResult::verified($customer->id, $this->label('otp'))
                : VerificationResult::failed($wrong, keepState: true);
        }

        $ok = strlen($digits) === 4 && $customer->articles->contains(fn (CustomerArticle $a) => str_ends_with(preg_replace('/\D/', '', $a->contract_number), $digits));

        return $ok
            ? $this->success($conversation, $customer, $method)
            : $this->failure($conversation, $customer, $method, $wrong, keepState: true);
    }

    private function method(): string
    {
        return (string) setting('chatbot.verification_method', 'phone_match');
    }

    private function sendOtp(Conversation $conversation, Customer $customer): VerificationResult
    {
        $code = (string) random_int(100000, 999999);
        CustomerVerification::create([
            'customer_id' => $customer->id,
            'conversation_id' => $conversation->id,
            'phone' => (string) $customer->whatsapp_number,
            'method' => 'otp',
            'code_hash' => Hash::make($code),
            'status' => 'pending',
            'expires_at' => now()->addMinutes(10),
        ]);

        // El código se envía SIEMPRE al número registrado del cliente (no al número que está escribiendo).
        $text = "Tu código de verificación de {$this->renderer->render('{{empresa}}')} es: *{$code}*. No lo compartas con nadie.";
        $message = $this->sender->create((string) $customer->whatsapp_number, $text, SenderType::System, [
            'customer_id' => $customer->id,
            'provider' => $conversation->is_simulated ? 'simulator' : $this->whatsapp->activeName(),
            'meta' => ['otp' => true, 'conversation_id' => $conversation->id],
        ]);
        $this->sender->deliver($message);

        return VerificationResult::challenge($customer->id, 'Para proteger tu información enviamos un código de 6 dígitos a tu número registrado terminado en '.substr((string) $customer->whatsapp_number, -4).'. Escríbelo aquí (válido por 10 minutos).');
    }

    private function checkOtp(Conversation $conversation, Customer $customer, string $digits): bool
    {
        $verification = CustomerVerification::where('conversation_id', $conversation->id)->where('customer_id', $customer->id)
            ->where('status', 'pending')->where('expires_at', '>', now())->latest('id')->first();
        if (! $verification) {
            return false;
        }

        $verification->increment('attempts');
        $ok = $digits !== '' && Hash::check($digits, (string) $verification->code_hash);
        if ($ok) {
            $verification->update(['status' => 'verified', 'verified_at' => now()]);
        } elseif ($verification->attempts >= (int) setting('chatbot.max_failed_attempts', 3)) {
            $verification->update(['status' => 'failed']);
        }

        return $ok;
    }

    private function success(Conversation $conversation, Customer $customer, string $method): VerificationResult
    {
        $this->record($conversation, $customer, $method, 'verified');

        return VerificationResult::verified($customer->id, $this->label($method));
    }

    private function failure(Conversation $conversation, Customer $customer, string $method, string $message, bool $keepState = false): VerificationResult
    {
        $this->record($conversation, $customer, $method, 'failed');

        return VerificationResult::failed($message, $keepState);
    }

    private function record(Conversation $conversation, Customer $customer, string $method, string $status): void
    {
        CustomerVerification::create([
            'customer_id' => $customer->id, 'conversation_id' => $conversation->id, 'phone' => $conversation->phone,
            'method' => $method, 'status' => $status, 'verified_at' => $status === 'verified' ? now() : null, 'attempts' => 1,
        ]);
    }

    private function label(string $method): string
    {
        return match ($method) {
            'otp' => 'código enviado al teléfono',
            'contract_number' => 'número de contrato',
            default => 'número registrado',
        };
    }

    private function samePhone(Customer $customer, string $phone): bool
    {
        $phone = Phone::normalize($phone);

        return $phone !== null && in_array($phone, array_filter([Phone::normalize($customer->phone_primary), Phone::normalize($customer->phone_secondary)]), true);
    }
}
