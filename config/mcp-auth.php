<?php

return [

    /*
     * Connection used when Http::service() is called with no argument. Most services talk to
     * exactly one host, so that call stays the whole API for them.
     */
    'default' => env('MCP_AUTH_CONNECTION', 'default'),

    /*
     * One entry per host this application calls. The package is host-agnostic: nothing here
     * names a particular service, so the same package serves any token-authenticated peer.
     *
     * Add a second entry to talk to another host:
     *
     *     'billing' => [
     *         'url'   => env('BILLING_API_URL'),
     *         'token' => env('BILLING_SERVICE_TOKEN'),
     *     ],
     *
     * then call Http::service('billing').
     */
    'connections' => [

        'default' => [
            /*
             * Include the host's inbound prefix, so a caller writes only the short path:
             * Http::service()->post('/agent/gamma-agent', [...]).
             */
            'url' => env('MCP_AUTH_URL'),

            /*
             * Identifies THIS application to the host. Business data — dealer_id, company_id,
             * the customer's message — belongs in the request payload, never here.
             */
            'token' => env('MCP_AUTH_TOKEN'),
        ],

    ],

    /*
     * Defaults applied to every connection; override per connection with the same keys.
     *
     * An agent turn calls a model and often an inventory service behind it — nine seconds is
     * a normal answer, not a stall.
     */
    'timeout' => (int) env('MCP_AUTH_TIMEOUT', 60),

    'connect_timeout' => (int) env('MCP_AUTH_CONNECT_TIMEOUT', 5),

    /*
     * Zero on purpose. A read timeout does not mean the request failed — the host may have
     * answered after the client stopped listening, and a retry would run the work, and bill
     * it, a second time. Raise it only for endpoints known to be cheap and idempotent.
     */
    'retries' => (int) env('MCP_AUTH_RETRIES', 0),

    'retry_delay' => (int) env('MCP_AUTH_RETRY_DELAY_MS', 200),

];
