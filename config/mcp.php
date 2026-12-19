<?php

declare(strict_types=1);

/*
 * Only the laravel/mcp settings this application overrides; every other key keeps the package default
 * (vendor/laravel/mcp/config/mcp.php), merged in by its service provider.
 *
 * authorization_server: the OAuth issuer advertised in both metadata documents. Pinned to APP_URL rather
 * than taken from the request, so the issuer a client checks never depends on a Host header.
 *
 * Which redirects a client may register is decided by ValidateMcpClientRegistration
 * (custom.mcp.oauth.redirect_domains); the package's own `redirect_domains` stays at its permissive
 * default so the two never disagree.
 *
 * allowed_origins: '*' hands the origin decision to EnsureMcpToken (custom.mcp.allowed_origins), the one
 * place it is configured. The package's ValidateOrigin sits only on the routes Mcp::web() registers, and
 * every one of them is inside the routes/ai.php group whose EnsureMcpToken runs first and refuses any
 * origin not listed, localhost included. The package check is the weaker of the two (it always lets
 * localhost through), so a second copy of the list here would add nothing but a way for them to disagree.
 */
return [

    'authorization_server' => rtrim((string) env('APP_URL', 'http://localhost'), '/'),

    'allowed_origins' => ['*'],

];
