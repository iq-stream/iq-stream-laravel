<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Server
    |--------------------------------------------------------------------------
    |
    | The address your backend reaches the IQ-Stream server on, and the one
    | browsers reach it on when that is another address, such as a public
    | hostname in front of a server your backend reaches on a private network.
    |
    */

    'url' => env('IQ_STREAM_URL'),

    'public_url' => env('IQ_STREAM_PUBLIC_URL'),

    /*
    |--------------------------------------------------------------------------
    | App credentials
    |--------------------------------------------------------------------------
    |
    | The key and secret of your app on the server. The secret stays on your
    | backend: browsers get a ticket that lets them read one answer.
    |
    */

    'app_key' => env('IQ_STREAM_APP_KEY'),

    'app_secret' => env('IQ_STREAM_APP_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Other channels
    |--------------------------------------------------------------------------
    |
    | The broadcast connection that keeps every channel that is not an
    | IQ-Stream stream, such as "reverb" or "pusher", so your notifications,
    | chats and presence channels go on as before. Leave it empty when your
    | app broadcasts nothing else.
    |
    */

    'fallback' => env('IQ_STREAM_BROADCAST_FALLBACK'),

    /*
    |--------------------------------------------------------------------------
    | Advanced
    |--------------------------------------------------------------------------
    |
    | "ca_file": the certificate authority of a server behind your company's
    | own certificates. "min_open": the seconds a short answer waits before it
    | closes, so that a browser that subscribes just after it still gets it.
    |
    */

    'ca_file' => env('IQ_STREAM_CA_FILE'),

    'min_open' => (float) env('IQ_STREAM_MIN_OPEN', 3.0),

];
