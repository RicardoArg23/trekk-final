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
php artisan test                                          # suite completa (~470 tests)
```

- No usar `composer dev`: incluye `php artisan pail`, que en Windows no anda.
- Sin `queue:listen` no sale ningún mail; sin `schedule:work` no corren los procesos automáticos.
- Usuarios del `EntregaSeeder`: `admin@trekk.com` / `admin123` (Administrativo) y `juan@test.com` / `password123`
  (Cliente; el resto de los clientes usa la misma contraseña). El login acepta email o nombre de usuario (`admin`, `juan`, ...).
- Mails reales en la demo: con `DEMO_MAIL_BASE` en el `.env` (usuario de Gmail, sin `@gmail.com`), los clientes del
  `EntregaSeeder` quedan como `base+juan@gmail.com`, etc. Vacía, usa los emails inventados. El login por usuario no cambia.
- Las fechas del `EntregaSeeder` son relativas al momento de carga: recargarlo 1 o 2 horas antes de la demo (la salida
  al límite empieza a las 10 h y la seña vence a las 24 h). Después, todo se hace desde el navegador (ver "Guion de demo").

Procesos automáticos (`routes/console.php`):
- `reservas:cancelar-vencidas` cada minuto (RF-17).
- `reservas:cancelar-reubicaciones-vencidas` cada minuto (corrección 9: plazo de reubicación vencido).
- `salidas:finalizar` diario 00:05 (RF-31).
- `salidas:recordatorios` diario 09:00 (recordatorio a `DIAS_ANTICIPACION_RECORDATORIO` = 2 días).

## Guion de demo

Escenarios del `EntregaSeeder` (los prueba `EntregaSeederTest`: si cambia uno, actualizar los dos). "Día N" = N días después
de la carga. Con `iniciar.bat` abierto, el scheduler resuelve el 1 y el 2 solo, en el primer minuto.
Clientes: contraseña `password123`; admin: `admin123`.

| # | Escenario | Entrar como | Salida (paquete) | Qué hacer y qué tiene que pasar |
|---|---|---|---|---|
| 1 | Corrección 3: certificado sin verificar al límite | `admin` (reserva de ana) | Volcán Lanín, a 10 h de la carga (Lanín inmediato) | No se cancela. En Certificados aparece primera, "Verificar en salida", y en los participantes de la salida figura a verificar en el punto de encuentro. A ana le llega "Tu lugar está asegurado". Verificar como válido con la fecha del PDF → `CONFIRMADA` |
| 2 | RF-17: sin certificado al límite | `diego` | La misma | Ya está `CANCELADA`, con el motivo automático, y le llegó el mail |
| 3 | Corrección 3 y 7: realizada con certificado nunca verificado | `admin` | Volcán Lanín, hace 24 días (Lanín norte) | Salidas → Ver detalle: la reserva de lucas está `REALIZADA` y su requisito médico figura "Pendiente"; los de martin y valentina, "Cumplido" |
| 4 | Corrección 9: reubicar sin certificado | `admin`, después `juan` y `valentina` | Laguna Esmeralda, día 9 (Esmeralda clásico) | Cancelar la salida → las dos quedan pendientes de reubicación, con mail. juan elige "Esmeralda con traslado" (día 16) → debe USD 10, con 24 h para pagar. valentina elige "Esmeralda esencial" (día 27) → `CONFIRMADA`, con USD 5 a reintegrar |
| 5 | Corrección 9: el certificado cubre la alternativa | `admin`, después `camila` | Cerro Tronador, día 10 (Tronador anticipado) | Cancelar la salida; camila elige "Tronador clásico" (día 22) → `CONFIRMADA`, sin diferencia |
| 6 | Corrección 9: el certificado no cubre la alternativa | `sofia` (después del 5) | La misma cancelación | sofia elige "Tronador clásico" → certificado `INVALIDO`, reserva `PENDIENTE` con el pago completo, y el mail pide cargar uno nuevo. Puede cargarlo desde Mis reservas |
| 7 | Corrección 9: ya pendiente de reubicación | `lucas` | Laguna de los Tres, día 7, cancelada ayer (Tres de la semana) | Mis reservas muestra "Reubicar", con 2 días de plazo. "Tres esencial" (día 13) → `CONFIRMADA`; "Tres con traslado" → debe USD 25; "Prefiero el reembolso" → `CANCELADA` |
| 8 | CU 11 sin alternativa | `admin` (reserva de martin) | Quebrada de las Señoritas, día 18 (Señoritas con almuerzo) | Cancelar la salida → la reserva queda `CANCELADA` y el mail informa el reembolso del 100% |
| 9 | CU 19: inválido por vigencia | `admin` (reserva de martin) | Cerro Tronador, día 22 (Tronador clásico) | Certificados → Verificar → válido, con la fecha de emisión del PDF (hace 20 días) → `INVALIDO` porque no cubre el período, y mail a martin |
| 10 | CU 17 y 19: cargar y verificar | `juan`, después `admin` | Volcán Lanín, día 19 (Lanín cumbre) | juan carga su certificado (PDF o imagen). admin verifica el de Laura (fecha del PDF) y el de juan (fecha de hoy) → con los dos válidos, `CONFIRMADA` |
| 11 | CU 22: saldo de la seña | `juan` | Travesía al Refugio Frey, día 20 (Frey con refugio) | Pagar el saldo (50%) → `CONFIRMADA`. Si no paga en 24 h, RF-17 la cancela |
| 12 | CU 20: conformidad | `juan` | Travesía al Refugio Frey, hace 43 días (Frey con noche en refugio) | Calificar por separado la salida y el paquete; no se puede repetir |
| 13 | CU 10: modificar salida | `admin` | Laguna de los Tres, día 13 (Tres esencial / Tres con traslado) | Cambiar la hora o el guía → mail con los cambios a juan, ana y diego |
| 14 | CU 14: sin lugares | `sofia` | Quebrada de las Señoritas, día 18 (Señoritas con almuerzo), antes del 8 | El cupo está completo (4 de 4): no se puede reservar |
| 15 | CU 5: registrar paquete | `admin` | Travesía al Refugio Frey, día 41 (sin paquetes) | Registrar un paquete, con o sin refugio → los clientes ya ven la salida |
| 16 | CU 27: por período | `admin` | Las 9 finalizadas | Reportes → Por período, con los últimos 90 días: clientes frecuentes y actividades más vendidas |
| 17 | CU 27: valoraciones y guías | `admin` | Laguna de los Tres: hace 72 días (Elena), 50 (Pedro) y 12 (Tomás) | Reportes → Valoraciones, por excursión: la salida de Elena promedia 2 y la de Pedro 4,7. Por salida, los comentarios. No hay un reporte propio por guía: se comparan sus salidas |

Los mails llegan al alias de cada cliente (`DEMO_MAIL_BASE`). Para repetir un escenario hay que recargar el seeder.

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
