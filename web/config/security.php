<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Content Security Policy
    |--------------------------------------------------------------------------
    |
    | A Content-Security-Policy lets pages run only OpenQDA's own scripts, so a
    | script hidden in a document or in content from a collaborator never
    | runs. It is on in the laptop edition. On a server, turn it on with
    | SECURITY_CSP=true once the WebSocket (Reverb) and any other hosts the
    | installation uses are listed in SECURITY_CSP_CONNECT (space separated,
    | for example "wss://ws.example.org").
    |
    | Unset (null): follows the laptop edition (desktop.enabled).
    |
    */

    'csp' => env('SECURITY_CSP'),

    'csp_connect' => env('SECURITY_CSP_CONNECT', ''),

];
