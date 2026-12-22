<?php

return [
    'base_url' => env('WHATSAPP_BASE_URL', 'https://socket.enjoy-driving.com.sa'),
    'device_id' => env('WHATSAPP_DEVICE_ID', 'enjoydriving'),

    /*
     * Admins who receive the "ticket created" notification:
     * [{"name": "...", "phone": "9665XXXXXXXX"}], phone in international
     * format without "+". Edit the file to change who is notified.
     */
    'admins_file' => config_path('whatsapp_admins.json'),
];
