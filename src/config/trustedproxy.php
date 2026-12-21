<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

return [

    /*
     * The reverse proxies that may set the X-Forwarded-* headers (spec SEC-11).
     * Laravel's TrustProxies middleware reads this value. Empty = trust no proxy.
     */
    'proxies' => env('TRUSTED_PROXIES') ?: null,

];
