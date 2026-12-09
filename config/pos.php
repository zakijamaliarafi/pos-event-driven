<?php

return [
    'currency' => env('POS_CURRENCY', 'IDR'),
    'unpaid_reservation_minutes' => 15,
    'domain_queue' => env('POS_DOMAIN_QUEUE', 'domain'),
    'domain_inventory_queue' => env('POS_DOMAIN_INVENTORY_QUEUE'),
    'domain_max_delivery_cycles' => 3,
    'domain_recovery_delays' => [60, 300],
    'broadcast_queue' => env('POS_BROADCAST_QUEUE', 'default'),
    'broadcast_inventory_queue' => env('POS_BROADCAST_INVENTORY_QUEUE'),
    'fast_outbox_dispatch' => (bool) env('POS_FAST_OUTBOX_DISPATCH', env('QUEUE_CONNECTION') === 'redis'),
];
