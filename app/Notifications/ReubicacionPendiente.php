<?php

namespace App\Notifications;

use App\Models\Reserva;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * RF Notificar eventualidades - Cancelación de la salida con alternativa (CU 11, corrección 9):
 * la salida se canceló, con su motivo, y el cliente tiene un plazo para elegir otra salida de la
 * misma excursión o pedir el reembolso del 100%.
 * Los datos se toman al crearla: el correo sale por la cola y el cliente puede reubicarse antes.
 */
class ReubicacionPendiente extends NotificacionAlCliente
{
    public string $salidaCancelada;
    public string $motivo;
    public string $vencimiento;

    public function __construct(Reserva $reserva)
    {
        parent::__construct($reserva);

        $this->salidaCancelada = $this->descripcionSalida($reserva->getSalidaProgramada());
        $this->motivo = (string) $reserva->motivo_cancelacion;
        $this->vencimiento = $reserva->fecha_hora_vencimiento->format('d/m/Y H:i');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $id = $this->reserva->id;
        $dias = Reserva::DIAS_PLAZO_REUBICACION;

        return $this->mensaje("La salida de tu reserva #{$id} fue cancelada: elegí otra salida")
            ->line("La empresa canceló la salida {$this->salidaCancelada}.")
            ->line('Motivo: ' . $this->motivo)
            ->line("Hay otras salidas de la misma excursión con lugar para tu grupo. Tenés {$dias} días, hasta el "
                . "{$this->vencimiento} hs, para elegir una desde Mis reservas (botón “Reubicar”) o pedir el "
                . 'reembolso del 100% de lo abonado.')
            ->line('Si no elegís en ese plazo, la reserva se cancela y te corresponde el reembolso del 100%.')
            ->action('Ir a Mis reservas', route('reservas.listar'));
    }
}
