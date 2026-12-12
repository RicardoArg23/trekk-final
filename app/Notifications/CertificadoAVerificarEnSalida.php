<?php

namespace App\Notifications;

use App\Models\Participante;
use App\Models\Reserva;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * RF Notificar eventualidades - Certificado médico sin verificar al llegar el límite (12 horas
 * antes de la salida): el cliente lo cargó a tiempo, así que no se perjudica. Su lugar está
 * asegurado y el certificado se verifica en el punto de encuentro. Uno solo por reserva.
 */
class CertificadoAVerificarEnSalida extends NotificacionAlCliente
{
    /** @var list<string> Nombre y apellido de los participantes con el certificado sin verificar */
    public array $participantes;

    public function __construct(Reserva $reserva)
    {
        parent::__construct($reserva);

        $this->participantes = $reserva->participantesConRequisitoPendiente()
            ->filter(fn (Participante $participante) => $participante->tieneCertificadoPorVerificar())
            ->map(fn (Participante $participante) => $participante->nombre.' '.$participante->apellido)
            ->values()
            ->all();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $salida = $this->salida();
        $varios = count($this->participantes) > 1;
        $nombres = collect($this->participantes)->join(', ', ' y ');

        $mensaje = $this->mensaje('Tu lugar está asegurado - reserva #'.$this->reserva->id)
            ->line($varios
                ? "No llegamos a verificar los certificados de {$nombres}. Tu lugar está asegurado: llevá los certificados originales al punto de encuentro, que los verificamos ahí."
                : "No llegamos a verificar el certificado de {$nombres}. Tu lugar está asegurado: llevá el certificado original al punto de encuentro, que lo verificamos ahí.")
            ->line('Salida: '.$this->descripcionSalida($salida).'.');

        if ($salida->excursion->punto_de_encuentro) {
            $mensaje->line('Punto de encuentro: '.$salida->excursion->punto_de_encuentro.'.');
        }

        return $mensaje;
    }
}
