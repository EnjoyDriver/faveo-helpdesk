<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class WhatsAppService
{
    public function send(string $phone, string $message, ?string $deviceId = null): bool
    {
        $baseUrl = rtrim(config('whatsapp.base_url'), '/');
        $deviceId = $deviceId ?: config('whatsapp.device_id');
        try {
            $response = Http::timeout(10)
                ->post("{$baseUrl}/whatsapp/send", [
                    'phone' => $phone,
                    'message' => $message,
                    'deviceId' => $deviceId,
                ]);

            // The gateway answers 200 with {"success": false} when sending fails.
            if ($response->successful() && $response->json('success') === true) {
                return true;
            }

            \Log::error('WhatsApp gateway rejected message', [
                'to'     => '...'.substr($phone, -4),
                'status' => $response->status(),
                'error'  => mb_substr((string) ($response->json('error') ?? $response->body()), 0, 300),
            ]);

            return false;
        } catch (\Exception $e) {
            \Log::error('WhatsApp send failed: ' . $e->getMessage());
            return false;
        }
    }
}