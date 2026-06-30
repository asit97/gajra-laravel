<?php

/*
|--------------------------------------------------------------------------
| Application Constants (rebuilt for local dev, 17 Apr 2026)
|--------------------------------------------------------------------------
|
| The original config/constants.php was missing from the delivered zip
| (it's usually gitignored). Without it, config('constants.customer_roles')
| returns null, and every call like whereIn('id', null) throws a TypeError.
|
| That TypeError was crashing the Visit Report DataTable endpoint for any
| logged-in user (HTTP 500, DataTables "Ajax error" popup).
|
| Safe defaults below:
|  - customer_roles : empty array. The current tenant's `roles` table has no
|    customer-guard roles (Dealer/Retailer/EndUser are all handled via the
|    separate `customers` table, not the Spatie roles table). An empty array
|    means `whereIn('id', [])` matches nothing, i.e. "no customer roles to
|    exclude from the users list" — which is correct for ksb-pr.
|  - kyc_ckeckbox : the KYC checkbox labels shown on dealer-appointment form.
|    A sensible default so the form renders; add/remove items per-tenant.
|  - NO_IMAGE_URL : fallback image path for Spatie media library.
|
| If any tenant later uses customer roles in the Spatie roles table, populate
| customer_roles with those role IDs.
*/

return [

    // Spatie role IDs that represent "customer-like" users to be excluded from
    // employee lists. Empty on ksb-pr.
    'customer_roles' => [],

    // Labels for the KYC verification checkboxes on the dealer appointment
    // KYC form. Tune per tenant as needed.
    'kyc_ckeckbox' => [
        'GST Certificate verified',
        'PAN Card verified',
        'Bank Proof / Cancelled Cheque verified',
        'Shop Photo verified',
        'Owner Photo verified',
        'Address verified',
    ],

    // Fallback placeholder image used when a media library asset is missing.
    // Path is relative to /public. Swap in your own placeholder if desired.
    'NO_IMAGE_URL' => 'assets/img/no-image.png',

];
