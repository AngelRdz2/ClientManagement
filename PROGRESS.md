# PROGRESS — CobraCRM

Registro de fases del proyecto.

## Fase 1: Fundación — ✅ Completada

- [x] Verificación del entorno: PHP 8.4.15, Composer 2.9.5, Herd 1.24, MySQL 8.0.44, Node 25.
- [x] Proyecto creado con **Laravel 13.40** (Laravel 14 no está publicado; decisión confirmada por el usuario).
- [x] Dominio Herd `http://client-management.test`; base MySQL `client_management`; `.env` (es, America/El_Salvador).
- [x] Paquetes: Livewire 4.4, Laravel Excel 4.0, Spatie Permission 8.3, Blade Lucide Icons 2.0, Tailwind 4, SweetAlert2, Chart.js.
- [x] Esquema completo de BD (sección 18) con índices y llaves foráneas; modelos, enums y relaciones.
- [x] Layout SaaS (sidebar colapsable/responsive, buscador global, notificaciones, perfil), login y dashboard.
- [x] Seeders: roles/permisos, usuarios, plantillas, estados de mora, flujos del chatbot, 150 clientes demo.

## Fase 2: Clientes — ✅ Completada

- [x] CRUD de clientes con validación de DUI (dígito verificador) y teléfono; desactivación/reactivación.
- [x] Ficha del cliente: resumen financiero, artículos, pagos, historial de mora, mensajes y conversaciones.
- [x] Gestión de artículos (1:N) y registro de pagos (saldo, cuotas y próxima fecha se actualizan).
- [x] Estados de mora administrables (sin estados en código) con banderas y plantilla asociada.
- [x] Actualización manual (individual y masiva) y recálculo automático (job + comando programado).
- [x] Historial de estados inmutable.
- [x] Importación Excel/CSV: plantilla, previsualización, validación por fila, duplicados, reporte de errores, cola.
- [x] Grupos de clientes.

## Fase 3: Mensajería — ✅ Completada

- [x] Plantillas con variables dinámicas (cliente, cuenta, artículo, empresa) y previsualización con cliente real.
- [x] Campañas de cobranza con plantilla por estado de mora; campañas promocionales en módulo separado con consentimiento.
- [x] Segmentación (individuales, grupos, estados, solventes, saldo, días, fecha de registro) y previsualización.
- [x] Envíos en colas con límite de tasa, reintentos, idempotencia y anti-duplicados; programación de campañas.
- [x] Proveedor simulado; historial de mensajes con reintento de fallidos.

## Fase 4: Chatbot — ✅ Completada

- [x] Bandeja de conversaciones de 3 columnas con filtros, asignación, notas internas, devolver al bot y cerrar.
- [x] Chatbot por reglas (intenciones administrables): saldo, artículos, cuotas, fecha de pago, información, asesor.
- [x] Verificación de identidad: DUI + segundo factor configurable (número registrado / OTP / contrato), bloqueo por intentos.
- [x] Transferencia a asesor con notificaciones y alerta en dashboard; registro del asesor que atendió.
- [x] Simulador de WhatsApp; baja por palabra clave.

## Fase 5: Reportes e integraciones — ✅ Completada

- [x] 10 reportes con filtros de fecha y exportación a Excel.
- [x] Webhooks Meta (verificación + firma HMAC) y Twilio (firma), mensajes entrantes y estados de entrega.
- [x] Proveedores WhatsApp Cloud API y Twilio (envío de texto y plantillas aprobadas, ventana de 24 h).
- [x] Configuración general (empresa, WhatsApp, credenciales cifradas, horario, notificaciones, comunicación, cobranza).
- [x] Usuarios, roles y matriz de permisos editable.

## API de mensajería y bot separada

Objetivo: una API propia (Laravel) para enviar/recibir mensajes y con el bot asignable por roles, que usen este CRM
y otros sistemas (p. ej. una empresa automotriz). Ver CONTEXT.md §5.1.

### Fase 1: separar la mensajería dentro del CRM — ✅ Completada

- [x] Módulo `app/MessagingHub` (WhatsApp, envío, recepción, conversaciones, motor del bot) sin dependencias del CRM.
- [x] Puertos (`Contracts`) y eventos (`Events`); el CRM los implementa en `app/Integrations/MessagingHub`.
- [x] Chatbot dividido en motor genérico + rol "Cobranza" (`CollectionsBotRole` + `DuiIdentityVerifier`).
- [x] Mensaje directo desde la ficha del cliente movido al CRM (`DirectMessageService`).
- [x] Ventana horaria de cobranza separada del horario de atención (`CollectionWindow`).
- [x] Prueba de arquitectura que impide que el módulo use clases del CRM; prueba de un segundo rol del bot.
- [x] Corrección: reintentar envíos fallidos de una campaña podía dejarla "en proceso" si un envío terminaba antes
      de que se marcaran los destinatarios (ahora se marcan primero y luego se encolan).
- [x] `App\Jobs\SendWhatsAppMessageJob` queda como alias temporal para trabajos viejos en la cola; borrarlo cuando la
      cola del servidor no tenga trabajos anteriores al cambio.

- [x] Corrección: un mensaje aceptado por Twilio (estado "en cola") ya no se reprograma durante 12 h ni termina
      marcado como fallido; en campañas cuenta como enviado.

### Fase 2: proyecto Laravel separado (API) — ✅ primera versión

Proyecto `C:\Users\MiguelAmaya\PhpstormProjects\messaging-hub` (Laravel 13). Ver su README.

- [x] Empresas (llave de API), canales (números con credenciales cifradas por canal) y roles del bot asignables por canal.
- [x] API v1: enviar mensajes (individual y lote), estado, conversaciones, respuesta de asesor, notas, transferencia,
      devolver al bot, cerrar, contactos y bajas.
- [x] Webhooks de Meta/Twilio por canal y webhooks firmados hacia cada sistema (mensaje recibido, estado, baja, asesor).
- [x] Bot con el mismo motor de la fase 1; el rol "remote" consulta las herramientas HTTP del sistema.
      Plantillas de rol: base, cobranza, automotriz.
- [x] 14 pruebas (106 aserciones).

### Fase 3: conectar este CRM al hub — ✅ Completada (con pruebas simuladas; falta prueba real entre ambos proyectos)

- [x] Proveedor "Hub de mensajería" (`HubProvider`) en Configuración › WhatsApp: los envíos (campañas, mensajes
      directos, asesores, OTP) salen por `POST /api/v1/messages` del hub con clave de idempotencia `crm-{id}`.
- [x] Herramientas del rol "Cobranza" para el bot del hub: `POST /api/hub/tools/{identity/begin|identity/confirm|answer|option}`
      (`HubToolsController`, reutiliza `CollectionsBotRole` y `DuiIdentityVerifier`).
- [x] Eventos del hub en `POST /api/hub/webhook` (`HubEventProcessor`): copia local de mensajes y conversaciones,
      estados de campañas, bajas y solicitudes de asesor. El bot local no responde las conversaciones del hub.
- [x] La bandeja avisa al hub cuando un asesor toma, devuelve al bot o cierra (`UpstreamConversations` → `HubConversations`).
- [x] 6 pruebas de integración (`HubIntegrationTest`).

Decisión: el CRM **conserva** el módulo `app/MessagingHub` como copia local (bandeja, ficha del cliente, campañas y
reportes leen las tablas locales). Con el proveedor "hub", sus proveedores de WhatsApp y su bot no se usan
(el bot local sigue sirviendo para el Simulador).

## Mejoras posteriores

- [x] **Rendimiento:** diagnóstico con perfilado dentro de Herd (arranque 10–15 ms, SQL 25–55 ms, renderizado
      300–500 ms). Causa: componentes de iconos (`x-dynamic-component` / Blade Icons, ~1 ms por ícono).
      Solución: componente `<x-icon>` con SVG precompilados. Resultado: páginas de 300–450 ms → 100–200 ms.
- [x] **Mensaje individual desde la ficha del cliente** (no masivo), con plantillas, vista previa, asignación de la
      conversación, anti-doble envío y reglas de consentimiento / ventana de 24 h. 6 pruebas nuevas.

## Verificación

- `php artisan test`: **77 pruebas, 516 aserciones — todas pasan** (2026-12-02, CRM conectado al hub).
- Verificación en navegador (Chrome): login, dashboard, clientes, ficha, simulador (conversación del ejemplo con saldo
  real $430.00), creación y envío de una campaña de cobranza (48 destinatarios procesados por la cola), reportes;
  todas las pantallas responden 200 sin errores de JavaScript.

## Pendiente / siguientes pasos sugeridos

- [ ] Conectar credenciales reales de Meta o Twilio y registrar el webhook con un dominio público (HTTPS).
- [ ] Aprobar en Meta las plantillas de cobranza/promoción y registrar sus nombres en cada plantilla.
- [ ] Configurar Supervisor (colas) y cron (scheduler) en el servidor de producción.
- [ ] Cambiar las contraseñas de los usuarios de demostración.

## Decisiones técnicas

| Decisión | Motivo |
|---|---|
| Laravel 13 en lugar de 14 | Laravel 14 no existe como versión estable (solo `dev-master`). Livewire, Excel y Spatie están verificados con 13. |
| Estados de mora en BD con banderas `is_solvent`, `is_critical`, `is_auto_assignable` | El sistema razona sobre el estado sin depender de su nombre; los estados manuales no se sobrescriben al recalcular. |
| Totales desnormalizados en `customers` (saldo, cuotas, próxima fecha) | Filtros por rango de saldo y reportes rápidos; se recalculan al guardar artículos. |
| `messages` (registro del proveedor) + `conversation_messages` (línea de tiempo) | La línea de tiempo incluye eventos y notas internas que no son mensajes de WhatsApp. |
| Respuestas del bot/asesor se envían en la misma petición; campañas por cola | Interacción inmediata en conversaciones; volumen controlado y con límite de tasa en campañas. |
| Destinatarios calculados al iniciar la campaña | Usa los datos vigentes al momento del envío, no los de la creación del borrador. |
| Plantillas de Meta: variables en orden de aparición → `{{1}}`, `{{2}}` | Una sola plantilla interna sirve para el simulador y para la plantilla aprobada. |
| Credenciales: variables de entorno primero, luego valor cifrado en BD | Nunca se almacenan tokens en código. |
| `Model::preventLazyLoading()` fuera de producción | Detecta consultas N+1 durante el desarrollo. |
| Vistas compiladas de pruebas en carpeta propia | Evita carreras de compilación en Windows entre el navegador y la suite de pruebas. |
