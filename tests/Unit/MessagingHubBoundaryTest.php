<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * El módulo App\MessagingHub será una API independiente (fase 2): no puede depender de los datos del CRM.
 * Lo que necesita de ellos lo pide por App\MessagingHub\Contracts; lo que pasa lo avisa con App\MessagingHub\Events.
 */
class MessagingHubBoundaryTest extends TestCase
{
    /** Clases del resto de la aplicación que el módulo puede usar (infraestructura compartida y sus propias tablas). */
    private const ALLOWED = [
        // Tablas de mensajería (pasarán al hub)
        'App\\Models\\Conversation',
        'App\\Models\\ConversationMessage',
        'App\\Models\\ConversationAssignment',
        'App\\Models\\Message',
        'App\\Models\\ChatbotSession',
        'App\\Models\\ChatbotFlow',
        'App\\Enums\\ChatbotState',
        'App\\Enums\\ConversationStatus',
        'App\\Enums\\MessageDirection',
        'App\\Enums\\MessageStatus',
        'App\\Enums\\SenderType',
        // Plataforma: usuarios/asesores, notificaciones, configuración y bitácora
        'App\\Models\\User',
        'App\\Notifications\\SystemNotification',
        'App\\Services\\ActivityLogger',
        'App\\Services\\NotificationService',
        'App\\Services\\Settings',
        'App\\Support\\Phone',
    ];

    public function test_module_only_uses_its_own_classes_and_shared_infrastructure(): void
    {
        $violations = [];

        foreach ($this->moduleFiles() as $relative => $code) {
            preg_match_all('/\bApp\\\\[A-Za-z0-9_\\\\]+/', $code, $matches);
            foreach (array_unique($matches[0]) as $class) {
                $class = rtrim($class, '\\');
                if (str_starts_with($class, 'App\\MessagingHub') || in_array($class, self::ALLOWED, true)) {
                    continue;
                }
                $violations[] = "{$relative}: {$class}";
            }
        }

        $this->assertSame([], $violations, "El módulo de mensajería usa clases del CRM. Pídelas por una interfaz de App\\MessagingHub\\Contracts:\n".implode("\n", $violations));
    }

    public function test_module_does_not_reach_crm_data_through_model_relations(): void
    {
        $violations = [];

        foreach ($this->moduleFiles() as $relative => $code) {
            // ->customer, ->campaign, ->template o with('customer'…) (relaciones hacia tablas del CRM).
            // ->customer_id sí está permitido: es solo la referencia al contacto.
            if (preg_match_all('/->(customer|campaign|template)\b(?!_)|(with|load|loadMissing|has|whereHas)\([^)]*[\'"](customer|campaign|template)\b/', $code, $matches)) {
                $violations[] = "{$relative}: ".implode(', ', array_unique($matches[0]));
            }
        }

        $this->assertSame([], $violations, "El módulo carga datos del CRM por relaciones de Eloquent:\n".implode("\n", $violations));
    }

    /** @return array<string, string> ruta relativa => código */
    private function moduleFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/MessagingHub', RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }

        $this->assertNotEmpty($files, 'No se encontró el módulo app/MessagingHub');

        return $files;
    }
}
