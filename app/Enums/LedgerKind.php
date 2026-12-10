<?php

namespace App\Enums;

/**
 * The kinds of line in a shop's ledger (D41; docs/payments.md). Each is posted with its sign: a Sale, a Payout
 * returned, Commission returned and Debt paid are the shop's (+); the rest come off it (-). An Adjustment is either.
 */
enum LedgerKind: string
{
    case Sale = 'Sale';
    case GatewayFee = 'Gateway fee';
    case Commission = 'Commission';
    case ServiceFee = 'Service fee';
    case PayoutFee = 'Payout fee';
    case Payout = 'Payout';
    case PayoutReturned = 'Payout returned';
    case CommissionOwed = 'Commission owed';
    case Refund = 'Refund';
    case CommissionReturned = 'Commission returned';
    case DebtPaid = 'Debt paid';
    case Adjustment = 'Adjustment';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
