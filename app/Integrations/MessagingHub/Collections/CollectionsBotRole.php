<?php

namespace App\Integrations\MessagingHub\Collections;

use App\Enums\ArticleStatus;
use App\MessagingHub\Contracts\BotRole;
use App\MessagingHub\Contracts\IdentityVerifier;
use App\MessagingHub\Data\BotAnswer;
use App\Models\Customer;
use App\Models\CustomerArticle;
use Illuminate\Support\Collection;

/**
 * Rol "Cobranza" del bot: saldo, artículos, cuotas y próximas fechas de pago del cliente verificado.
 * Fase 2: cada consulta será una herramienta HTTP del CRM que el hub llama con el id verificado.
 */
class CollectionsBotRole implements BotRole
{
    public function __construct(private DuiIdentityVerifier $verifier) {}

    public function protectedIntents(): array
    {
        return ['balance', 'articles', 'installments', 'next_payment'];
    }

    public function identity(): IdentityVerifier
    {
        return $this->verifier;
    }

    public function answer(?string $intent, int $contactId, bool $justVerified = false): BotAnswer
    {
        $customer = Customer::with(['articles', 'delinquencyStatus'])->findOrFail($contactId);
        $open = $this->openArticles($customer);
        $intro = $justVerified ? "Gracias. Hemos encontrado tu información, {$this->firstName($customer)}. ✅\n\n" : '';

        if ($open->isEmpty()) {
            return new BotAnswer($intro.'Actualmente no tienes saldos pendientes con nosotros. ¡Gracias por estar al día! 🎉'."\n\nEscribe *menú* para ver más opciones.");
        }

        $body = match ($intent) {
            'articles' => $this->articlesText($open),
            'installments' => $this->installmentsText($open),
            'next_payment' => $this->nextPaymentText($open),
            default => $this->balanceText($open, $customer),
        };

        return new BotAnswer(
            $intro.$body."\n\n¿Deseas consultar el detalle de algún artículo? Escribe su número (1".($open->count() > 1 ? '–'.$open->count() : '').') o *menú* para más opciones.',
            $open->pluck('id')->all(),
        );
    }

    public function answerOption(int $contactId, int|string $optionId): ?string
    {
        $a = CustomerArticle::where('customer_id', $contactId)->find((int) $optionId);
        if (! $a) {
            return null;
        }

        return implode("\n", array_filter([
            "*{$a->description}*",
            "Código: {$a->article_code}",
            "Contrato: {$a->contract_number}",
            $a->acquired_at ? 'Fecha de adquisición: '.$a->acquired_at->format('d/m/Y') : null,
            'Precio: '.money($a->original_price).' · Prima: '.money($a->down_payment),
            "Cuotas: {$a->installments_paid} pagadas de {$a->installments_count} ({$a->installments_pending} pendientes)",
            'Valor de cuota: '.money($a->installment_amount),
            'Saldo pendiente: *'.money($a->balance).'*',
            'Próximo pago: '.($a->next_payment_date?->format('d/m/Y') ?? '—').($a->days_overdue > 0 ? " (vencido hace {$a->days_overdue} días)" : ''),
            "\n¿Necesitas algo más? Escribe *menú* o *asesor*.",
        ]));
    }

    private function balanceText(Collection $open, Customer $customer): string
    {
        $lines = ['Actualmente tienes '.$open->count().' '.($open->count() === 1 ? 'artículo' : 'artículos').' con saldo pendiente.'];
        foreach ($open->values() as $i => $a) {
            $lines[] = "\n*Artículo ".($i + 1).":*\n- {$a->description}\n- Saldo pendiente: ".money($a->balance)."\n- Cuotas pendientes: {$a->installments_pending}";
        }
        $lines[] = "\n*Saldo total pendiente: ".money($open->sum(fn ($a) => (float) $a->balance)).'*';
        if ($customer->days_overdue > 0) {
            $lines[] = "Tu cuenta presenta {$customer->days_overdue} días de atraso.";
        }

        return implode("\n", $lines);
    }

    private function articlesText(Collection $open): string
    {
        $lines = ['Estos son tus artículos con saldo:'];
        foreach ($open->values() as $i => $a) {
            $lines[] = "\n*".($i + 1).". {$a->description}*\n- Contrato: {$a->contract_number}".($a->acquired_at ? "\n- Adquirido: ".$a->acquired_at->format('d/m/Y') : '')."\n- Estado: {$a->status->label()}";
        }

        return implode("\n", $lines);
    }

    private function installmentsText(Collection $open): string
    {
        $lines = ['Detalle de tus cuotas:'];
        foreach ($open->values() as $i => $a) {
            $lines[] = "\n*".($i + 1).". {$a->description}*\n- Cuotas pagadas: {$a->installments_paid} de {$a->installments_count}\n- Cuotas pendientes: {$a->installments_pending}\n- Valor de cuota: ".money($a->installment_amount);
        }
        $lines[] = "\nTotal de cuotas pendientes: *".$open->sum('installments_pending').'*';

        return implode("\n", $lines);
    }

    private function nextPaymentText(Collection $open): string
    {
        $lines = ['Tus próximas fechas de pago:'];
        foreach ($open->values() as $i => $a) {
            $date = $a->next_payment_date?->format('d/m/Y') ?? 'por confirmar';
            $late = $a->days_overdue > 0 ? " ⚠️ (vencida hace {$a->days_overdue} días)" : '';
            $lines[] = "\n*".($i + 1).". {$a->description}*\n- Fecha: {$date}{$late}\n- Monto: ".money($a->installment_amount);
        }

        return implode("\n", $lines);
    }

    /** @return Collection<int, CustomerArticle> */
    private function openArticles(Customer $customer): Collection
    {
        return $customer->articles
            ->filter(fn (CustomerArticle $a) => (float) $a->balance > 0 && in_array($a->status, [ArticleStatus::Active, ArticleStatus::InCollection], true))
            ->sortBy(fn (CustomerArticle $a) => $a->next_payment_date?->timestamp ?? PHP_INT_MAX)
            ->values();
    }

    private function firstName(Customer $customer): string
    {
        return strtok($customer->full_name, ' ') ?: $customer->full_name;
    }
}
