<?php

namespace Elcreator\aFinaStripe;

/** @internal A subscription change refused before anything was written, with its safe code. */
final class BillingRejection extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Subscription change refused: {$reason}.");
    }
}
