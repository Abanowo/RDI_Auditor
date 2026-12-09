<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class ComplementoPagoMail extends Mailable
{
    use Queueable, SerializesModels;

    public $ingreso;
    public $datosCorreo;
    public $pdfData;
    public $xmlData;
    public $nombrePdf;
    public $nombreXml;

    public function __construct($ingreso, $datosCorreo, $pdfData = null, $xmlData = null, $nombrePdf = null, $nombreXml = null)
    {
        $this->ingreso = $ingreso;
        $this->datosCorreo = $datosCorreo;
        $this->pdfData = $pdfData;
        $this->xmlData = $xmlData;
        $this->nombrePdf = $nombrePdf;
        $this->nombreXml = $nombreXml;
    }

    public function build()
    {
        // Tomamos el nombre y el correo real del remitente
        $nombreRemitente = $this->datosCorreo['nombreUsuarioDebug'] ?? 'InTactics';
        $emailRemitente  = $this->datosCorreo['emailUsuario'] ?? 'no-reply@intactics.com';

        // Iniciamos el correo dinámico
        $correo = $this->from($emailRemitente, $nombreRemitente)
                       ->subject("Complemento de Pago - {$this->datosCorreo['nombreCliente']}")
                       ->view('cuerpo_correo_complemento_pago')
                       ->with($this->datosCorreo);

        $folioStr = $this->datosCorreo['folioDocumento'] ?? 'CFDI';

        if ($this->pdfData) {
            $correo->attachData($this->pdfData, $this->nombreAdjunto($this->nombrePdf, "Complemento_{$folioStr}", 'pdf'), [
                'mime' => 'application/pdf',
            ]);
        }

        if ($this->xmlData) {
            $correo->attachData($this->xmlData, $this->nombreAdjunto($this->nombreXml, "Complemento_{$folioStr}", 'xml'), [
                'mime' => 'application/xml',
            ]);
        }

        return $correo;
    }

    /**
     * Nombre original con el que se guardó el archivo (sin carpeta); si no hay, el nombre de respaldo.
     * Se asegura de que termine en la extensión correcta.
     */
    private function nombreAdjunto(?string $nombreOriginal, string $respaldo, string $extension): string
    {
        $nombre = trim(basename(str_replace('\\', '/', (string) $nombreOriginal)));

        if ($nombre === '') {
            $nombre = $respaldo;
        }

        if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== $extension) {
            $nombre .= '.' . $extension;
        }

        return $nombre;
    }
}