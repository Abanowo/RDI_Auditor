<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Aviso de complementos de pago (REP) con TXT generado que no se han timbrado.
 * Lo manda el comando rep:avisar-sin-timbrar.
 */
class RepSinTimbrarMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array Un renglón por REP pendiente (sucursal, cliente, referencias, TXT, etc.) */
    public $renglones;

    public function __construct($renglones)
    {
        $this->renglones = collect($renglones)->values()->all();
    }

    public function build()
    {
        $total = count($this->renglones);

        return $this->from('info@intactics.com', 'Intactics')
            ->subject("Complementos de pago sin timbrar ({$total})")
            ->view('rep_sin_timbrar')
            ->with([
                'renglones' => $this->renglones,
            ]);
    }
}