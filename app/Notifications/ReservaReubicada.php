<?php

namespace App\Notifications;

use App\Models\Reserva;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * RF Notificar eventualidades - El cliente pasó su reserva a otra salida (corrección 9): nueva salida,
 * diferencia de precio (a pagar o a reintegrar), equipamiento quitado y certificados a recargar.
 */
class ReservaReubicada extends NotificacionAlCliente
{
    /** @param list<string> $detalle Las mismas líneas que se muestran en pantalla (Reserva::detalleDeReubicacion) */
    public function __construct(Reserva $reserva, public array $detalle)
    {
        parent::__construct($reserva);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mensaje = $this->mensaje('Cambiaste de salida - reserva #' . $this->reserva->id);

        foreach ($this->detalle as $linea) {
            $mensaje->line($linea);
        }

        return $mensaje;
    }
}
