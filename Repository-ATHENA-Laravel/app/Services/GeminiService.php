<?php

namespace App\Services;

use Gemini;
use Illuminate\Support\Facades\Http;
use Throwable;
use RuntimeException;

class GeminiService
{
    private const CONNECT_TIMEOUT_SECONDS = 4;
    private const PRIMARY_TIMEOUT_SECONDS = 10;
    private const FALLBACK_TIMEOUT_SECONDS = 6;
    private const MAX_TOTAL_BUDGET_SECONDS = 16;

    /**
     * Calcula el tiempo máximo disponible restante dentro del presupuesto global
     * para impedir que múltiples fallbacks encadenados bloqueen el worker PHP.
     */
    private function remainingBudgetSeconds(float $deadline, int $capSeconds): int
    {
        $remaining = (int) floor($deadline - microtime(true));
        return max(0, min($capSeconds, $remaining));
    }

    /**
     * Envía un historial de mensajes (roles 'user' y 'model') + el nuevo prompt a Gemini 3.1 Flash-Lite.
     *
     * @param array<int, array{role: string, content: string}> $history
     * @param string $newPrompt
     * @param string $systemInstruction
     * @return string
     */
    public function generateChatWithHistory(
        array $history,
        string $newPrompt,
        string $systemInstruction = ''
    ): string {
        $apiKey = config('services.gemini.api_key') ?: env('GEMINI_API_KEY');
        $model = config('services.gemini.model', 'gemini-3.1-flash-lite');

        if (empty($apiKey)) {
            throw new RuntimeException('La clave GEMINI_API_KEY no se encuentra configurada en el archivo de entorno.');
        }

        $deadline = microtime(true) + self::MAX_TOTAL_BUDGET_SECONDS;

        // 1. Transformar el historial cronológico al formato oficial 'contents' de Gemini API
        $contents = [];
        foreach ($history as $msg) {
            $role = ($msg['role'] ?? 'user') === 'model' ? 'model' : 'user';
            $text = trim((string) ($msg['content'] ?? ''));

            if ($text !== '') {
                $contents[] = [
                    'role' => $role,
                    'parts' => [
                        ['text' => $text],
                    ],
                ];
            }
        }

        // 2. Añadir el nuevo prompt del usuario al final
        $contents[] = [
            'role' => 'user',
            'parts' => [
                ['text' => $newPrompt],
            ],
        ];

        $payload = [
            'contents' => $contents,
        ];

        if (!empty(trim($systemInstruction))) {
            $payload['systemInstruction'] = [
                'parts' => [
                    ['text' => trim($systemInstruction)],
                ],
            ];
        }

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . $apiKey;

        try {
            $primaryTimeout = $this->remainingBudgetSeconds($deadline, self::PRIMARY_TIMEOUT_SECONDS);
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(max(3, $primaryTimeout))
                ->withHeaders([
                    'Content-Type' => 'application/json',
                ])
                ->post($url, $payload);

            if ($response->successful()) {
                $data = $response->json();
                $generatedText = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
                if (!empty($generatedText)) {
                    return trim($generatedText);
                }
            }

            // Fallback seguro a generateText respetando el presupuesto restante
            $remaining = $this->remainingBudgetSeconds($deadline, self::FALLBACK_TIMEOUT_SECONDS);
            if ($remaining < 2) {
                throw new RuntimeException('Tiempo máximo de respuesta de Gemini agotado (presupuesto global excedido).', 504);
            }

            $formattedHistory = "";
            foreach ($history as $msg) {
                $speaker = ($msg['role'] ?? 'user') === 'model' ? 'ATHENA' : 'Estudiante';
                $formattedHistory .= "{$speaker}: " . ($msg['content'] ?? '') . "\n";
            }

            $fallbackPrompt = trim($systemInstruction) . "\n\n"
                . ($formattedHistory ? "HISTORIAL RECIENTE DE LA CONVERSACIÓN:\n{$formattedHistory}\n" : "")
                . "MENSAJE ACTUAL DEL ESTUDIANTE:\n\"{$newPrompt}\"\n\n"
                . "RESPUESTA DE ATHENA:";

            return $this->generateText($fallbackPrompt, $deadline);
        } catch (Throwable $e) {
            $cleanMessage = preg_replace('/key=[a-zA-Z0-9_\-]+/', 'key=***HIDDEN***', $e->getMessage());
            if (!empty($apiKey)) {
                $cleanMessage = str_replace($apiKey, '***HIDDEN***', $cleanMessage);
            }

            throw new RuntimeException("Fallo en la comunicación con Gemini: " . $cleanMessage, 500);
        }
    }

    /**
     * Envía un prompt simple a Gemini y retorna el texto generado.
     * Aplica tiempos de espera estrictos (conexión, lectura y presupuesto global) y sanitiza claves API.
     */
    public function generateText(string $prompt, ?float $deadline = null): string
    {
        $apiKey = config('services.gemini.api_key') ?: env('GEMINI_API_KEY');
        $model = config('services.gemini.model', 'gemini-3.1-flash-lite');

        if (empty($apiKey)) {
            throw new RuntimeException('La clave GEMINI_API_KEY no se encuentra configurada en el archivo de entorno.');
        }

        $deadline = $deadline ?? (microtime(true) + self::MAX_TOTAL_BUDGET_SECONDS);

        try {
            $lastStatusCode = null;
            $lastErrorDetail = null;

            // 1. Petición HTTP directa a la API v1beta de Google Generative AI con timeouts estrictos
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . $apiKey;
            $primaryTimeout = $this->remainingBudgetSeconds($deadline, self::PRIMARY_TIMEOUT_SECONDS);
            if ($primaryTimeout < 2) {
                throw new RuntimeException('Presupuesto de tiempo agotado antes de contactar a Gemini API.', 504);
            }

            try {
                $response = Http::connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $primaryTimeout))
                    ->timeout($primaryTimeout)
                    ->withHeaders([
                        'Content-Type' => 'application/json',
                    ])
                    ->post($url, [
                        'contents' => [
                            [
                                'parts' => [
                                    ['text' => $prompt]
                                ]
                            ]
                        ]
                    ]);

                if ($response->successful()) {
                    $data = $response->json();
                    $generatedText = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
                    if ($generatedText) {
                        return trim($generatedText);
                    }
                }

                $lastStatusCode = $response->status();
                $lastErrorDetail = $response->json()['error']['message'] ?? "HTTP {$lastStatusCode}";
            } catch (Throwable $ePrimary) {
                $lastStatusCode = 504;
                $lastErrorDetail = $ePrimary->getMessage();
            }

            // 2. Fallback controlado al SDK oficial google-gemini-php SOLO con cliente Guzzle acotado
            $sdkTimeout = $this->remainingBudgetSeconds($deadline, self::FALLBACK_TIMEOUT_SECONDS);
            if ($sdkTimeout >= 3 && class_exists(Gemini::class) && method_exists(Gemini::class, 'factory') && class_exists(\GuzzleHttp\Client::class)) {
                try {
                    $guzzleClient = new \GuzzleHttp\Client([
                        'connect_timeout' => min(self::CONNECT_TIMEOUT_SECONDS, $sdkTimeout),
                        'timeout' => $sdkTimeout,
                    ]);
                    $client = Gemini::factory()
                        ->withApiKey($apiKey)
                        ->withHttpClient($guzzleClient)
                        ->make();
                    $result = $client->generativeModel($model)->generateContent($prompt);
                    $text = $result->text();
                    if (!empty($text)) {
                        return trim($text);
                    }
                } catch (Throwable $eSdk) {
                    $lastErrorDetail = $eSdk->getMessage();
                }
            }

            // 3. Fallback controlado a modelos alternativos verificados respetando el presupuesto restante
            $fallbackModels = ['gemini-3.1-flash-lite', 'gemini-3.5-flash'];
            foreach ($fallbackModels as $altModel) {
                if ($altModel === $model) continue;

                $altTimeout = $this->remainingBudgetSeconds($deadline, self::FALLBACK_TIMEOUT_SECONDS);
                if ($altTimeout < 2) {
                    break;
                }

                $altUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$altModel}:generateContent?key=" . $apiKey;
                try {
                    $altResponse = Http::connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $altTimeout))
                        ->timeout($altTimeout)
                        ->withHeaders([
                            'Content-Type' => 'application/json',
                        ])
                        ->post($altUrl, [
                            'contents' => [
                                [
                                    'parts' => [
                                        ['text' => $prompt]
                                    ]
                                ]
                            ]
                        ]);

                    if ($altResponse->successful()) {
                        $altData = $altResponse->json();
                        $altGeneratedText = $altData['candidates'][0]['content']['parts'][0]['text'] ?? null;
                        if ($altGeneratedText) {
                            return trim($altGeneratedText);
                        }
                    }

                    $lastStatusCode = $altResponse->status();
                    $lastErrorDetail = $altResponse->json()['error']['message'] ?? "HTTP {$lastStatusCode}";
                } catch (Throwable $eAlt) {
                    $lastErrorDetail = $eAlt->getMessage();
                }
            }

            // 4. Mapeo técnico seguro de códigos de error HTTP de Gemini
            $errorExplanation = match ($lastStatusCode) {
                400 => "Solicitud inválida a Gemini API (HTTP 400).",
                401 => "Clave API no autorizada o inválida (HTTP 401).",
                403 => "Permisos insuficientes o clave suspendida en Gemini API (HTTP 403).",
                404 => "Modelo no encontrado o no soportado en Gemini API (HTTP 404).",
                429 => "Límite de cuota excedido en Gemini API (HTTP 429).",
                503 => "Servicio de Gemini temporalmente saturado por alta demanda (HTTP 503).",
                504 => "Tiempo de espera agotado al contactar Gemini API (HTTP 504).",
                default => "Error en la solicitud a Gemini API (HTTP {$lastStatusCode}). Detalle: {$lastErrorDetail}",
            };

            throw new RuntimeException($errorExplanation, $lastStatusCode ?: 500);

        } catch (Throwable $e) {
            // Sanitización estricta para garantizar que nunca se expongan claves API
            $cleanMessage = preg_replace('/key=[a-zA-Z0-9_\-]+/', 'key=***HIDDEN***', $e->getMessage());
            if (!empty($apiKey)) {
                $cleanMessage = str_replace($apiKey, '***HIDDEN***', $cleanMessage);
            }

            throw new RuntimeException("Fallo en la comunicación con Gemini: " . $cleanMessage, 500);
        }
    }
}
