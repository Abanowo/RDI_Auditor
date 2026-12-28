<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class GeminiAuditorService
{
    // En el plan gratuito conviene limitar a 10 MB para evitar timeouts y ahorrar cuota
    private const MAX_INLINE_BYTES = 10 * 1024 * 1024;

    public function extraerDatosDocumento(string $binario, string $mimeType): ?array
    {
        $apiKey = config('services.gemini.api_key');
        $model  = config('services.gemini.model', 'gemini-2.5-flash-lite');

        if (! $apiKey || strlen($binario) > self::MAX_INLINE_BYTES) {
            return null;
        }

        // Control de velocidad: máximo 12 peticiones por minuto para no saturar el Free Tier
        while (RateLimiter::tooManyAttempts('gemini-free-tier', 12)) {
            sleep(5);
        }
        RateLimiter::hit('gemini-free-tier', 60);

        $prompt = <<<'PROMPT'
            Analiza este documento aduanero, comercial o logístico (pedimento mexicano, pedimento simplificado, DODA, COVE, MVE, factura comercial, certificado de origen T-MEC, Bill of Lading, revalidación naviera, recibo de terminal, US Customs Entry / CBP 7501, EEI, manifiesto o comprobante de pago de derechos).
            Extrae con exactitud:
            1. pedimentos: Únicamente números de pedimento aduanal mexicano (15 dígitos como "26 47 3456 6004477" o consecutivos de 7 dígitos). NO incluyas números de US Entry, Bill of Lading, contenedores, COVE, facturas ni importes.
            2. rfcs: Todos los RFC mexicanos presentes (12 caracteres para personas morales o 13 para físicas).
            3. razones_sociales: Todos los nombres de empresas, proveedores, laboratorios, terminales o transportistas que aparezcan en el encabezado, logotipo o cuerpo del documento (Emisor, Proveedor, Facturador, Importador, Exportador, Consignee, Notify Party, Receptor o Cliente).
            4. tipo_documento: Ej. "Pedimento", "Pedimento Simplificado", "DODA", "COVE", "MVE", "Factura Comercial", "Certificado de Origen", "Bill of Lading", "Revalidación", "Recibo Terminal", "US Entry", "EEI", "Manifiesto", "Comprobante de Pago de Derechos", "Otro".
            5. es_pago_derechos: true solo si es un comprobante bancario o línea de captura de pago de derechos aduaneros mexicanos ("Llave de Pago", línea de captura o sello bancario).
        PROMPT;

        $payload = [
            'contents' => [[
                'parts' => [
                    [
                        'inline_data' => [
                            'mime_type' => $mimeType,
                            'data'      => base64_encode($binario),
                        ],
                    ],
                    ['text' => $prompt],
                ],
            ]],
            'generationConfig' => [
                'temperature'      => 0.0,
                'responseMimeType' => 'application/json',
                'responseSchema'   => [
                    'type'       => 'OBJECT',
                    'properties' => [
                        'pedimentos'       => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'rfcs'             => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'razones_sociales' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'tipo_documento' => [
                            'type' => 'STRING',
                            'enum' => [
                                'Pedimento',
                                'Pedimento Simplificado',
                                'Factura Comercial',
                                'Factura CFDI',
                                'Certificado de Origen',
                                'MVE',
                                'COVE',
                                'DODA',
                                'Carta Protesta',
                                'Carta de Instrucciones',
                                'Comprobante de Pago de Derechos',
                                'Bill of Lading',
                                'Revalidacion',
                                'Recibo Terminal',
                                'Packing List',
                                'Certificado Sanitario',
                                'Carta Porte',
                                'US Entry',
                                'EEI',
                                'Manifiesto',
                                'Prueba de Entrega',
                                'Otro',
                            ],
                        ],
                        'es_pago_derechos' => ['type' => 'BOOLEAN'],
                    ],
                    'required' => ['pedimentos', 'rfcs', 'razones_sociales', 'tipo_documento', 'es_pago_derechos'],
                ],
            ],
        ];

        try {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";

            $response = Http::timeout(45)->post($url, $payload);

            // Si alcanza el límite por minuto (429), espera 60s y reintenta una vez
            if ($response->status() === 429) {
                sleep(60);
                $response = Http::timeout(45)->post($url, $payload);
            }

            if ($response->failed()) {
                Log::warning('Gemini Free Tier HTTP ' . $response->status(), [
                    'body' => $response->body(),
                ]);
                return null;
            }

            $jsonText = data_get($response->json(), 'candidates.0.content.parts.0.text');
            $data     = $jsonText ? json_decode($jsonText, true) : null;

            return is_array($data) ? $data : null;
        } catch (Throwable $e) {
            Log::warning('GeminiAuditorService excepción: ' . $e->getMessage());
            return null;
        }
    }
}
