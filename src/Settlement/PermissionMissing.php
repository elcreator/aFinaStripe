<?php

namespace Elcreator\aFinaStripe\Settlement;

/** Stripe refused a settlement request because the key lacks a permission. @internal to StripeSettlementSource, which never lets it out */
final class PermissionMissing extends \RuntimeException
{
    public function __construct(private readonly string $permission)
    {
        parent::__construct("The Stripe key of this connection lacks the permission {$permission}.");
    }

    /** For aFina's review, which masks 32 word characters in a row as a secret: `report_runs_and_report_types (read)`. */
    public function note(): string
    {
        return strlen($this->permission) < 32 ? $this->getMessage() : str_replace($this->permission, substr($this->permission, 0, -5) . ' (read)', $this->getMessage());
    }
}
