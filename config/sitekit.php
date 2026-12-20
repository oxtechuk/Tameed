<?php

$versionFile = base_path('VERSION');

return [

    /*
    |--------------------------------------------------------------------------
    | Sitekit Core Version
    |--------------------------------------------------------------------------
    |
    | Read from the VERSION file at the project root. The release workflow in
    | the base (upstream) repository bumps this file and tags the release,
    | so client repositories pick up the new version when they merge it.
    |
    */

    'version' => is_file($versionFile) ? (trim((string) file_get_contents($versionFile)) ?: '1.0.0') : '1.0.0',

    /*
    |--------------------------------------------------------------------------
    | Edition
    |--------------------------------------------------------------------------
    |
    | "standard" or "enterprise". Set per client on the server (.env), never
    | from the admin panel. Enterprise unlocks paid features such as the AI
    | assistant's forecasts and downloadable PDF reports.
    |
    */

    'edition' => env('SITEKIT_EDITION', 'standard'),

    /*
    |--------------------------------------------------------------------------
    | Update Channel
    |--------------------------------------------------------------------------
    |
    | "stable" only offers normal GitHub releases. "beta" also offers
    | pre-releases (tags such as v1.3.0-beta.1).
    |
    */

    'update_channel' => env('SITEKIT_UPDATE_CHANNEL', 'stable'),

    /*
    |--------------------------------------------------------------------------
    | Update Manifest URL (legacy)
    |--------------------------------------------------------------------------
    |
    | Optional JSON manifest ({"version": "x.y.z", "changelog": "..."}). Only
    | used when no GitHub upstream repository is configured.
    |
    */

    'manifest_url' => env('SITEKIT_MANIFEST_URL'),

    /*
    |--------------------------------------------------------------------------
    | GitHub Update Source
    |--------------------------------------------------------------------------
    |
    | upstream_repo  The base Sitekit repository ("owner/repo") that publishes releases.
    | client_repo    This client's own repository ("owner/repo"). Installing an update
    |                dispatches the "update_workflow" GitHub Action in this repository,
    |                which merges the upstream release, runs the tests and deploys to the VPS.
    | token          Fine-grained token: "Contents: read" on the upstream repo and
    |                "Actions: read and write" on the client repo.
    |
    */

    'github' => [
        'api_url' => env('SITEKIT_GITHUB_API_URL', 'https://api.github.com'),
        'upstream_repo' => env('SITEKIT_UPSTREAM_REPO'),
        'client_repo' => env('SITEKIT_CLIENT_REPO'),
        'client_branch' => env('SITEKIT_CLIENT_BRANCH', 'main'),
        'token' => env('SITEKIT_GITHUB_TOKEN'),
        'update_workflow' => env('SITEKIT_UPDATE_WORKFLOW', 'sitekit-update.yml'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Module Marketplace
    |--------------------------------------------------------------------------
    |
    | Paid / optional modules (module.json "distribution": "marketplace") are not
    | shipped with the core release: each client downloads them from the base
    | Tameed project on demand ("Download & install" on /admin/modules).
    |
    | serve        true only on the base (upstream) project: it publishes its own
    |              app/Modules as zip packages at /api/v1/marketplace/* for valid licenses.
    | url          the base project's URL, used by client projects (https://...).
    | license_key  this client's key, issued on the base project with
    |              "php artisan sitekit:license:issue".
    |
    */

    'marketplace' => [
        'serve' => (bool) env('SITEKIT_MARKETPLACE_SERVE', false),
        'url' => env('SITEKIT_MARKETPLACE_URL'),
        'license_key' => env('SITEKIT_LICENSE_KEY'),
        'timeout' => (int) env('SITEKIT_MARKETPLACE_TIMEOUT', 60),
        'catalog_ttl' => (int) env('SITEKIT_MARKETPLACE_CATALOG_TTL', 600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Update Check Cache
    |--------------------------------------------------------------------------
    |
    | How long (seconds) the last update check is reused by the dashboard.
    | The scheduler refreshes it daily; "Check now" refreshes it on demand.
    |
    */

    'update_check_ttl' => (int) env('SITEKIT_UPDATE_CHECK_TTL', 21600),

    /*
    |--------------------------------------------------------------------------
    | Project Storefront (external static frontend)
    |--------------------------------------------------------------------------
    |
    | A project-specific frontend (React/Vite, built separately) that replaces
    | the bundled store SPA. Laravel keeps rendering resources/views/app.blade.php
    | (SEO meta, JSON-LD, pixels, custom scripts) and injects the storefront's
    | built assets from "public_path"/index.html instead of the bundled store.
    |
    | path         source folder of the frontend (has its own package.json)
    | public_path  where "sitekit:storefront:build" publishes dist/ (served as /storefront/)
    |
    */

    'storefront' => [
        'enabled' => (bool) env('SITEKIT_STOREFRONT_ENABLED', false),
        'path' => env('SITEKIT_STOREFRONT_PATH', resource_path('storefront')),
        'public_path' => env('SITEKIT_STOREFRONT_PUBLIC_PATH', public_path('storefront')),
        'build_command' => env('SITEKIT_STOREFRONT_BUILD_COMMAND', 'npm run build'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Deploy / Webhook Secret
    |--------------------------------------------------------------------------
    |
    | Shared secret used to sign (HMAC-SHA256) webhooks between GitHub Actions
    | and this instance: release notifications and deployment progress callbacks.
    |
    */

    'deploy_secret' => env('SITEKIT_DEPLOY_SECRET'),

];
