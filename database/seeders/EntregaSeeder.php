<?php

namespace Database\Seeders;

use App\Models\CertificadoMedico;
use App\Models\Cliente;
use App\Models\Conformidad;
use App\Models\Convenio;
use App\Models\Empleado;
use App\Models\Equipamiento;
use App\Models\Excursion;
use App\Models\Pago;
use App\Models\Paquete;
use App\Models\Participante;
use App\Models\Refugio;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use App\Models\Servicio;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Datos de demostración para la entrega: respetan las reglas de negocio y cada CU tiene algo que mostrar.
 * Se carga con: php artisan migrate:fresh --seed --seeder=EntregaSeeder
 *
 * Usuarios: admin@trekk.com / admin123 y juan@test.com / password123.
 * El resto de los clientes usa la contraseña password123.
 * Si DEMO_MAIL_BASE está definida en el .env, el email de cada cliente es un alias de ese Gmail
 * (base+juan@gmail.com), para recibir los mails de la demo. El login por usuario (juan) no cambia.
 * Todas las personas son ficticias. Los importes están en USD.
 *
 * Todas las fechas son relativas al día en que se carga, así la demo sirve cualquier día:
 *  - Salidas finalizadas: entre 12 y 80 días atrás, con los cuatro guías (CU 20 y CU 27).
 *  - Ascenso al Volcán Lanín dentro de 10 horas: ya pasó el límite de 12 hs para verificar (corrección 3).
 *  - Salidas próximas: a más de 48 hs (reservables, RN-01 del CU 9), con margen para cargar (24 hs)
 *    y verificar (12 hs) certificados, y alguna a más de 7 / 20 días para poder modificarla (CU 10).
 *  - Convenios de los refugios: cubren desde 90 días atrás hasta 180 días adelante.
 *  - Laguna Esmeralda a 9 días y Cerro Tronador a 10: para cancelarlas con el CU 11 y mostrar la
 *    reubicación (corrección 9), sin certificado y con certificado.
 * La reserva con seña vence a las 24 hs de cargada (RF-17) y la salida al límite empieza a las 10 hs:
 * está pensado para cargarlo 1 o 2 horas antes de la demo. El guion de demo está en el CLAUDE.md.
 */
class EntregaSeeder extends Seeder
{
    /** Día en que se carga el seeder, a las 00:00. Todas las fechas se calculan a partir de él. */
    private Carbon $hoy;

    /** @var array<string, Cliente> */
    private array $clientes = [];

    /** @var array<string, Empleado> */
    private array $empleados = [];

    /** @var array<string, Equipamiento> */
    private array $equipos = [];

    /** @var array<string, Servicio> */
    private array $servicios = [];

    /** @var array<string, Refugio> */
    private array $refugios = [];

    /** @var array<string, Excursion> */
    private array $excursiones = [];

    public function run(): void
    {
        $this->hoy = now()->startOfDay();

        // Todo junto: si el scheduler está corriendo, no ve reservas a medio cargar (RF-17)
        DB::transaction(function () {
            $this->crearUsuarios();
            $this->crearEmpleados();
            $this->crearCatalogos();
            $this->crearExcursiones();
            $this->crearSalidasFinalizadas();
            $this->crearMasSalidasFinalizadas();
            $this->crearSalidasProximas();
            $this->crearSalidaAlLimiteDeVerificacion();
            $this->crearReubicaciones();
        });
    }

    private function crearUsuarios(): void
    {
        User::create([
            'name' => 'Admin Trekk',
            'usuario' => 'admin',
            'email' => 'admin@trekk.com',
            'password' => Hash::make('admin123'),
            'rol' => 'admin',
            'email_verified_at' => now(),
        ]);

        $contrasena = Hash::make('password123');

        $personas = [
            ['juan', 'juan@test.com', '11223344', 'Juan', 'Pérez', '1990-05-15', '1122334455'],
            ['ana', 'ana.fernandez@example.com', '30111222', 'Ana', 'Fernández', '1985-03-22', '1155550101'],
            ['lucas', 'lucas.romero@example.com', '33222333', 'Lucas', 'Romero', '1992-08-09', '1155550102'],
            ['sofia', 'sofia.herrera@example.com', '35333444', 'Sofía', 'Herrera', '1994-11-30', '1155550103'],
            ['martin', 'martin.acosta@example.com', '28444555', 'Martín', 'Acosta', '1981-01-17', '1155550104'],
            ['valentina', 'valentina.rios@example.com', '37555666', 'Valentina', 'Ríos', '1996-06-05', '1155550105'],
            ['diego', 'diego.molina@example.com', '31666777', 'Diego', 'Molina', '1987-09-12', '1155550106'],
            ['camila', 'camila.sosa@example.com', '39777888', 'Camila', 'Sosa', '1999-02-25', '1155550107'],
        ];

        foreach ($personas as [$usuario, $email, $dni, $nombre, $apellido, $nacimiento, $telefono]) {
            $user = User::create([
                'name' => "$nombre $apellido",
                'usuario' => $usuario,
                'email' => $this->emailDeDemo($usuario) ?? $email,
                'password' => $contrasena,
                'rol' => Cliente::ROL_CLIENTE,
                'email_verified_at' => now(),
            ]);

            $this->clientes[$usuario] = Cliente::create([
                'user_id' => $user->id,
                'dni' => $dni,
                'nombre' => $nombre,
                'apellido' => $apellido,
                'fecha_nacimiento' => $nacimiento,
                'telefono' => '+54' . $telefono,
            ]);
        }
    }

    /** Alias de Gmail del cliente (base+usuario@gmail.com), o null si no se configuró DEMO_MAIL_BASE. */
    private function emailDeDemo(string $usuario): ?string
    {
        // Acepta la base con o sin "@gmail.com"
        $base = Str::before(trim((string) config('mail.demo_base')), '@');

        return $base === '' ? null : "{$base}+{$usuario}@gmail.com";
    }

    private function crearEmpleados(): void
    {
        $empleados = [
            ['pedro', '25100200', 'GUIA', 'Pedro', 'Quiroga', 'ACTIVO'],
            ['elena', '27200300', 'GUIA', 'Elena', 'Paz', 'ACTIVO'],
            ['tomas', '29300400', 'GUIA', 'Tomás', 'Benítez', 'ACTIVO'],
            ['rocio', '32400500', 'GUIA', 'Rocío', 'Vega', 'ACTIVO'],
            ['nicolas', '34500600', 'ASISTENTE', 'Nicolás', 'Ibarra', 'ACTIVO'],
            ['julieta', '36600700', 'ASISTENTE', 'Julieta', 'Campos', 'ACTIVO'],
            ['ramiro', '26700800', 'GUIA', 'Ramiro', 'Luna', 'INACTIVO'],
        ];

        foreach ($empleados as [$clave, $dni, $categoria, $nombre, $apellido, $estado]) {
            $this->empleados[$clave] = Empleado::create([
                'dni' => $dni,
                'categoria' => $categoria,
                'nombre' => $nombre,
                'apellido' => $apellido,
                'fecha_nacimiento' => '1985-01-01',
                'estado' => $estado,
            ]);
        }
    }

    private function crearCatalogos(): void
    {
        $equipos = [
            ['carpa', 'Carpa para dos personas', 'Carpa de alta montaña, doble techo.', 18, 60],
            ['bolsa', 'Bolsa de dormir', 'Temperatura de confort hasta -10 °C.', 9, 60],
            ['bastones', 'Bastones de trekking', 'Par de bastones telescópicos.', 5, 60],
            ['crampones', 'Crampones', 'Crampones de acero de doce puntas.', 12, 40],
            ['casco', 'Casco de montaña', 'Casco homologado para escalada.', 6, 40],
            ['mochila', 'Mochila de 60 litros', 'Mochila con armazón interno.', 8, 40],
        ];

        foreach ($equipos as [$clave, $nombre, $descripcion, $precio, $stock]) {
            $this->equipos[$clave] = Equipamiento::create([
                'nombre' => $nombre,
                'descripcion' => $descripcion,
                'precio_alquiler' => $precio,
                'stock' => $stock,
            ]);
        }

        $servicios = [
            ['traslado', 'Traslado desde la ciudad', 'Ida y vuelta hasta el inicio del sendero.', 25],
            ['almuerzo', 'Almuerzo de montaña', 'Vianda caliente durante la caminata.', 15],
            ['seguro', 'Seguro de actividad', 'Cobertura médica durante la excursión.', 20],
            ['fotos', 'Registro fotográfico', 'Fotos de la jornada en formato digital.', 30],
        ];

        foreach ($servicios as [$clave, $nombre, $descripcion, $precio]) {
            $this->servicios[$clave] = Servicio::create([
                'nombre' => $nombre,
                'descripcion' => $descripcion,
                'precio_servicio' => $precio,
            ]);
        }

        $refugios = [
            ['frey', 'Refugio Frey', 'Refugio de montaña a orillas de la laguna Toncek.', 'Cerro Catedral, Río Negro', 45, 24],
            ['meiling', 'Refugio Otto Meiling', 'Refugio entre los glaciares del Tronador.', 'Pampa Linda, Río Negro', 60, 20],
            ['lanin', 'Refugio Base Lanín', 'Refugio en la ruta normal del volcán.', 'Tromen, Neuquén', 50, 16],
            ['mulas', 'Refugio Plaza de Mulas', 'Campamento base del Aconcagua.', 'Las Heras, Mendoza', 90, 20],
        ];

        foreach ($refugios as [$clave, $nombre, $descripcion, $ubicacion, $precioCama, $camas]) {
            $this->refugios[$clave] = Refugio::create([
                'nombre' => $nombre,
                'descripcion' => $descripcion,
                'ubicacion' => $ubicacion,
            ]);

            // Cubre las salidas finalizadas y las próximas
            Convenio::create([
                'refugio_id' => $this->refugios[$clave]->id,
                'nombre_convenio' => "Convenio temporada {$this->hoy->year} - $nombre",
                'fecha_inicio' => $this->dia(-90),
                'fecha_fin' => $this->dia(180),
                'camas_totales' => $camas,
                'camas_disponibles' => $camas,
                'precio_cama' => $precioCama,
            ]);
        }
    }

    private function crearExcursiones(): void
    {
        $excursiones = [
            ['tres', 'Laguna de los Tres', 'Caminata clásica hasta el mirador del Fitz Roy.', 'MEDIO', 1,
                'El Chaltén - Río Blanco - Laguna de los Tres', 'Ascenso por el bosque, cruce del río y tramo final de piedra.', 'NO', true, false,
                'Calzado de trekking, abrigo impermeable y dos litros de agua.', 'Centro de visitantes de El Chaltén'],
            ['frey', 'Travesía al Refugio Frey', 'Dos días por el cordón del Cerro Catedral con noche en refugio.', 'MEDIO', 2,
                'Villa Catedral - Arroyo Van Titter - Refugio Frey', 'Día uno: ascenso al refugio. Día dos: laguna Schmoll y regreso.', 'NO', true, false,
                'Bolsa de dormir, linterna frontal y abrigo.', 'Base del Cerro Catedral, Bariloche'],
            ['lanin', 'Ascenso al Volcán Lanín', 'Ascenso técnico a la cumbre del volcán por la ruta normal.', 'ALTA', 3,
                'Tromen - Espina de Pescado - Refugio Base - Cumbre', 'Aclimatación, noche en altura e intento de cumbre.', 'SI', false, true,
                'Botas rígidas, piquetas y ropa de alta montaña.', 'Paso Tromen, Neuquén'],
            ['tronador', 'Travesía Cerro Tronador', 'Tres días entre glaciares con noches en el Refugio Otto Meiling.', 'ALTA', 3,
                'Pampa Linda - Paso de las Nubes - Refugio Otto Meiling', 'Ascenso al refugio, escuela de hielo y regreso.', 'SI', false, true,
                'Botas rígidas, guantes y anteojos de glaciar.', 'Guardaparque de Pampa Linda'],
            ['esmeralda', 'Laguna Esmeralda', 'Sendero corto entre turberas con vista al valle de Tierra Mayor.', 'BAJA', 1,
                'Valle de Lasifashaj - Turbal - Laguna Esmeralda', 'Ida y vuelta por el mismo sendero.', 'NO', true, false,
                'Botas impermeables y abrigo.', 'Ruta 3, kilómetro 3030, Ushuaia'],
            ['uquia', 'Quebrada de las Señoritas', 'Paseo por los cañones rojizos de la Quebrada de Humahuaca.', 'BAJA', 1,
                'Uquía - Cañón Principal - Mirador', 'Recorrido circular por el cañón.', 'NO', true, false,
                'Protector solar, sombrero y agua.', 'Plaza de Uquía, Jujuy'],
            ['aconcagua', 'Trekking a Plaza de Mulas', 'Cinco días por la quebrada de Horcones hasta el campamento base.', 'ALTA', 5,
                'Horcones - Confluencia - Plaza de Mulas', 'Aclimatación en Confluencia y ascenso al campamento base.', 'SI', false, true,
                'Ropa de alta montaña y bolsa de dormir de -20 °C.', 'Portada de Horcones, Mendoza'],
            ['atuel', 'Cañón del Atuel', 'Caminata por el cañón. Fuera de temporada.', 'BAJA', 1,
                'Valle Grande - Cañón del Atuel', 'Recorrido lineal por la costa del río.', 'NO', true, false,
                'Calzado cómodo y agua.', 'Valle Grande, San Rafael'],
        ];

        // Las demás muestran una foto genérica
        $imagenes = ['esmeralda' => 'laguna-esmeralda.jpg', 'uquia' => 'quebrada-de-las-senoritas.webp'];

        foreach ($excursiones as [$clave, $nombre, $descripcion, $dificultad, $duracion, $recorrido, $etapas, $experiencia, $menores, $certificado, $equipamiento, $encuentro]) {
            $this->excursiones[$clave] = Excursion::create([
                'nombre' => $nombre,
                'descripcion' => $descripcion,
                'dificultad' => $dificultad,
                'duracion' => $duracion,
                'recorrido' => $recorrido,
                'etapas' => $etapas,
                'experiencia_requerida' => $experiencia,
                'acepta_menores' => $menores,
                'requiere_certificado_medico' => $certificado,
                'equipamiento_obligatorio' => $equipamiento,
                'punto_de_encuentro' => $encuentro,
                'imagen' => isset($imagenes[$clave]) ? $this->imagen($imagenes[$clave]) : null,
                'estado' => $clave === 'atuel' ? Excursion::ESTADO_INACTIVA : Excursion::ESTADO_ACTIVA,
            ]);
        }
    }

    /** Copia la foto de database/seeders/imagenes al disco privado donde las guarda el CU 1. */
    private function imagen(string $archivo): string
    {
        $ruta = "excursiones/{$archivo}";
        Storage::put($ruta, file_get_contents(database_path("seeders/imagenes/{$archivo}")));

        return $ruta;
    }

    // ---------- Salidas ya realizadas: alimentan el CU 20 y el CU 27 ----------

    private function crearSalidasFinalizadas(): void
    {
        $inicio = $this->dia(-50);
        $salida = $this->salida('tres', $inicio, '07:30:00', 12, 90, 'pedro', [], ['bastones']);
        $paquete = $this->paquete($salida, 'Laguna de los Tres esencial', ['almuerzo']);
        $this->finalizar($salida);

        $this->conformidad($this->reserva('juan', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 15, '18:10'), [
            $this->titular('juan'),
            $this->acompanante('41000111', 'Laura', 'Pérez', '1992-07-20'),
        ]), 5, 'Paisajes increíbles y el guía estuvo atento todo el recorrido.', 4, 'El almuerzo, bien; la vianda podría ser más abundante.');
        $this->conformidad($this->reserva('ana', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 12, '10:45'), [
            $this->titular('ana'),
        ]), 4, 'Muy linda experiencia, aunque el último tramo es exigente.', 4, null);
        $this->conformidad($this->reserva('lucas', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 9, '21:20'), [
            $this->titular('lucas'),
        ]), 5, 'La mejor caminata que hice en el sur.', 3, 'El almuerzo llegó frío.');

        $inicio = $this->dia(-43);
        $salida = $this->salida('frey', $inicio, '08:00:00', 10, 110, 'elena', ['nicolas'], ['bolsa']);
        $paquete = $this->paquete($salida, 'Frey con noche en refugio', ['seguro'], 'frey');
        $this->finalizar($salida);

        // Queda sin conformidad para registrarla con el CU 20
        $this->reserva('juan', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 15, '12:30'), [$this->titular('juan')]);
        $this->conformidad($this->reserva('sofia', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 14, '09:15'), [
            $this->titular('sofia'),
            $this->acompanante('42000222', 'Bruno', 'Herrera', '1991-04-11'),
        ]), 4, 'Buen ritmo y el guía conocía mucho la zona.', 2, 'El refugio estaba lleno y la cena se demoró bastante.');
        $this->conformidad($this->reserva('martin', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 12, '16:00'), [
            $this->titular('martin'),
        ]), 4, 'Buena organización y grupo muy agradable.', 5, 'Las camas del refugio, impecables.');

        $inicio = $this->dia(-33);
        $salida = $this->salida('lanin', $inicio, '06:30:00', 8, 260, 'tomas', ['julieta'], ['crampones', 'casco']);
        $paquete = $this->paquete($salida, 'Lanín con base en refugio', ['seguro'], 'lanin');
        $this->finalizar($salida);

        // Emitido 18 días antes de la salida: la vigencia (30 días) cubre los 3 días de la excursión
        $certificado = ['estado' => CertificadoMedico::ESTADO_VALIDO, 'emision' => $this->diasAntesDe($inicio, 18, '00:00')];
        $this->conformidad($this->reserva('valentina', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 18, '19:40'), [
            $this->titular('valentina', $certificado),
            $this->acompanante('43000333', 'Ignacio', 'Ríos', '1993-12-02', $certificado),
        ]), 4, 'Hicimos cumbre con buen clima. Muy recomendable.', 3, 'En el refugio hacía mucho frío de noche.');
        $this->conformidad($this->reserva('diego', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 16, '08:25'), [
            $this->titular('diego', $certificado),
        ]), 5, 'Guías muy profesionales en todo momento.', 4, null);
    }

    /**
     * CU 27: con las anteriores suman nueve salidas finalizadas de cuatro excursiones, al menos dos por
     * guía. Hay excursiones con guías distintos y valoraciones dispares, para compararlos.
     */
    private function crearMasSalidasFinalizadas(): void
    {
        $inicio = $this->dia(-80);
        $salida = $this->salida('esmeralda', $inicio, '09:30:00', 12, 55, 'rocio', [], []);
        $traslado = $this->paquete($salida, 'Esmeralda de apertura', ['traslado']);
        $fotos = $this->paquete($salida, 'Esmeralda con registro fotográfico', ['fotos']);
        $this->finalizar($salida);

        $this->conformidad($this->reserva('camila', $fotos, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 14, '10:10'), [
            $this->titular('camila'),
            $this->acompanante('45000666', 'Federico', 'Sosa', '1998-05-19'),
        ]), 5, 'Rocío explicó la flora y la turbera con mucha paciencia.', 5, 'Las fotos quedaron espectaculares.');
        $this->conformidad($this->reserva('martin', $traslado, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 10, '18:30'), [
            $this->titular('martin'),
            $this->acompanante('46000777', 'Paula', 'Acosta', '1983-02-14'),
            $this->acompanante('46000779', 'Carla', 'Acosta', '1986-08-27'),
        ]), 4, 'Ideal para ir en familia.', 3, 'El traslado pasó veinte minutos tarde.');
        $this->conformidad($this->reserva('diego', $traslado, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 7, '09:00'), [
            $this->titular('diego'),
        ]), 5, null, 4, null);

        // Misma excursión que la de Pedro (hace 50 días) y la de Tomás (hace 12), con peores valoraciones
        $inicio = $this->dia(-72);
        $salida = $this->salida('tres', $inicio, '07:30:00', 12, 90, 'elena', ['julieta'], ['bastones']);
        $paquete = $this->paquete($salida, 'Tres con almuerzo', ['almuerzo']);
        $this->finalizar($salida);

        $this->conformidad($this->reserva('sofia', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 13, '11:40'), [
            $this->titular('sofia'),
        ]), 2, 'Salimos una hora tarde y no llegamos al mirador.', 4, 'La vianda, muy rica.');
        $this->conformidad($this->reserva('valentina', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 11, '20:05'), [
            $this->titular('valentina'),
            $this->acompanante('43000333', 'Ignacio', 'Ríos', '1993-12-02'),
        ]), 3, 'El paisaje es hermoso, pero el grupo se separó varias veces.', 3, null);
        $this->conformidad($this->reserva('camila', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 8, '15:25'), [
            $this->titular('camila'),
        ]), 1, 'Nadie avisó que se suspendía el último tramo por el viento.', 2, 'La vianda llegó incompleta.');

        $inicio = $this->dia(-64);
        $salida = $this->salida('frey', $inicio, '08:00:00', 10, 110, 'pedro', ['nicolas'], ['bolsa']);
        $refugio = $this->paquete($salida, 'Frey en refugio', ['seguro'], 'frey');
        $carpa = $this->paquete($salida, 'Frey en carpa', ['seguro']);
        $this->finalizar($salida);

        $this->conformidad($this->reserva('ana', $refugio, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 16, '13:15'), [
            $this->titular('ana'),
            $this->acompanante('44000555', 'Pablo', 'Fernández', '1983-10-08'),
        ]), 5, 'Pedro es un guía excelente, siempre pendiente de todos.', 4, 'El refugio es sencillo pero muy cálido.');
        $this->conformidad($this->reserva('lucas', $carpa, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 12, '22:10'), [
            $this->titular('lucas'),
        ]), 5, 'Amanecer inolvidable en la laguna Toncek.', 1, 'La carpa tenía una varilla rota y entró agua.');
        // Realizada sin calificar
        $this->reserva('camila', $refugio, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 9, '17:45'), [$this->titular('camila')]);

        $inicio = $this->dia(-38);
        $salida = $this->salida('esmeralda', $inicio, '09:30:00', 12, 60, 'pedro', [], []);
        $paquete = $this->paquete($salida, 'Esmeralda con almuerzo', ['almuerzo']);
        $this->finalizar($salida);

        $this->conformidad($this->reserva('ana', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 12, '12:00'), [
            $this->titular('ana'),
        ]), 5, 'Todo impecable, de principio a fin.', 5, 'Un guiso caliente en medio del valle: un diez.');
        $this->conformidad($this->reserva('sofia', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 6, '08:50'), [
            $this->titular('sofia'),
            $this->acompanante('42000222', 'Bruno', 'Herrera', '1991-04-11'),
        ]), 4, null, 5, null);

        // Corrección 3: finalizó con un certificado cargado a tiempo que nunca se verificó. La reserva de
        // Lucas quedó "Realizada" y en el detalle de la salida su requisito médico figura "Pendiente"
        $inicio = $this->dia(-24);
        $salida = $this->salida('lanin', $inicio, '06:30:00', 8, 260, 'rocio', ['nicolas'], ['crampones', 'casco']);
        $paquete = $this->paquete($salida, 'Lanín norte', ['seguro'], 'lanin');
        $this->finalizar($salida);

        $emision = $this->diasAntesDe($inicio, 10, '00:00');
        $reserva = $this->reserva('lucas', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 9, '19:20'), [
            $this->titular('lucas', ['estado' => CertificadoMedico::ESTADO_PENDIENTE_DE_VERIFICACION, 'emision_en_archivo' => $emision]),
        ]);
        $reserva->update(['fecha_hora_aviso_verificacion_en_salida' => $this->diasAntesDe($inicio, 1, '18:31')]);
        $this->conformidad($reserva, 4, 'Muy buena cordada. El certificado lo llevé en mano.', 4, null);
        $valido = ['estado' => CertificadoMedico::ESTADO_VALIDO, 'emision' => $emision];
        $this->conformidad($this->reserva('martin', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 9, '10:35'), [
            $this->titular('martin', $valido),
        ]), 3, 'El ritmo fue demasiado exigente para el grupo.', 2, 'Faltaban mantas en el refugio.');
        $this->conformidad($this->reserva('valentina', $paquete, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 8, '21:15'), [
            $this->titular('valentina', $valido),
        ]), 5, 'Rocío nos dio mucha seguridad en el glaciar.', 4, 'Buena comida para la altura.');

        $inicio = $this->dia(-12);
        $salida = $this->salida('tres', $inicio, '07:30:00', 12, 95, 'tomas', [], ['bastones']);
        $almuerzo = $this->paquete($salida, 'Tres clásico con almuerzo', ['almuerzo']);
        $completo = $this->paquete($salida, 'Tres completo', ['almuerzo', 'traslado', 'fotos']);
        $this->finalizar($salida);

        $this->conformidad($this->reserva('diego', $completo, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 11, '16:55'), [
            $this->titular('diego'),
        ]), 3, 'Correcta, aunque esperaba más paradas para sacar fotos.', 5, 'El paquete completo vale cada peso.');
        $this->conformidad($this->reserva('ana', $almuerzo, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 9, '14:20'), [
            $this->titular('ana'),
            $this->acompanante('44000555', 'Pablo', 'Fernández', '1983-10-08'),
        ]), 4, 'Tomás es muy claro con las indicaciones de seguridad.', 4, null);
        // Realizada sin calificar
        $this->reserva('camila', $almuerzo, Reserva::ESTADO_REALIZADA, $this->diasAntesDe($inicio, 5, '09:30'), [$this->titular('camila')]);
    }

    // ---------- Salidas próximas (entre 6 y 41 días adelante) ----------

    private function crearSalidasProximas(): void
    {
        // Cancelada antes de salir (CU 11): su reserva quedó cancelada con el motivo
        $salida = $this->salida('uquia', $this->dia(6), '09:00:00', 15, 55, 'rocio', [], []);
        $paquete = $this->paquete($salida, 'Señoritas clásico', ['almuerzo']);
        $motivo = 'Alerta meteorológica por viento Zonda en la zona.';
        $this->reserva('lucas', $paquete, Reserva::ESTADO_CANCELADA, $this->haceDias(6, '11:05'), [$this->titular('lucas')], motivo: $motivo);
        $salida->cancelar($motivo);

        // Sin certificado y a más de 7 días: se puede modificar con el CU 10 (notifica a sus clientes)
        $salida = $this->salida('tres', $this->dia(13), '07:30:00', 12, 95, 'pedro', ['nicolas'], ['bastones']);
        $esencial = $this->paquete($salida, 'Tres esencial', ['almuerzo']);
        $traslado = $this->paquete($salida, 'Tres con traslado', ['almuerzo', 'traslado']);
        $this->reserva('juan', $traslado, Reserva::ESTADO_CONFIRMADA, $this->haceDias(5, '20:15'), [
            $this->titular('juan'),
            $this->acompanante('41000111', 'Laura', 'Pérez', '1992-07-20'),
            $this->acompanante('58000444', 'Tomás', 'Pérez', '2012-03-14'),
        ], alquiler: ['bastones' => 2]);
        $this->reserva('ana', $esencial, Reserva::ESTADO_CONFIRMADA, $this->haceDias(4, '13:50'), [
            $this->titular('ana'),
            $this->acompanante('44000555', 'Pablo', 'Fernández', '1983-10-08'),
        ], moneda: 'ARS');
        $this->reserva('diego', $esencial, Reserva::ESTADO_CONFIRMADA, $this->haceDias(3, '17:30'), [$this->titular('diego')]);

        $salida = $this->salida('esmeralda', $this->dia(16), '09:30:00', 15, 60, 'pedro', [], []);
        $paquete = $this->paquete($salida, 'Esmeralda con traslado', ['traslado']);
        $this->reserva('juan', $paquete, Reserva::ESTADO_CANCELADA, $this->haceDias(7, '15:00'), [$this->titular('juan')],
            motivo: 'No puedo viajar en esa fecha.');
        $this->reserva('camila', $paquete, Reserva::ESTADO_CONFIRMADA, $this->haceDias(2, '10:20'), [
            $this->titular('camila'),
            $this->acompanante('45000666', 'Federico', 'Sosa', '1998-05-19'),
        ]);

        // Sin lugares: alternativo 5.1 del CU 14
        $salida = $this->salida('uquia', $this->dia(18), '09:00:00', 4, 55, 'elena', [], []);
        $paquete = $this->paquete($salida, 'Señoritas con almuerzo', ['almuerzo']);
        $this->reserva('martin', $paquete, Reserva::ESTADO_CONFIRMADA, $this->haceDias(6, '18:45'), [
            $this->titular('martin'),
            $this->acompanante('46000777', 'Paula', 'Acosta', '1983-02-14'),
            $this->acompanante('46000778', 'Hernán', 'Acosta', '1979-11-03'),
            $this->acompanante('46000779', 'Carla', 'Acosta', '1986-08-27'),
        ]);

        // A 19 días: hay margen para cargar (24 hs antes) y verificar (12 hs antes) los certificados
        $salida = $this->salida('lanin', $this->dia(19), '06:30:00', 8, 270, 'tomas', ['julieta'], ['crampones', 'casco']);
        $paquete = $this->paquete($salida, 'Lanín cumbre', ['seguro'], 'lanin');
        // Juan carga su certificado con el CU 17 y el de Laura se verifica con el CU 19
        $this->reserva('juan', $paquete, Reserva::ESTADO_PENDIENTE, $this->haceDias(2, '21:00'), [
            $this->titular('juan', []),
            $this->acompanante('41000111', 'Laura', 'Pérez', '1992-07-20', [
                'estado' => CertificadoMedico::ESTADO_PENDIENTE_DE_VERIFICACION,
                'emision_en_archivo' => $this->haceDias(3, '00:00'),
            ]),
        ]);
        // Emitido hace 3 días: la vigencia (30 días) cubre la salida completa
        $this->reserva('martin', $paquete, Reserva::ESTADO_CONFIRMADA, $this->haceDias(5, '09:10'), [
            $this->titular('martin', ['estado' => CertificadoMedico::ESTADO_VALIDO, 'emision' => $this->haceDias(3, '00:00')]),
        ]);
        $this->reserva('lucas', $paquete, Reserva::ESTADO_PENDIENTE, $this->haceDias(3, '14:35'), [
            $this->titular('lucas', ['estado' => CertificadoMedico::ESTADO_INVALIDO, 'motivo' => 'El archivo no permite leer la firma del médico.']),
        ]);

        // Reserva con seña: el saldo se abona con el CU 22 dentro de las 24 horas (RF-17)
        $salida = $this->salida('frey', $this->dia(20), '08:00:00', 10, 115, 'pedro', ['nicolas'], ['bolsa']);
        $paquete = $this->paquete($salida, 'Frey con refugio', ['seguro'], 'frey');
        $this->reserva('juan', $paquete, Reserva::ESTADO_PENDIENTE, now()->toDateTimeString(), [
            $this->titular('juan'),
            $this->acompanante('41000111', 'Laura', 'Pérez', '1992-07-20'),
        ], tipoPago: Pago::TIPO_SENA);
        $this->reserva('sofia', $paquete, Reserva::ESTADO_CONFIRMADA, $this->haceDias(4, '19:05'), [
            $this->titular('sofia'),
            $this->acompanante('42000222', 'Bruno', 'Herrera', '1991-04-11'),
        ]);

        // Con certificado y a más de 20 días: se puede modificar con el CU 10 (notifica a sus clientes)
        $salida = $this->salida('tronador', $this->dia(26), '07:00:00', 8, 290, 'elena', ['julieta'], ['crampones', 'casco']);
        $paquete = $this->paquete($salida, 'Tronador con refugio', ['seguro'], 'meiling');
        $pendiente = [
            'estado' => CertificadoMedico::ESTADO_PENDIENTE_DE_VERIFICACION,
            'emision_en_archivo' => $this->haceDias(1, '00:00'),
        ];
        $this->reserva('valentina', $paquete, Reserva::ESTADO_PENDIENTE, $this->haceDias(1, '12:00'), [$this->titular('valentina', $pendiente)]);
        $this->reserva('diego', $paquete, Reserva::ESTADO_PENDIENTE, $this->haceDias(1, '22:40'), [$this->titular('diego', $pendiente)]);

        // Un paquete cancelado (CU 6): la reserva muestra el aviso de cancelación
        $salida = $this->salida('esmeralda', $this->dia(27), '09:30:00', 15, 60, 'rocio', [], []);
        $this->paquete($salida, 'Esmeralda esencial', ['almuerzo']);
        $paquete = $this->paquete($salida, 'Esmeralda con fotos', ['fotos']);
        $this->reserva('ana', $paquete, Reserva::ESTADO_CANCELADA, $this->haceDias(3, '11:30'), [$this->titular('ana')],
            motivo: 'Cancelación del paquete: el servicio de fotografía no está disponible en esa fecha.');
        $paquete->update(['estado' => Paquete::ESTADO_CANCELADO]);

        // Corrección 9: para cancelar en la demo (CU 11). Laguna Esmeralda tiene otras salidas con lugar,
        // así sus reservas quedan "Pendiente de reubicación": la del día 16 (“Esmeralda con traslado”,
        // USD 5 más por persona) y la del día 27 (“Esmeralda esencial”, USD 5 menos por persona).
        $salida = $this->salida('esmeralda', $this->dia(9), '09:30:00', 12, 65, 'elena', [], []);
        $paquete = $this->paquete($salida, 'Esmeralda clásico', ['almuerzo']);
        $this->reserva('juan', $paquete, Reserva::ESTADO_CONFIRMADA, $this->haceDias(2, '16:40'), [
            $this->titular('juan'),
            $this->acompanante('41000111', 'Laura', 'Pérez', '1992-07-20'),
        ], alquiler: ['bastones' => 2]);
        $this->reserva('valentina', $paquete, Reserva::ESTADO_CONFIRMADA, $this->haceDias(1, '11:25'), [$this->titular('valentina')]);

        // Sin reservas: se puede modificar o cancelar sin afectar a nadie (con certificado, a más de 20 días)
        $salida = $this->salida('aconcagua', $this->dia(34), '06:00:00', 6, 620, 'rocio', ['nicolas'], ['bolsa', 'mochila']);
        $this->paquete($salida, 'Plaza de Mulas con base', ['seguro', 'traslado'], 'mulas');
        $this->paquete($salida, 'Plaza de Mulas sin alojamiento', ['seguro']);

        // Sin paquetes: lista para registrar uno con el CU 5
        $this->salida('frey', $this->dia(41), '08:00:00', 10, 120, 'pedro', [], ['bolsa']);
    }

    /**
     * Corrección 3: una salida con certificado que empieza a las 10 hs de cargado el seeder, ya pasado el
     * límite de verificación (12 hs). Lo resuelve el scheduler (reservas:cancelar-vencidas) al minuto.
     */
    private function crearSalidaAlLimiteDeVerificacion(): void
    {
        $inicio = now()->addHours(10)->startOfMinute();
        $salida = $this->salida('lanin', $inicio->toDateString(), $inicio->format('H:i:s'), 8, 270, 'tomas', ['julieta'], ['crampones', 'casco']);
        $paquete = $this->paquete($salida, 'Lanín inmediato', ['seguro'], 'lanin');

        // Cargó el certificado a tiempo y no se verificó: no se cancela, se verifica en la salida
        // y le llega el mail "Tu lugar está asegurado"
        $this->reserva('ana', $paquete, Reserva::ESTADO_PENDIENTE, $this->haceDias(6, '10:30'), [
            $this->titular('ana', [
                'estado' => CertificadoMedico::ESTADO_PENDIENTE_DE_VERIFICACION,
                'emision_en_archivo' => $this->haceDias(7, '00:00'),
            ]),
        ]);

        // Nunca cargó el certificado: el scheduler la cancela (RF-17) y le avisa
        $this->reserva('diego', $paquete, Reserva::ESTADO_PENDIENTE, $this->haceDias(5, '17:10'), [$this->titular('diego')]);
    }

    /** Corrección 9 con certificado médico, y una reserva que ya está pendiente de reubicación. */
    private function crearReubicaciones(): void
    {
        // Alternativa a 22 días, con el mismo precio que la que se cancela y que la del día 26
        $salida = $this->salida('tronador', $this->dia(22), '07:00:00', 8, 290, 'rocio', [], ['crampones', 'casco']);
        $paquete = $this->paquete($salida, 'Tronador clásico', ['seguro'], 'meiling');
        // Certificado emitido hace 20 días: vence antes de la salida, así que al verificarlo (CU 19, 7.1)
        // con esa fecha queda inválido por vigencia
        $this->reserva('martin', $paquete, Reserva::ESTADO_PENDIENTE, $this->haceDias(4, '20:40'), [
            $this->titular('martin', [
                'estado' => CertificadoMedico::ESTADO_PENDIENTE_DE_VERIFICACION,
                'emision_en_archivo' => $this->haceDias(20, '00:00'),
            ]),
        ]);

        // Para cancelar en la demo (CU 11). Los dos certificados cubren esta salida (días 10 a 12)
        $salida = $this->salida('tronador', $this->dia(10), '07:00:00', 8, 290, 'tomas', [], ['crampones', 'casco']);
        $paquete = $this->paquete($salida, 'Tronador anticipado', ['seguro'], 'meiling');
        // Emitido ayer: vence el día 29 y también cubre las alternativas -> "Confirmada"
        $this->reserva('camila', $paquete, Reserva::ESTADO_CONFIRMADA, $this->haceDias(1, '09:45'), [
            $this->titular('camila', ['estado' => CertificadoMedico::ESTADO_VALIDO, 'emision' => $this->haceDias(1, '00:00')]),
        ]);
        // Emitido hace 15 días: vence el día 15 y no las cubre -> certificado inválido y "Pendiente"
        $this->reserva('sofia', $paquete, Reserva::ESTADO_CONFIRMADA, $this->haceDias(14, '18:20'), [
            $this->titular('sofia', ['estado' => CertificadoMedico::ESTADO_VALIDO, 'emision' => $this->haceDias(15, '00:00')]),
        ]);

        // Salida cancelada ayer: a Lucas le quedan 2 de los 3 días para reubicarse en la del día 13, por el
        // mismo importe (“Tres esencial”) o con diferencia a pagar (“Tres con traslado”), o pedir el reembolso
        $motivo = 'Derrumbe en el tramo final del sendero.';
        $salida = $this->salida('tres', $this->dia(7), '07:30:00', 12, 95, 'rocio', [], []);
        $paquete = $this->paquete($salida, 'Tres de la semana', ['almuerzo']);
        $reserva = $this->reserva('lucas', $paquete, Reserva::ESTADO_PENDIENTE_REUBICACION, $this->haceDias(8, '12:15'), [$this->titular('lucas')], motivo: $motivo);
        $reserva->update(['fecha_hora_vencimiento' => now()->subDay()->addDays(Reserva::DIAS_PLAZO_REUBICACION)]);
        $salida->cancelar($motivo);
    }

    // ---------- Ayudas ----------

    /** Fecha a tantos días de hoy (negativo: en el pasado), como 'Y-m-d'. */
    private function dia(int $dias): string
    {
        return $this->hoy->copy()->addDays($dias)->toDateString();
    }

    /** Fecha y hora de hace tantos días (registro de reservas de las salidas próximas). */
    private function haceDias(int $dias, string $hora): string
    {
        return $this->hoy->copy()->subDays($dias)->setTimeFromTimeString($hora)->toDateTimeString();
    }

    /** Fecha y hora tantos días antes de una fecha 'Y-m-d' (registro de reservas de las salidas finalizadas). */
    private function diasAntesDe(string $fecha, int $dias, string $hora): string
    {
        return Carbon::parse($fecha)->subDays($dias)->setTimeFromTimeString($hora)->toDateTimeString();
    }

    /** La fecha de fin sale de la duración de la excursión y el cupo se ajusta al stock (CU 8, RN-07). */
    private function salida(string $excursion, string $inicio, string $hora, int $cupo, float $precioBase, string $guia, array $asistentes, array $equipos): SalidaProgramada
    {
        $unaExcursion = $this->excursiones[$excursion];

        return SalidaProgramada::crear([
            'excursion_id' => $unaExcursion->id,
            'fecha_inicio' => $inicio,
            'fecha_fin' => Carbon::parse($inicio)->addDays($unaExcursion->duracion - 1)->toDateString(),
            'hora_de_salida' => $hora,
            'cupo_maximo' => $cupo,
            'precio_base' => $precioBase,
        ],
            $this->empleados[$guia],
            collect($asistentes)->map(fn ($clave) => $this->empleados[$clave]),
            collect($equipos)->map(fn ($clave) => $this->equipos[$clave]),
        );
    }

    private function finalizar(SalidaProgramada $salida): void
    {
        $salida->update(['estado' => SalidaProgramada::ESTADO_FINALIZADA]);
    }

    /** El precio se calcula con la regla del CU 5 (RN-04). */
    private function paquete(SalidaProgramada $salida, string $nombre, array $servicios, ?string $refugio = null): Paquete
    {
        return Paquete::crear(
            $salida,
            $nombre,
            'Incluye guía, seguimiento durante la excursión y los servicios detallados.',
            new Collection(array_map(fn ($clave) => $this->servicios[$clave], $servicios)),
            $refugio ? $this->refugios[$refugio]->load('convenios') : null,
        );
    }

    /** @param array<string, mixed>|null $certificado */
    private function titular(string $cliente, ?array $certificado = null): array
    {
        $unCliente = $this->clientes[$cliente];

        return $this->acompanante($unCliente->dni, $unCliente->nombre, $unCliente->apellido, $unCliente->fecha_nacimiento->toDateString(), $certificado);
    }

    /** @param array<string, mixed>|null $certificado */
    private function acompanante(string $dni, string $nombre, string $apellido, string $nacimiento, ?array $certificado = null): array
    {
        return compact('dni', 'nombre', 'apellido', 'nacimiento', 'certificado');
    }

    /**
     * Crea la reserva con sus participantes, alquileres y pago, y retiene cupo y camas si sigue ocupándolos.
     *
     * @param array<int, array<string, mixed>> $participantes
     * @param array<string, int> $alquiler
     */
    private function reserva(string $cliente, Paquete $paquete, string $estado, string $registro, array $participantes, array $alquiler = [], string $tipoPago = Pago::TIPO_TOTAL, string $moneda = 'USD', ?string $motivo = null): Reserva
    {
        $esSena = $tipoPago === Pago::TIPO_SENA;

        $reserva = Reserva::create([
            'cliente_id' => $this->clientes[$cliente]->id,
            'paquete_id' => $paquete->id,
            'cantidad_participantes' => count($participantes),
            'fecha_hora_registro' => $registro,
            'estado' => $estado,
            'situacion_de_pago' => $esSena ? Reserva::PAGO_PENDIENTE_DE_PAGO_TOTAL : Reserva::PAGO_COMPLETO,
            'importe_total' => 0,
            'motivo_cancelacion' => $motivo,
            'fecha_hora_vencimiento' => $esSena ? now()->addMinutes(Reserva::MINUTOS_PAGO_TOTAL) : null,
        ]);

        foreach ($alquiler as $equipo => $cantidad) {
            $reserva->equipos_alquilados()->attach($this->equipos[$equipo]->id, ['cantidad' => $cantidad]);
        }

        $reserva->update(['importe_total' => $reserva->calcularImporteTotal()]);

        foreach ($participantes as $datos) {
            $this->participante($reserva, $paquete, $datos, $registro);
        }

        $this->pago($reserva, $tipoPago, $moneda, $registro);

        // Una "Pendiente de reubicación" tampoco ocupa lugar (corrección 9)
        if (! in_array($estado, [Reserva::ESTADO_CANCELADA, Reserva::ESTADO_PENDIENTE_REUBICACION], true)) {
            $this->retenerRecursos($paquete, count($participantes), $estado);
        }

        return $reserva;
    }

    private function participante(Reserva $reserva, Paquete $paquete, array $datos, string $registro): void
    {
        $requiere = $paquete->salidaProgramada->excursion->requiere_certificado_medico;
        $certificado = $datos['certificado'];

        $requisito = Participante::REQUISITO_NO_REQUERIDO;
        if ($requiere) {
            $requisito = ($certificado['estado'] ?? null) === CertificadoMedico::ESTADO_VALIDO
                ? Participante::REQUISITO_CUMPLIDO
                : Participante::REQUISITO_PENDIENTE;
        }

        $participante = Participante::create([
            'reserva_id' => $reserva->id,
            'dni' => $datos['dni'],
            'nombre' => $datos['nombre'],
            'apellido' => $datos['apellido'],
            'fecha_nacimiento' => $datos['nacimiento'],
            'estado_requisito_medico' => $requisito,
        ]);

        if (! empty($certificado)) {
            $this->certificado($participante, $certificado, $registro);
        }
    }

    /** El archivo se guarda en el mismo disco privado que usa el CU 17. */
    private function certificado(Participante $participante, array $datos, string $registro): void
    {
        $ruta = "certificados/entrega-{$participante->id}.pdf";
        $emision = isset($datos['emision']) ? Carbon::parse($datos['emision']) : null;
        // La que se lee en el PDF: en los que faltan verificar, es la que ingresa el Administrativo (CU 19)
        $enArchivo = $emision ?? (isset($datos['emision_en_archivo']) ? Carbon::parse($datos['emision_en_archivo']) : null);

        Storage::put($ruta, Pdf::loadHTML(
            '<h2>Certificado médico de ejemplo</h2>'
            . "<p>Paciente: {$participante->nombre} {$participante->apellido}, DNI {$participante->dni}.</p>"
            . '<p>Apto para actividad física de montaña.</p>'
            . ($enArchivo ? "<p><strong>Fecha de emisión: {$enArchivo->format('d/m/Y')}</strong></p>" : '')
            . '<p><em>Documento ficticio, generado para la demostración de Trekk.</em></p>'
        )->output());

        $participante->certificadoMedico()->create([
            'archivo' => $ruta,
            'estado' => $datos['estado'],
            'fecha_de_carga' => $registro,
            'fecha_emision' => $emision,
            'fecha_de_vencimiento' => $emision?->copy()->addDays(CertificadoMedico::DIAS_DE_VIGENCIA),
            'motivo_de_invalidez' => $datos['motivo'] ?? null,
        ]);
    }

    private function pago(Reserva $reserva, string $tipoPago, string $moneda, string $fecha): void
    {
        $importe = (float) $reserva->importe_total;
        $monto = $tipoPago === Pago::TIPO_SENA ? round($importe * Reserva::PORCENTAJE_SENA, 2) : $importe;

        Pago::create([
            'reserva_id' => $reserva->id,
            'monto' => $moneda === 'ARS' ? $monto * 1500 : $monto,
            'moneda' => $moneda,
            'medio_pago' => $moneda === 'ARS' ? 'Mercado Pago' : 'Tarjeta de crédito',
            'fecha_hora_pago' => $fecha,
            'tipo_pago' => $tipoPago,
            'resultado_transaccion' => Pago::RESULTADO_APROBADA,
        ]);
    }

    /** Las salidas finalizadas ya devolvieron las camas a los convenios (RF Finalizar). */
    private function retenerRecursos(Paquete $paquete, int $cantidad, string $estado): void
    {
        $salida = $paquete->salidaProgramada;
        $salida->retenerCupo($cantidad);

        if ($paquete->refugio && $estado !== Reserva::ESTADO_REALIZADA) {
            $paquete->refugio->retenerCamas($salida->fecha_inicio, $salida->fecha_fin, $cantidad);
        }
    }

    /** CU 20: la salida y el paquete se califican por separado, cada uno con su comentario opcional. */
    private function conformidad(Reserva $reserva, int $valoracionSalida, ?string $comentarioSalida, int $valoracionPaquete, ?string $comentarioPaquete): void
    {
        $conformidad = new Conformidad([
            'reserva_id' => $reserva->id,
            'valoracion_salida' => $valoracionSalida,
            'comentario_salida' => $comentarioSalida,
            'valoracion_paquete' => $valoracionPaquete,
            'comentario_paquete' => $comentarioPaquete,
        ]);

        // Registrada entre 1 y 3 días después de terminar la salida (es la fecha que muestra el reporte)
        $conformidad->created_at = $reserva->paquete->salidaProgramada->fecha_fin->copy()
            ->addDays(1 + $reserva->id % 3)->setTime(20, 15);
        $conformidad->save();
    }
}
