<?php

namespace App\Support\Checkout;

use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\Outlet;

class CheckoutContext
{
    public function __construct(
        public readonly int $userId,
        public readonly ?Customer $customer,
        public readonly ?CustomerVoucher $voucher,
        public readonly int $manualDiscount,
        public readonly int $shippingCost,
        public readonly int $requestedRedeemPoints,
        public readonly bool $isPayLater,
        public readonly ?string $dueDate,
        public readonly ?string $orderType,
        public readonly ?string $note,
        public readonly ?string $customerNpwp,
        public readonly bool $isCashPayment,
        public readonly int $cashAmount,
        public readonly ?string $paymentGateway,
        public readonly bool $useTenders,
        public readonly array $tenderInput,
        public readonly ?Outlet $outlet,
        public readonly ?int $bankAccountId,
        public readonly ?string $clientUuid = null,
        public readonly ?string $syncFingerprint = null,
        public readonly ?array $onlyCartIds = null,
        // An approver's one-off exception: this sale skips the credit rules. Set by the server only, never from input.
        public readonly bool $creditApproved = false,
        public readonly ?string $orderName = null,
        public readonly ?string $addOnTo = null, // invoice of the order this sale adds to (#251)
        // How a redemption the locked balance no longer holds is handled (#612 A1): 'refuse' (POS web), 'cap' (API), 'cap_audit' (offline sync).
        public readonly string $pointsShortfall = 'refuse',
        // A sale made offline is accepted though its menu was marked sold out since (REQ-014). Never from input.
        public readonly bool $offlineSync = false,
    ) {}

    /** A sale rung up offline and sent later: the one caller that audits a capped redemption (PosApiController::syncOne). */
    public function isOfflineSync(): bool
    {
        return $this->pointsShortfall === 'cap_audit';
    }

    public function isSplit(): bool
    {
        return $this->useTenders;
    }
}
