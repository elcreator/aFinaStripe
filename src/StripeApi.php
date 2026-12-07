<?php

namespace Elcreator\aFinaStripe;

/** Pinned Stripe versions. Bump together, after re-verifying the event and API matrix. */
final class StripeApi
{
    /** Stripe API version sent on every request (matches the pinned SDK's default). */
    public const API_VERSION = '2026-11-18.endive';

    /** Major of stripe/stripe-php this package is written against. */
    public const SDK_MAJOR = 23;
}
