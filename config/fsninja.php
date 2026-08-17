<?php

$testUserIds = preg_split(
    '/\s*,\s*/',
    (string)env('FSNINJA_SUBSCRIPTION_TEST_USER_IDS', ''),
    -1,
    PREG_SPLIT_NO_EMPTY
);

return [
    'subscription_enabled' => filter_var(
        env('FSNINJA_SUBSCRIPTION_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),
    'subscription_node_id' => (int)env('FSNINJA_SUBSCRIPTION_NODE_ID', 0),
    'subscription_test_user_ids' => array_values(array_filter(
        array_map('intval', $testUserIds),
        function ($id) {
            return $id > 0;
        }
    )),
    'user_key_secret_file' => (string)env(
        'FSNINJA_USER_KEY_SECRET_FILE',
        '/etc/fsninja/user-key-secret'
    ),
];
