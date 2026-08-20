<?php

$parseIds = function ($value) {
    $ids = preg_split('/\s*,\s*/', (string)$value, -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
        return $id > 0;
    })));
};

return [
    'subscription_enabled' => filter_var(
        env('NOWHERE_SUBSCRIPTION_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),
    'subscription_node_ids' => $parseIds(
        env('NOWHERE_SUBSCRIPTION_NODE_IDS', env('NOWHERE_SUBSCRIPTION_NODE_ID', ''))
    ),
    'subscription_test_user_ids' => $parseIds(
        env('NOWHERE_SUBSCRIPTION_TEST_USER_IDS', '')
    ),
    'user_port_base' => (int)env('NOWHERE_USER_PORT_BASE', 32400),
    'user_key_secret_file' => (string)env(
        'NOWHERE_USER_KEY_SECRET_FILE',
        storage_path('app/private/nowhere-user-key-secret')
    ),
    'user_key_context' => (string)env(
        'NOWHERE_USER_KEY_CONTEXT',
        'xiaov2b-nowhere-v1:'
    ),
];
