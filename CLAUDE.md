# Trekk

Sistema de gestión de excursiones de trekking (TP grupal, Grupo 3). Especificación en `docs/`:
`ERS.md` (RF/RNF) y `Documento del Modelo de Casos de Uso` (las tablas de casi todos los CU están
como imágenes embebidas: el archivo pesa ~4 MB, filtrar las líneas `[imageN]: <data:...>` para leerlo).

## Stack

- Laravel 12 (PHP 8.2+) + Inertia + React (JSX) + Tailwind, Vite.
- BD: MySQL (`trekk_final` en XAMPP, MariaDB). Los tests usan SQLite en memoria (`phpunit.xml`).
- PDFs con `barryvdh/laravel-dompdf`. Mails encolados (`QUEUE_CONNECTION=database`, `MAIL_MAILER=log` en local).

## Levantar el proyecto

```bash
php artisan migrate:fresh --seed --seeder=EntregaSeeder   # datos de demo
iniciar.bat                                               # abre 4 ventanas: serve, vite, queue:listen, schedule:work
php artisan test                                          # suite completa (~460 tests)
```

- No usar `composer dev`: incluye `php artisan pail`, que en Windows no anda.
- Sin `queue:listen` no sale ningún mail; sin `schedule:work` no corren los procesos automáticos.
- Usuarios del `EntregaSeeder`: `admin@trekk.com` / `admin123` (Administrativo) y `juan@test.com` / `password123`
  (Cliente; el resto de los clientes usa la misma contraseña). El login acepta email o nombre de usuario (`admin`, `juan`, ...).
- Mails reales en la demo: con `DEMO_MAIL_BASE` en el `.env` (usuario de Gmail, sin `@gmail.com`), los clientes del
  `EntregaSeeder` quedan como `base+juan@gmail.com`, etc. Vacía, usa los emails inventados. El login por usuario no cambia.
- Las fechas del `EntregaSeeder` son relativas al día de carga: recargarlo el día de la demo (la seña vence a las 24 h).
- Para mostrar la reubicación: cancelar la salida de Laguna Esmeralda a 9 días (paquete "Esmeralda clásico",
  reservas de juan y valentina); sus alternativas son las salidas de Laguna Esmeralda a 16 y 27 días.

Procesos automáticos (`routes/console.php`):
- `reservas:cancelar-vencidas` cada minuto (RF-17).
- `reservas:cancelar-reubicaciones-vencidas` cada minuto (corrección 9: plazo de reubicación vencido).
- `salidas:finalizar` diario 00:05 (RF-31).
- `salidas:recordatorios` diario 09:00 (recordatorio a `DIAS_ANTICIPACION_RECORDATORIO` = 2 días).

## Estructura

- Controladores: `ControladorExcursiones`, `ControladorSalidas`, `ControladorPaquetes`, `ControladorReservas`
  (reservas, pagos, certificados, conformidad, participantes, RF-17, reubicación), `ControladorReportes`, `controladorClientes`.
- La lógica de negocio vive en los modelos (`app/Models`, nombres de archivo en minúscula, clases en PascalCase).
- Servicios: `Notificador` (RF-29), `PasarelaDePagos` (simulada), `GestionUsuarios`.
- Middleware `administrativo` (`EsAdministrativo`): rutas solo para el Administrativo (`User::esAdministrativo()`, rol `admin`).
- Páginas Inertia en `resources/js/Pages/<Entidad>/<Accion>.jsx`. Varios pasos de CU responden JSON (modales).

## Estados (constantes en cada modelo; se guardan en MAYÚSCULAS)

| Entidad | Estados |
|---|---|
| Excursión | `ACTIVA` → `INACTIVA` (baja definitiva) |
| Salida Programada | `PROGRAMADA` → `CANCELADA` / `FINALIZADA` |
| Paquete | `DISPONIBLE` → `CANCELADO` |
| Reserva | `EN_CURSO` → `PENDIENTE` → `CONFIRMADA` → `REALIZADA`; `CANCELADA` desde PENDIENTE/CONFIRMADA; `PENDIENTE_REUBICACION` (salida cancelada con alternativa) → `PENDIENTE`/`CONFIRMADA` o `CANCELADA` |
| Situación de pago | `PENDIENTE_DE_PAGO_TOTAL`, `PAGO_COMPLETO` |
| Requisito médico (Participante) | `NO_REQUERIDO`, `PENDIENTE`, `CUMPLIDO` |
| Certificado médico | `PENDIENTE_DE_VERIFICACION` → `VALIDO` / `INVALIDO` |
| Pago | tipo `SEÑA` / `TOTAL` / `SALDO_RESTANTE`; moneda `USD` / `ARS` |
| Empleado | categoría `GUIA` / `ASISTENTE`; estado `ACTIVO` / `INACTIVO` |

"Reserva activa" = `PENDIENTE` o `CONFIRMADA` (`Paquete::ESTADOS_RESERVA_ACTIVA`). `EN_CURSO` es una reserva
que el cliente todavía está registrando (no se lista; retiene cupo/camas/equipo 20 min y si vence se borra).
`PENDIENTE_REUBICACION` no es activa: no ocupa cupo, camas ni equipo, ni va en la nómina. Usa `motivo_cancelacion`
(motivo de la salida) y `fecha_hora_vencimiento` (plazo de 3 días). La columna `estado` es `varchar(30)`.

## Reglas de negocio clave

- Excursión: duración ≥ 1 día, nombre único (sin distinguir mayúsculas). No se modifica ni se da de baja con
  reservas activas o en curso; la baja cancela sus salidas `PROGRAMADA` y sus paquetes. No cambia la duración si tiene salidas programadas.
- Salida: fecha de fin = inicio + duración − 1. Cupo y precio base > 0 (precio ≤ USD 100.000). Guía obligatorio,
  asistentes opcionales; empleados activos y sin otra salida superpuesta. Cupo máximo = mín(ingresado, stock de
  cada equipo incluido); se reserva del equipo incluido una cantidad igual al cupo máximo.
  En el código hay además una anticipación mínima (7 días, 20 si requiere certificado) que no está en el ERS.
- Modificar salida: no baja el cupo por debajo de los ocupados (reservas activas + en curso); recalcula precio de
  paquetes (solo para reservas nuevas); revalida refugios si cambia el período; notifica cambios de período,
  hora, personal o equipo; si se reprograma, invalida certificados que ya no cubren el período (reserva vuelve a PENDIENTE).
- Paquete: precio = precio base + Σ servicios (+ precio cama × noches si tiene refugio). Refugio con convenio que
  cubra todo el período y sin otro paquete disponible superpuesto. Salida de 1 día no admite alojamiento.
- Cliente ve salidas `PROGRAMADA` a más de 48 h y con algún paquete disponible.
- Reserva: ≥ 1 participante mayor de 18 (edad a la fecha de inicio); si la excursión no acepta menores, todos
  mayores. Importe = precio paquete × participantes + Σ alquileres.
- Pago: seña 50% (solo al registrar) o total; con seña el saldo vence a las 24 h. 1 USD = 1500 ARS.
  Se confirma con pago completo y ningún requisito médico pendiente.
- Certificados: carga hasta 24 h antes de la salida; verificación hasta 12 h antes; vigencia = emisión + 30 días
  y debe cubrir hasta la fecha de fin.
- RF-17: cancela automáticamente (sin reembolso) por saldo no abonado a las 24 h o, al límite de verificación, si a
  algún participante le falta el certificado (sin cargar o inválido); libera cupo, camas y equipo alquilado.
- Certificado cargado a tiempo pero sin verificar al límite (corrección 3): la reserva no se cancela, se avisa al
  cliente una vez (`fecha_hora_aviso_verificacion_en_salida`), se verifica "en salida" hasta la fecha de fin
  (inválido después del límite → reserva cancelada), va en la nómina marcada y al finalizar pasa a `REALIZADA`
  si tiene el pago completo.
- Cancelación por la empresa (salida/paquete): cascada a reservas, reembolso 100% informado en la notificación
  (no se procesa). Cancelación por el cliente: sin reintegro.
- Reubicación al cancelar una salida (corrección 9, solo CU 11): si una reserva activa tiene otra salida
  `PROGRAMADA` reservable (> 48 h) de la misma excursión con un paquete disponible con lugar (cupo y camas) para
  todos sus participantes (y cumplen la edad), queda `PENDIENTE_REUBICACION` en vez de cancelarse (las `EN_CURSO`
  se cancelan siempre). Mail con motivo y plazo de 3 días. Desde Mis reservas ("Reubicar") el cliente elige un
  paquete o "Prefiero el reembolso" (→ `CANCELADA`, reembolso 100%). Al reubicar: mismos participantes, retiene
  cupo/camas en la nueva salida, re-reserva el equipo alquilado según stock (lo que falta se quita y se descuenta),
  invalida certificados `VALIDO` que no cubren las nuevas fechas. Importe nuevo − abonado: si falta, `PENDIENTE` +
  `PENDIENTE_DE_PAGO_TOTAL` con 24 h (RF-17 si no paga); si sobra, se informa el reintegro; si da igual, se confirma
  si cumple todo. Vencido el plazo, el scheduler la cancela con reembolso 100%. No se da de baja una excursión con
  reservas pendientes de reubicación.
- El importe pendiente de una reserva es importe total − Σ pagos (en USD); el pago completo es cuando lo abonado
  cubre el total.
- Finalizar salida: `CONFIRMADA` (y las del punto anterior) → `REALIZADA` (habilita conformidad 1–5, una por reserva); libera camas y stock.
- El stock de equipamiento no se descuenta en una columna: se calcula por período contando solo salidas
  `PROGRAMADA` y reservas vigentes, así que se libera solo al cancelar/finalizar.

## Convención de comentarios

Los docblocks referencian la especificación:
- `CU n - paso x` / `alternativo x.y` / `*a`: paso del flujo en el Modelo de Casos de Uso.
- `RN-0x`: regla de negocio **del CU que se está implementando** (la numeración se repite entre CU;
  "RN-07 del CU 8" cuando se cita la de otro).
- `RF-xx`: requisito funcional del ERS (algunos aparecen como "RF Finalizar Salida Programada" / "RF Notificar eventualidades").
- `DS CU n: metodo(...)` / `DSS`: mensaje del diagrama de secuencia que implementa el método.

Mantener esa convención al agregar o cambiar código, y los textos de UI y mensajes en español rioplatense.

## Reglas de trabajo

- No hacer commits ni push sin pedido explícito. No tocar nada fuera de lo pedido.
- Después de cada cambio: correr `php artisan test` e indicar cómo probarlo a mano en el navegador.
