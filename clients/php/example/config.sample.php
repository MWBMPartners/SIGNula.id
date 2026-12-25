<?php
/**
 * Copy to config.php (never commit it) and fill in. Keep it outside the web root.
 * See ../README.md.
 */

return [
    // Where this example is served, no trailing slash. https only.
    'baseUrl' => 'https://app.example.com',

    // A private folder the web server can write to, OUTSIDE the web root.
    'dataDir' => __DIR__ . '/data',

    // Where SignulaClient.php is
    'library' => __DIR__ . '/../SignulaClient.php',

    // This example's own accounts: user name => password_hash() of the password.
    // Your app already has its own users table; this stands in for it.
    'users' => [],

    'signula' => [
        'issuer'                => 'https://signula.id',
        'clientId'              => 'YOUR_WEBSITE_CLIENT_ID',
        'clientSecret'          => 'YOUR_WEBSITE_CLIENT_SECRET',
        'redirectUri'           => 'https://app.example.com/signula-callback.php',
        'postLogoutRedirectUri' => 'https://app.example.com/index.php',
        'cookieSecret'          => '', // 32+ random characters
        'cacheDir'              => __DIR__ . '/data',

        // The phone app's own (public) client. Leave these out if there is none.
        'appClientId'              => 'YOUR_PHONE_CLIENT_ID',
        'appRedirectUris'          => ['app.example.signin:/callback'],
        'appPostLogoutRedirectUri' => 'app.example.signin:/signed-out',
    ],
];
