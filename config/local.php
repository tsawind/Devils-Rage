<?php

declare(strict_types=1);

/*
| 1 Jan 2027: the mapper running on a pilot's own PC, started by the desktop app, with no server
| behind it. One account (everybody on that PC), no EVE login needed, only reachable from that PC.
*/
return [
    'enabled' => (bool) env('LOCAL_MAPPER', false),

    // Made by the app at every start; only who knows it gets in.
    'key' => (string) env('LOCAL_MAPPER_KEY', ''),

    // Where the browser finds the websocket (the bundle is built without an address).
    'reverb_port' => (int) env('LOCAL_MAPPER_REVERB_PORT', 0),
];
