<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Laravel Boost overrides
|--------------------------------------------------------------------------
|
| Only the keys the template overrides; Laravel merges the rest from Boost's
| own config. AGENTS.md is the single source every coding agent reads, and
| CLAUDE.md only imports it. Without this, Boost writes Claude Code's copy of
| its guidelines into CLAUDE.md whenever that file exists, so every Claude
| Code session would load them twice and the two copies could drift.
|
*/

return [

    'agents' => [
        'claude_code' => [
            'guidelines_path' => 'AGENTS.md',
        ],
    ],

];
