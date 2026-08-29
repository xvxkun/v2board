<?php

$testUserIds = preg_split(
    '/\s*,\s*/',
    (string)env('NOWHERE_SUBSCRIPTION_TEST_USER_IDS', ''),
    -1,
    PREG_SPLIT_NO_EMPTY
);

$nodeIds = preg_split(
    '/\s*,\s*/',
    (string)env(
        'NOWHERE_SUBSCRIPTION_NODE_IDS',
        (string)env('NOWHERE_SUBSCRIPTION_NODE_ID', '')
    ),
    -1,
    PREG_SPLIT_NO_EMPTY
);

return [
    'subscription_enabled' => filter_var(
        env('NOWHERE_SUBSCRIPTION_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),
    'subscription_node_id' => (int)env('NOWHERE_SUBSCRIPTION_NODE_ID', 0),
    'subscription_node_ids' => array_values(array_unique(array_filter(
        array_map('intval', $nodeIds),
        function ($id) {
            return $id > 0;
        }
    ))),
    'subscription_test_user_ids' => array_values(array_filter(
        array_map('intval', $testUserIds),
        function ($id) {
            return $id > 0;
        }
    )),
    'user_port_base' => (int)env('NOWHERE_USER_PORT_BASE', 32400),
    'user_key_secret_file' => (string)env(
        'NOWHERE_USER_KEY_SECRET_FILE',
        storage_path('app/private/nowhere-user-key-secret')
    ),
];
